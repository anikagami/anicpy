//! Renaming a connection and changing its lists, schedule and retention. Spec: `docu/routes/connections.md`.

use laravel::model::{create, update};

use crate::actions::backups::{manual_limit, request_backups};
use crate::jobs::RunBackup;
use crate::models::{Connection, ConnectionList};
use crate::services::providers::display_name;
use crate::services::scheduling::{conflicting_account, reschedule};
use crate::support::{BackupSchedule, MediaType, Provider, Trigger, write_transaction};

/// What the administrator submitted, already validated for shape.
#[derive(Clone, Debug)]
pub struct Settings {
    pub display_name: Option<String>,
    /// The lists to back up, for providers that supply more than one kind. Ignored otherwise.
    pub lists: Vec<MediaType>,
    pub schedule: BackupSchedule,
    pub schedule_time: Option<String>,
    pub schedule_timezone: Option<String>,
    pub keep_last: Option<u32>,
    pub max_age_days: Option<u32>,
}

#[derive(Debug, thiserror::Error)]
pub enum SettingsError {
    #[error("Choose at least one list to back up.")]
    NoList,
    /// Names the time field.
    #[error("{0}")]
    TimeTooClose(String),
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for SettingsError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

/// Saves the settings. The next backup moves only when the schedule, time or zone changed, so renaming never
/// pushes it out; lists that were switched on queue one backup each, within the manual limit.
pub async fn save(connection: &Connection, settings: Settings) -> Result<(), SettingsError> {
    let supported = supported_lists(connection);
    let multiple = supported.len() > 1;
    let lists = chosen_among(supported, &settings.lists);

    if multiple && lists.is_empty() {
        return Err(SettingsError::NoList);
    }

    // A manual schedule keeps the time and zone it had, so choosing it and going back loses nothing.
    let manual = settings.schedule == BackupSchedule::Manual;
    let time = settings
        .schedule_time
        .clone()
        .filter(|_| !manual)
        .unwrap_or_else(|| connection.schedule_time.clone());
    let zone = if manual {
        connection.schedule_timezone.clone()
    } else {
        settings.schedule_timezone.clone()
    };

    let rescheduled = settings.schedule != connection.schedule
        || time != connection.schedule_time
        || zone != connection.schedule_timezone;

    if rescheduled
        && !manual
        && let Some(conflict) =
            conflicting_account(&connection.provider, Some(connection.id), &time, zone.as_deref()).await?
    {
        return Err(SettingsError::TimeTooClose(format!(
            "Another {} account, {}, is backed up at {} {}. Choose a time at least 10 minutes away from it.",
            display_name(&connection.provider),
            conflict.username,
            conflict.schedule_time,
            conflict.zone
        )));
    }

    let newly_enabled = write_transaction(async |_| {
        let mut connection = Connection::find_or_fail(connection.id).await?;

        update!(connection {
            display_name: settings.display_name.clone(),
            schedule: settings.schedule,
            schedule_time: time.as_str(),
            schedule_timezone: zone.clone(),
            retention_keep_last: settings.keep_last,
            retention_max_age_days: settings.max_age_days,
        })
        .await?;

        if multiple {
            apply_lists(&connection, supported, &lists).await
        } else {
            Ok(Vec::new())
        }
    })
    .await?;

    let mut connection = Connection::find_or_fail(connection.id).await?;

    if rescheduled {
        reschedule(&mut connection).await?;
    }

    for list in newly_enabled {
        if manual_limit(&list).await?.is_none() {
            RunBackup {
                connection: connection.clone(),
                trigger: Trigger::Manual,
                limited: true,
                media_type: list.media_type,
            }
            .dispatch()
            .await?;
        }
    }

    Ok(())
}

/// The first choice of lists for a new account that supplies several: they are switched on or off and the first
/// backup of each is queued without the manual limit. An account that was already chosen for is left alone, so
/// a second submit queues nothing.
pub async fn choose_lists(connection: &Connection, wanted: &[MediaType]) -> Result<(), SettingsError> {
    if connection.lists_chosen_at.is_some() {
        return Ok(());
    }

    let supported = supported_lists(connection);
    let lists = chosen_among(supported, wanted);

    if lists.is_empty() {
        return Err(SettingsError::NoList);
    }

    let connection = write_transaction(async |_| {
        let mut connection = Connection::find_or_fail(connection.id).await?;

        apply_lists(&connection, supported, &lists).await?;
        update!(connection {
            lists_chosen_at: laravel::now().timestamp()
        })
        .await?;

        Ok(connection)
    })
    .await?;

    request_backups(&connection, Trigger::Manual, false).await?;

    Ok(())
}

fn supported_lists(connection: &Connection) -> &'static [MediaType] {
    Provider::from_identifier(&connection.provider)
        .map_or(&[MediaType::Anime][..], |provider| provider.capabilities().media_types)
}

fn chosen_among(supported: &[MediaType], wanted: &[MediaType]) -> Vec<MediaType> {
    supported
        .iter()
        .copied()
        .filter(|media_type| wanted.contains(media_type))
        .collect()
}

/// Switches each supported list on or off, creating one that never existed. Returns the lists switched on.
async fn apply_lists(
    connection: &Connection,
    supported: &[MediaType],
    wanted: &[MediaType],
) -> laravel::Result<Vec<ConnectionList>> {
    let mut newly_enabled = Vec::new();

    for media_type in supported.iter().copied() {
        let enabled = wanted.contains(&media_type);
        let existing = ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(connection.id))
            .filter(ConnectionList::media_type.eq(media_type))
            .first()
            .await?;

        match existing {
            Some(mut list) if list.enabled != enabled => {
                update!(list { enabled: enabled }).await?;

                if enabled {
                    newly_enabled.push(list);
                }
            }
            Some(_) => {}
            None if enabled => {
                newly_enabled.push(
                    create!(ConnectionList {
                        connection: connection,
                        media_type: media_type
                    })
                    .await?,
                );
            }
            None => {}
        }
    }

    Ok(newly_enabled)
}
