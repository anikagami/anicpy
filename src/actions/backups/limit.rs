use laravel::time::{Dates, Timestamp, ToSpan};

use crate::constants::{MANUAL_BACKUP_INTERVAL_AFTER_FAILURE, MANUAL_BACKUP_INTERVAL_AFTER_SUCCESS};
use crate::jobs::RunBackup;
use crate::models::{BackupRun, BackupSettings, Connection, ConnectionList};
use crate::services::providers::display_name;
use crate::support::{ConnectionStatus, RunStatus, Trigger};

/// When a list may next be backed up by hand, and why not sooner.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct ManualLimit {
    pub until: Timestamp,
    pub after_failure: bool,
}

/// What came of asking for a backup of a connection.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Requested {
    Queued(usize),
    NotConnected,
    /// A new account that supplies several lists has not been told which to back up yet.
    ChoosingLists,
    Refused(String),
}

/// A list is limited for 24 hours after its last sync and for 5 minutes after its latest failed run. The later
/// time wins, and only one still in the future counts.
pub async fn manual_limit(list: &ConnectionList) -> laravel::Result<Option<ManualLimit>> {
    let after_success = list
        .last_synced_at
        .map(|synced| synced.plus(MANUAL_BACKUP_INTERVAL_AFTER_SUCCESS.as_secs().cast_signed().seconds()));

    let failed = BackupRun::query()
        .filter(BackupRun::connection_id.eq(list.connection_id))
        .filter(BackupRun::media_type.eq(list.media_type))
        .filter(BackupRun::status.eq(RunStatus::Failed))
        .latest(BackupRun::id)
        .first()
        .await?;
    let after_failure = failed.map(|run| {
        run.finished_at
            .unwrap_or(run.started_at)
            .plus(MANUAL_BACKUP_INTERVAL_AFTER_FAILURE.as_secs().cast_signed().seconds())
    });

    let now = laravel::now().timestamp();
    let limit = match (after_success, after_failure) {
        (Some(success), Some(failure)) if failure > success => Some((failure, true)),
        (Some(success), _) => Some((success, false)),
        (None, Some(failure)) => Some((failure, true)),
        (None, None) => None,
    };

    Ok(limit
        .filter(|(until, _)| *until > now)
        .map(|(until, after_failure)| ManualLimit { until, after_failure }))
}

/// Queues one `RunBackup` per enabled list of a connected account whose lists were chosen. When `limited` (a person asked), lists
/// inside their manual window are skipped, and the request is refused when every enabled list is.
pub async fn request_backups(connection: &Connection, trigger: Trigger, limited: bool) -> laravel::Result<Requested> {
    if connection.status != ConnectionStatus::Connected {
        return Ok(Requested::NotConnected);
    }

    if connection.lists_chosen_at.is_none() {
        return Ok(Requested::ChoosingLists);
    }

    let lists = enabled_lists(connection).await?;
    let mut free = Vec::new();
    let mut earliest: Option<ManualLimit> = None;

    for list in &lists {
        match manual_limit(list).await?.filter(|_| limited) {
            Some(limit) => {
                if earliest.is_none_or(|current| limit.until < current.until) {
                    earliest = Some(limit);
                }
            }
            None => free.push(list),
        }
    }

    if free.is_empty()
        && let Some(limit) = earliest
    {
        return Ok(Requested::Refused(refusal(connection, limit).await?));
    }

    for list in &free {
        RunBackup {
            connection: connection.clone(),
            trigger,
            limited,
            media_type: list.media_type,
        }
        .dispatch()
        .await?;
    }

    Ok(Requested::Queued(free.len()))
}

pub async fn enabled_lists(connection: &Connection) -> laravel::Result<Vec<ConnectionList>> {
    ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::enabled.eq(true))
        .order_by(ConnectionList::id)
        .get()
        .await
}

/// `<Provider name> · <username>`
pub fn account_label(connection: &Connection) -> String {
    format!("{} · {}", display_name(&connection.provider), connection.username)
}

async fn refusal(connection: &Connection, limit: ManualLimit) -> laravel::Result<String> {
    let zone = BackupSettings::load().await?.timezone;
    let time = limit.until.in_tz(&zone)?.format("%b %-d, %Y %H:%M %Z");
    let account = account_label(connection);

    Ok(if limit.after_failure {
        format!(
            "The last backup of {account} failed. Backups by hand are paused for 5 minutes after a failure, so the next one is available at {time}."
        )
    } else {
        format!("Backups of {account} by hand are limited to one every 24 hours. The next one is available at {time}.")
    })
}
