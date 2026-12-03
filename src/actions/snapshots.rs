//! Deleting snapshots, by hand or by retention. Spec: `docu/functionality/retention-and-deletion.md` §1–2.

use laravel::cache;

use crate::actions::retention::expired;
use crate::constants::BACKUP_LOCK_LEASE;
use crate::models::{Connection, Snapshot};
use crate::services::archive::ArchiveWriter;
use crate::support::{MediaType, write_transaction};

#[derive(Debug, thiserror::Error)]
pub enum SnapshotError {
    #[error("A backup of this account is running. Try again when it has finished.")]
    InProgress,
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for SnapshotError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

fn lock_key(connection: &Connection) -> String {
    format!("backup:connection:{}", connection.uuid)
}

/// Deletes one snapshot of the connection. The row goes first and the file after the commit, so an index row
/// never points at a missing file; a file that cannot be deleted is left for recovery, which finds it unindexed.
/// Runs that pointed at the snapshot stay, with no snapshot. Without the connection's lock, another writer could
/// be in the middle of a backup, so the call is refused instead.
pub async fn delete(connection: &Connection, snapshot: &Snapshot) -> Result<(), SnapshotError> {
    let lock = cache::lock(&lock_key(connection), BACKUP_LOCK_LEASE)?;

    lock.get(|| delete_locked(snapshot))
        .await?
        .ok_or(SnapshotError::InProgress)
}

/// Deletes the oldest-first set that retention allows, for one list, on demand. Returns how many went.
pub async fn prune(connection: &Connection, media_type: MediaType) -> Result<usize, SnapshotError> {
    let lock = cache::lock(&lock_key(connection), BACKUP_LOCK_LEASE)?;

    lock.get(|| prune_locked(connection, media_type))
        .await?
        .ok_or(SnapshotError::InProgress)
}

/// Retention for a caller that already holds the connection's lock, such as a backup that just finished.
pub async fn prune_locked(connection: &Connection, media_type: MediaType) -> laravel::Result<usize> {
    let expired = expired(connection, media_type).await?;
    let count = expired.len();

    for snapshot in &expired {
        delete_locked(snapshot).await?;
    }

    Ok(count)
}

/// Only valid while holding the connection's lock.
pub async fn delete_locked(snapshot: &Snapshot) -> laravel::Result<()> {
    write_transaction(async |_| {
        Snapshot::query().filter(Snapshot::id.eq(snapshot.id)).delete().await?;

        Ok(())
    })
    .await?;

    if !ArchiveWriter::backups()?.discard(&snapshot.path).await {
        tracing::warn!(
            path = snapshot.path,
            "A deleted snapshot's file could not be removed; recovery will"
        );
    }

    Ok(())
}
