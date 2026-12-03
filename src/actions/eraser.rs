//! Erasing everything: the "Delete all data" action and the data side of deleting the account. Spec:
//! `docu/functionality/retention-and-deletion.md` §4.

use serde::Serialize;

use crate::actions::backups::account_label;
use crate::actions::connections::{self, Removal, RemoveError};
use crate::models::{
    BackupSettings, Connection, DeviceAuthorization, DisplaySettings, ProviderConfiguration, Snapshot,
};
use crate::services::archive::ArchiveWriter;

/// What an erase would take, for the dialogs that ask first.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Totals {
    pub accounts: u64,
    pub snapshots: u64,
    pub storage_bytes: u64,
}

impl Totals {
    pub async fn load() -> laravel::Result<Self> {
        Ok(Self {
            accounts: Connection::query().count().await?,
            snapshots: Snapshot::query().count().await?,
            storage_bytes: Snapshot::query()
                .sum(Snapshot::size_bytes)
                .await?
                .map_or(0, |bytes: i64| bytes.cast_unsigned()),
        })
    }
}

#[derive(Debug, thiserror::Error)]
pub enum EraseError {
    /// Names the account whose backup is running.
    #[error("A backup of {0} is running.")]
    InProgress(String),
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for EraseError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

/// Removes every connection with its snapshots, runs and files, then the rest of what the administrator
/// stored: device authorizations, the saved MyAnimeList and AniList apps, and the backup and display settings.
/// Anica's configuration stays, since the migration that wrote its public client id is not run again. Then every
/// directory on the backups disk goes, leftovers included.
///
/// A connection with a backup running stops it with nothing more deleted. What was removed before stays
/// removed and the settings are untouched, so trying again finishes the job.
pub async fn erase_all() -> Result<Removal, EraseError> {
    let mut outcome = remove_connections().await?;

    DeviceAuthorization::query().delete().await?;
    ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.ne("anica"))
        .delete()
        .await?;
    BackupSettings::reset().await?;
    DisplaySettings::reset().await?;

    if !ArchiveWriter::backups()?.discard_everything().await {
        outcome = Removal::FilesRemain;
    }

    Ok(outcome)
}

async fn remove_connections() -> Result<Removal, EraseError> {
    let mut outcome = Removal::Removed;

    for connection in Connection::query().order_by(Connection::id).get().await? {
        match connections::remove(&connection).await {
            Ok(Removal::FilesRemain) => outcome = Removal::FilesRemain,
            Ok(Removal::Removed) => {}
            Err(RemoveError::InProgress) => return Err(EraseError::InProgress(account_label(&connection))),
            Err(RemoveError::Internal(error)) => return Err(EraseError::Internal(error)),
        }
    }

    Ok(outcome)
}
