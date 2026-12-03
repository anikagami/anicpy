use laravel::event::{Event, listener};
use laravel::model::{Created, create};

use crate::actions::backups::request_backups;
use crate::events::{BackupFinished, ConnectionPaired};
use crate::jobs::ReportBackupStatus;
use crate::models::{BackupSettings, Connection, ConnectionList};
use crate::services::scheduling::reschedule_from_now;
use crate::support::{MediaType, Provider, RunStatus, Trigger};

#[listener(at_dispatch)]
async fn create_anime_list(event: Event<Created<Connection>>) -> laravel::Result<()> {
    create!(ConnectionList {
        connection: &event.model,
        media_type: MediaType::Anime,
    })
    .await?;

    Ok(())
}

/// The next scheduled backup is a full interval after pairing, for a new account and a reconnected one alike.
#[listener]
pub async fn schedule_next_backup(event: Event<ConnectionPaired>) -> laravel::Result<()> {
    let mut connection = event.connection.clone();

    reschedule_from_now(&mut connection).await
}

/// A fresh or reconnected account is backed up straight away, without the manual limit. A new account that
/// supplies several lists waits until the administrator has chosen which ones.
#[listener]
pub async fn queue_initial_backup(event: Event<ConnectionPaired>) -> laravel::Result<()> {
    if event.connection.lists_chosen_at.is_none() {
        return Ok(());
    }

    request_backups(&event.connection, Trigger::Manual, false).await?;

    Ok(())
}

/// Only an Anica account is reported on, and only while the setting is on. The job re-checks both when it runs.
#[listener]
pub async fn queue_status_report(event: Event<BackupFinished>) -> laravel::Result<()> {
    if event.connection.provider != Provider::Anica.identifier()
        || !BackupSettings::load().await?.reports_status_to_anica
    {
        return Ok(());
    }

    ReportBackupStatus {
        connection: event.connection.clone(),
        succeeded: event.run.status == RunStatus::Completed,
        schedule: event.connection.schedule,
    }
    .dispatch()
    .await?;

    Ok(())
}
