use laravel::cache;
use laravel::model::{create, update};
use laravel::time::Timestamp;

use super::BackupFailure;
use super::promotion::{Promotion, promote};
use super::recovery::recover_while_locked;
use crate::actions::connections::require_reauthorization;
use crate::actions::credentials::usable_credentials;
use crate::actions::snapshots::prune_locked;
use crate::constants::BACKUP_LOCK_LEASE;
use crate::events::BackupFinished;
use crate::models::{BackupRun, Connection, ConnectionList};
use crate::services::archive::{ArchiveLocation, ArchiveSource, ArchiveWriter};
use crate::services::canonical::{Decision, plan_backup};
use crate::services::providers::display_name;
use crate::support::{MediaType, Provider, ProviderError, RunStatus, Trigger, write_transaction};

const LEFT_BEHIND: &str =
    " A snapshot file that was not stored remains in the archive and will be removed by recovery.";

#[derive(Debug, thiserror::Error)]
pub enum BackupError {
    #[error("Another backup of this account is already running.")]
    InProgress,
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for BackupError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

/// Backs up one list of a connection and records the attempt. The returned run says how it went: a failed
/// backup is an `Ok` result holding a failed run, not an error. Only a backup that was refused because another
/// one holds the connection's lock (nothing is recorded then) or a failure to record anything is an `Err`.
pub async fn run_backup(
    connection: &Connection,
    trigger: Trigger,
    media_type: MediaType,
) -> Result<BackupRun, BackupError> {
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), BACKUP_LOCK_LEASE)?;

    let run = lock
        .get(|| locked(connection.id, trigger, media_type))
        .await?
        .ok_or(BackupError::InProgress)?;

    let finished = BackupFinished {
        connection: Connection::find(connection.id)
            .await?
            .unwrap_or_else(|| connection.clone()),
        run: run.clone(),
    };

    if let Err(error) = finished.dispatch().await {
        tracing::error!(%error, "A listener of BackupFinished failed");
    }

    Ok(run)
}

async fn locked(connection_id: i64, trigger: Trigger, media_type: MediaType) -> laravel::Result<BackupRun> {
    let connection = Connection::find_or_fail(connection_id).await?;

    if let Err(error) = recover_while_locked(&connection).await {
        tracing::error!(%error, "Recovery before a backup failed");
    }

    let run = create!(BackupRun {
        connection: &connection,
        media_type: media_type,
        trigger: trigger,
        status: RunStatus::Running,
        started_at: laravel::now(),
    })
    .await?;

    let mut written = None;

    match execute(&run, connection_id, media_type, &mut written).await {
        Ok(()) => {
            apply_retention(connection_id, media_type).await;

            BackupRun::find_or_fail(run.id).await
        }
        Err(failure) => fail(&run, failure, written).await,
    }
}

/// After every successful run, the unchanged ones too, since a snapshot also ages while the list stays the same.
/// It runs under the lock the backup holds, and a failure only reaches the log: the next run tries again.
async fn apply_retention(connection_id: i64, media_type: MediaType) {
    let pruned = async {
        let connection = Connection::find_or_fail(connection_id).await?;

        prune_locked(&connection, media_type).await
    }
    .await;

    match pruned {
        Ok(0) => {}
        Ok(count) => tracing::info!(count, "Retention deleted snapshots"),
        Err(error) => tracing::error!(%error, "Retention could not be applied"),
    }
}

async fn execute(
    run: &BackupRun,
    connection_id: i64,
    media_type: MediaType,
    written: &mut Option<ArchiveLocation>,
) -> Result<(), BackupFailure> {
    let connection = Connection::find_or_fail(connection_id).await?;

    let provider = Provider::from_identifier(&connection.provider)
        .filter(|provider| provider.supports(media_type))
        .ok_or_else(|| {
            ProviderError::message(format!(
                "{} does not supply a list of {}.",
                display_name(&connection.provider),
                media_type.label().to_lowercase()
            ))
        })?;

    let credentials = usable_credentials(connection.id).await?;
    let fetched = provider.fetch_list(&credentials, media_type).await?;

    let list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(media_type))
        .with(ConnectionList::current_version)
        .first()
        .await?
        .ok_or_else(|| laravel::Error::msg("The connection has no such list."))?;

    let format = provider
        .entry_format(media_type)
        .ok_or_else(|| laravel::Error::msg("The provider has no entry format for the list."))?;
    let plan = plan_backup(format, list.current_version.as_ref(), fetched).await?;

    if plan.decision == Decision::Unchanged {
        return complete_unchanged(run, &connection, &list).await;
    }

    let created_at = Timestamp::from_second(laravel::now().timestamp().as_second()).map_err(laravel::Error::from)?;
    let version_number = plan.version_number.expect("a stored plan has a version number");

    let built = ArchiveSource {
        list: plan.candidate.clone(),
        account_id: connection.provider_user_id.clone(),
        username: connection.username.clone(),
        version_number,
        created_at,
        change_summary: plan.summary(),
    }
    .build()
    .await?;

    let location = ArchiveLocation::new(
        provider.identifier(),
        &connection.uuid,
        media_type,
        created_at,
        version_number,
    )?;
    ArchiveWriter::backups()?.write(&location, &built).await?;
    let location = written.insert(location);

    promote(Promotion {
        run,
        connection: &connection,
        list: &list,
        plan: &plan,
        built: &built,
        location,
        created_at,
    })
    .await?;

    Ok(())
}

/// The list is the same as the stored version: nothing new is stored, but the sync is recorded.
async fn complete_unchanged(
    run: &BackupRun,
    connection: &Connection,
    list: &ConnectionList,
) -> Result<(), BackupFailure> {
    write_transaction(async |_| {
        let now = laravel::now().timestamp();

        update!(ConnectionList::query().filter(ConnectionList::id.eq(list.id)) { last_synced_at: now }).await?;
        update!(Connection::query().filter(Connection::id.eq(connection.id)) { last_synced_at: now }).await?;
        update!(BackupRun::query().filter(BackupRun::id.eq(run.id)) {
            status: RunStatus::Completed,
            finished_at: now,
        })
        .await?;

        Ok(())
    })
    .await?;

    Ok(())
}

/// Ends the run as failed with one safe message, flags the account when its authorization was refused, and
/// removes an archive file that was written but never indexed.
async fn fail(run: &BackupRun, failure: BackupFailure, written: Option<ArchiveLocation>) -> laravel::Result<BackupRun> {
    if let BackupFailure::Unexpected(error) = &failure {
        tracing::error!(%error, run = run.id, "A backup failed unexpectedly");
    }

    let mut message = failure.to_string();

    if let Some(location) = written
        && !ArchiveWriter::backups()?.discard(location.path()).await
    {
        message.push_str(LEFT_BEHIND);
    }

    if failure.requires_reauthorization()
        && let Err(error) = require_reauthorization(run.connection_id).await
    {
        tracing::error!(%error, "The account could not be flagged for reauthorization");
    }

    update!(BackupRun::query().filter(BackupRun::id.eq(run.id)) {
        status: RunStatus::Failed,
        error: message,
        finished_at: laravel::now().timestamp(),
    })
    .await?;

    BackupRun::find_or_fail(run.id).await
}
