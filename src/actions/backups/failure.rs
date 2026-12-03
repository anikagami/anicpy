use crate::services::archive::ArchiveError;
use crate::support::ProviderError;

/// Why a backup ended in failure. Every variant reads as a fixed sentence: it is stored in `backup_runs.error`,
/// so it never holds credentials, response bodies, paths or file contents.
#[derive(Debug, thiserror::Error)]
pub enum BackupFailure {
    #[error("{0}")]
    Provider(#[from] ProviderError),
    #[error("The list changed while this backup was running, so it was not stored. Run the backup again.")]
    Stale,
    #[error("{0}")]
    Archive(#[from] ArchiveError),
    #[error("The backup failed unexpectedly. The details are in the application log.")]
    Unexpected(laravel::Error),
}

impl From<laravel::Error> for BackupFailure {
    fn from(error: laravel::Error) -> Self {
        Self::Unexpected(error)
    }
}

impl BackupFailure {
    pub const fn requires_reauthorization(&self) -> bool {
        matches!(self, Self::Provider(error) if error.requires_reauthorization())
    }
}
