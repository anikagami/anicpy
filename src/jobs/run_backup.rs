use laravel::queue::{Attempt, Queueable, job};

use crate::actions::backups::{BackupError, manual_limit, run_backup};
use crate::constants::BACKUP_BUSY_RELEASE;
use crate::models::{Connection, ConnectionList};
use crate::support::{ConnectionStatus, MediaType, Trigger};

/// Backs up one list of one connection. Credentials are read when the job runs, never carried in the payload,
/// so a token that was rotated meanwhile cannot be replayed by a late job.
#[derive(Queueable)]
pub struct RunBackup {
    pub connection: Connection,
    pub trigger: Trigger,
    pub limited: bool,
    pub media_type: MediaType,
}

#[job(timeout = 5.minutes(), retry_for = 30.minutes(), max_errors = 3)]
impl RunBackup {
    /// A failed backup is recorded as a failed run and never thrown, so it is not retried: the next scheduled or
    /// manual request is the retry. Only a failure outside the backup itself is.
    async fn handle(self, attempt: &Attempt) -> laravel::Result<()> {
        if self.connection.status != ConnectionStatus::Connected {
            return Ok(());
        }

        let list = ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(self.connection.id))
            .filter(ConnectionList::media_type.eq(self.media_type))
            .filter(ConnectionList::enabled.eq(true))
            .first()
            .await?;

        let Some(list) = list else {
            return Ok(());
        };

        if self.limited && manual_limit(&list).await?.is_some() {
            return Ok(());
        }

        match run_backup(&self.connection, self.trigger, self.media_type).await {
            Ok(_) => Ok(()),
            Err(BackupError::InProgress) => {
                attempt.release(BACKUP_BUSY_RELEASE);

                Ok(())
            }
            Err(BackupError::Internal(error)) => Err(error),
        }
    }
}
