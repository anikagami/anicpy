use laravel::cache;
use laravel::model::update;

use crate::constants::{BACKUP_LOCK_LEASE, INTERRUPTED_RUN_MESSAGE};
use crate::models::{BackupRun, Connection, Snapshot};
use crate::services::archive::{ArchiveLocation, ArchiveWriter};
use crate::support::{MediaType, RunStatus};

/// What recovery cleaned up for one connection.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Recovered {
    pub failed_runs: u64,
    pub temporary_files: usize,
    pub archives: usize,
    pub not_removed: usize,
}

/// Recovers one connection if no writer holds its lock. `None` means a backup (or another writer) is running
/// and nothing was touched.
pub async fn recover(connection: &Connection) -> laravel::Result<Option<Recovered>> {
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), BACKUP_LOCK_LEASE)?;

    lock.get(|| recover_while_locked(connection)).await
}

/// Recovers every connection that no writer holds, for the hourly task and `backup:recover`. Connections whose
/// lock is busy are skipped; each result pairs a connection with what was cleaned up.
pub async fn recover_all() -> laravel::Result<Vec<(Connection, Recovered)>> {
    let mut recovered = Vec::new();

    for connection in Connection::query().order_by(Connection::id).get().await? {
        if let Some(result) = recover(&connection).await? {
            recovered.push((connection, result));
        }
    }

    Ok(recovered)
}

/// Cleans up what a writer that is gone left behind. Only valid while holding the connection's lock, which is
/// what makes everything found here a leftover: runs still `running`, staged `.part` files, and archives no
/// snapshot indexes. Indexed files, and anything not named like an archive, are never touched.
pub async fn recover_while_locked(connection: &Connection) -> laravel::Result<Recovered> {
    let failed_runs = update!(BackupRun::query()
        .filter(BackupRun::connection_id.eq(connection.id))
        .filter(BackupRun::status.eq(RunStatus::Running)) {
        status: RunStatus::Failed,
        error: INTERRUPTED_RUN_MESSAGE,
        finished_at: laravel::now().timestamp(),
    })
    .await?;

    let mut recovered = Recovered {
        failed_runs,
        ..Recovered::default()
    };

    let writer = ArchiveWriter::backups()?;

    for media_type in MediaType::ALL {
        let Ok(directory) = ArchiveLocation::list_directory(&connection.provider, &connection.uuid, media_type) else {
            continue;
        };

        let indexed: Vec<String> = Snapshot::query()
            .filter(Snapshot::connection_id.eq(connection.id))
            .filter(Snapshot::media_type.eq(media_type))
            .pluck(Snapshot::path)
            .await?;

        let Ok(files) = writer.files_under(&directory).await else {
            recovered.not_removed += 1;

            continue;
        };

        for path in files {
            let Some(relative) = path.strip_prefix(&format!("{directory}/")) else {
                continue;
            };

            let temporary = is_staged_file(relative);
            let unindexed_archive = is_archive_name(relative) && !indexed.contains(&path);

            if !temporary && !unindexed_archive {
                continue;
            }

            match (writer.discard(&path).await, temporary) {
                (true, true) => recovered.temporary_files += 1,
                (true, false) => recovered.archives += 1,
                (false, _) => recovered.not_removed += 1,
            }
        }
    }

    Ok(recovered)
}

/// `tmp/*.part`, directly under the list directory.
fn is_staged_file(relative: &str) -> bool {
    matches!(relative.split_once('/'), Some(("tmp", name)) if name.ends_with(".part") && !name.contains('/'))
}

/// `^\d{4}/\d{2}/\d{8}T\d{6}Z-v\d{4,}\.json\.gz$`
fn is_archive_name(relative: &str) -> bool {
    let parts: Vec<&str> = relative.split('/').collect();
    let digits = |text: &str, length: usize| text.len() == length && text.bytes().all(|byte| byte.is_ascii_digit());

    let [year, month, name] = parts[..] else {
        return false;
    };

    let Some((stamp, number)) = name.strip_suffix(".json.gz").and_then(|name| name.split_once("Z-v")) else {
        return false;
    };
    let Some((date, time)) = stamp.split_once('T') else {
        return false;
    };

    digits(year, 4)
        && digits(month, 2)
        && digits(date, 8)
        && digits(time, 6)
        && number.len() >= 4
        && number.bytes().all(|byte| byte.is_ascii_digit())
}
