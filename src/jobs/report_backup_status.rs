use std::time::Duration;

use laravel::queue::{Attempt, Queueable, job};

use crate::actions::credentials::usable_credentials;
use crate::models::{BackupSettings, Connection};
use crate::services::providers::anica_status::{StatusReport, may_report, report_status};
use crate::support::{BackupSchedule, ConnectionStatus, Provider};

const ATTEMPTS: u32 = 4;
const BACKOFF: [Duration; 3] = [
    Duration::from_secs(30),
    Duration::from_secs(120),
    Duration::from_secs(600),
];

/// Tells Anica whether a backup worked. Only two facts leave the installation, and a failure here never touches
/// the backup: the job is dropped, or retried a few times, and that is all.
#[derive(Queueable)]
pub struct ReportBackupStatus {
    pub connection: Connection,
    pub succeeded: bool,
    pub schedule: BackupSchedule,
}

// Releases count toward `tries`, so the ceiling sits above the four attempts the policy allows.
#[job(timeout = 60.seconds(), tries = 6)]
impl ReportBackupStatus {
    async fn handle(self, attempt: &Attempt) -> laravel::Result<()> {
        let Some(connection) = Connection::find(self.connection.id).await? else {
            return Ok(());
        };

        let reportable = connection.status == ConnectionStatus::Connected
            && connection.provider == Provider::Anica.identifier()
            && BackupSettings::load().await?.reports_status_to_anica;

        if !reportable {
            return Ok(());
        }

        let wait = match self.send(&connection).await {
            None | Some(StatusReport::Accepted) => return Ok(()),
            Some(StatusReport::Rejected(status)) => {
                tracing::warn!(connection = %connection.uuid, status, "Anica did not accept the backup status report.");

                return Ok(());
            }
            Some(StatusReport::Delayed(wait)) => wait,
        };

        if attempt.number() >= ATTEMPTS {
            tracing::warn!(
                connection = %connection.uuid,
                "Dropped a backup status report that Anica did not accept in time."
            );

            return Ok(());
        }

        attempt.release(wait.unwrap_or(BACKOFF[attempt.number() as usize - 1]));

        Ok(())
    }

    /// `None` when the report is dropped without a word: the account must be authorized again, or was authorized
    /// before the scope existed. Any other provider error waits.
    async fn send(&self, connection: &Connection) -> Option<StatusReport> {
        let credentials = match usable_credentials(connection.id).await {
            Ok(credentials) if may_report(&credentials) => credentials,
            Ok(_) => return None,
            Err(error) if error.requires_reauthorization() => return None,
            Err(_) => return Some(StatusReport::Delayed(None)),
        };

        let report = report_status(&credentials, self.succeeded, self.schedule).await;

        Some(report.unwrap_or(StatusReport::Delayed(None)))
    }
}
