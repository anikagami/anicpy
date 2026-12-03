use laravel::cache;
use laravel::model::update;
use laravel::str::Uuid;
use laravel::time::Timestamp;

use crate::constants::BACKUP_LOCK_LEASE;
use crate::models::{BackupRun, Connection, Credential, DeviceAuthorization, DeviceAuthorizationState, Snapshot};
use crate::services::archive::{ArchiveError, ArchiveLocation, ArchiveWriter};
use crate::support::{ConnectionStatus, write_transaction};

/// Flags one connection so no backup uses its credentials again. A consumed or rejected refresh token must
/// never be presented a second time, since that can revoke the whole token chain, so it is cleared with the
/// status. Only a connected account changes status: a disconnected one stays disconnected.
pub async fn require_reauthorization(connection_id: i64) -> laravel::Result<()> {
    write_transaction(async |_| {
        update!(
            Connection::query()
                .filter(Connection::id.eq(connection_id))
                .filter(Connection::status.eq(ConnectionStatus::Connected)) {
                status: ConnectionStatus::ReauthorizationRequired,
            }
        )
        .await?;

        update!(Credential::query().filter(Credential::connection_id.eq(connection_id)) {
            refresh_token: None::<String>,
        })
        .await?;

        Ok(())
    })
    .await
}

/// Flags every connected account of a provider, as when the administrator changes or resets the provider's
/// OAuth app: tokens belong to the client that issued them, and the provider would only say so at the next
/// renewal. Returns how many accounts were flagged.
pub async fn require_reauthorization_for(provider: &str) -> laravel::Result<u64> {
    write_transaction(async |_| flag_connected(provider).await).await
}

/// `require_reauthorization_for` for a caller that already holds a transaction.
pub async fn flag_connected(provider: &str) -> laravel::Result<u64> {
    let ids = connected_accounts(provider)
        .await?
        .into_iter()
        .map(|connection| connection.id)
        .collect::<Vec<_>>();

    if ids.is_empty() {
        return Ok(0);
    }

    update!(Credential::query().filter(Credential::connection_id.is_in(ids.clone())) {
        refresh_token: None::<String>,
    })
    .await?;

    update!(Connection::query().filter(Connection::id.is_in(ids)) {
        status: ConnectionStatus::ReauthorizationRequired,
    })
    .await
}

pub async fn connected_accounts(provider: &str) -> laravel::Result<Vec<Connection>> {
    Connection::query()
        .filter(Connection::provider.eq(provider))
        .filter(Connection::status.eq(ConnectionStatus::Connected))
        .order_by(Connection::username)
        .get()
        .await
}

/// Stops using an account without touching what was backed up: the credential and any pairing in progress go,
/// the schedule is suspended, and lists, snapshots and run history stay. Nothing is revoked at the provider.
pub async fn disconnect(connection_id: i64) -> laravel::Result<()> {
    write_transaction(async |_| {
        Credential::query()
            .filter(Credential::connection_id.eq(connection_id))
            .delete()
            .await?;

        DeviceAuthorization::query()
            .filter(DeviceAuthorization::connection_id.eq(connection_id))
            .filter(DeviceAuthorization::state.eq(DeviceAuthorizationState::Pending))
            .delete()
            .await?;

        update!(Connection::query().filter(Connection::id.eq(connection_id)) {
            status: ConnectionStatus::Disconnected,
            next_backup_at: None::<Timestamp>,
        })
        .await?;

        Ok(())
    })
    .await
}

/// How a removal ended once the account itself was gone.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Removal {
    Removed,
    /// The rows are gone but some files could not be deleted from the backups storage.
    FilesRemain,
}

#[derive(Debug, thiserror::Error)]
pub enum RemoveError {
    #[error("A backup of this account is running. Try again when it has finished.")]
    InProgress,
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for RemoveError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

impl From<ArchiveError> for RemoveError {
    fn from(error: ArchiveError) -> Self {
        Self::Internal(laravel::Error::msg(error.to_string()))
    }
}

/// Deletes an account and everything stored for it, without contacting the provider. Runs and snapshots are
/// deleted first because their foreign keys restrict; the rest cascades. The directory goes after the commit,
/// leftovers nobody indexed included, so a file that cannot be deleted is reported, not retried.
pub async fn remove(connection: &Connection) -> Result<Removal, RemoveError> {
    let directory = ArchiveLocation::connection_directory(&connection.provider, &connection.uuid)?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), BACKUP_LOCK_LEASE)?;

    let removed = lock
        .get(|| async {
            write_transaction(async |_| {
                BackupRun::query()
                    .filter(BackupRun::connection_id.eq(connection.id))
                    .delete()
                    .await?;
                Snapshot::query()
                    .filter(Snapshot::connection_id.eq(connection.id))
                    .delete()
                    .await?;
                Connection::query()
                    .filter(Connection::id.eq(connection.id))
                    .delete()
                    .await?;

                Ok(())
            })
            .await
        })
        .await?;

    if removed.is_none() {
        return Err(RemoveError::InProgress);
    }

    Ok(if ArchiveWriter::backups()?.discard_directory(&directory).await {
        Removal::Removed
    } else {
        Removal::FilesRemain
    })
}

/// Finds a connection by the uuid a page or URL carries. A malformed uuid is the same as an unknown one.
pub async fn find_by_uuid(id: &str) -> laravel::Result<Option<Connection>> {
    match id.parse::<Uuid>() {
        Ok(uuid) => Connection::query().filter(Connection::uuid.eq(uuid)).first().await,
        Err(_) => Ok(None),
    }
}
