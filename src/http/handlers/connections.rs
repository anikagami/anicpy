use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::session::Session;
use laravel::validation::invalid;
use serde::Serialize;

use crate::actions::connection_rows::{notes, rows};
use crate::actions::connection_settings::{self, Settings, SettingsError};
use crate::actions::connections::{self, Removal, RemoveError, find_by_uuid};
use crate::actions::pairing::{PairingError, awaiting, pairing_view};
use crate::models::{BackupSettings, Connection};
use crate::services::providers::display_name;
use crate::support::{BackupSchedule, ConnectionStatus, MediaType, Provider, ToastKind, flash_toast};

#[laravel::query]
pub struct IndexQuery {
    add: Option<u8>,
    pairing: Option<i64>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Awaited {
    provider: &'static str,
    provider_name: &'static str,
    reconnecting: Option<String>,
}

/// `GET /connections`. `?pairing=<id>` also checks that device pairing, which is how the pairing panel polls:
/// a partial reload of the `pairing` prop.
pub async fn index(session: Session, Query(query): Query<IndexQuery>) -> laravel::Result<Page> {
    let accounts = rows().await?;
    let notes = notes(&accounts);
    let settings = BackupSettings::load().await?;
    let set_and_forget = !settings.reports_status_to_anica
        && accounts
            .iter()
            .any(|row| row.label.provider == Provider::Anica.slug() && row.status == ConnectionStatus::Connected);

    let pairing = match query.pairing {
        Some(id) => Some(pairing_view(id).await.map_err(|error| match error {
            PairingError::Internal(error) => error,
            PairingError::Provider(error) => laravel::Error::msg(error.to_string()),
        })?),
        None => None,
    };

    let awaited = match awaiting(&session) {
        Some(awaited) => Some(Awaited {
            provider: awaited.provider.slug(),
            provider_name: awaited.provider.name(),
            reconnecting: match awaited.connection_id {
                Some(id) => Connection::find(id).await?.map(|connection| connection.username),
                None => None,
            },
        }),
        None => None,
    };

    Ok(inertia::render(
        "Connections/Index",
        props! {
            accounts,
            notes,
            setAndForget => set_and_forget,
            awaiting => awaited,
            addOpen => query.add == Some(1),
            pairing,
        },
    ))
}

#[laravel::input]
#[validate(anyone)]
pub struct Update {
    #[validate(max_length(100), label = "display name")]
    display_name: Option<String>,
    #[serde(default)]
    lists: Vec<MediaType>,
    schedule: BackupSchedule,
    #[validate(regex(r"\A([01][0-9]|2[0-3]):[0-5][0-9]\z").message("Enter a time like 03:00."), label = "backup time")]
    schedule_time: Option<String>,
    #[validate(timezone)]
    schedule_timezone: Option<String>,
    #[validate(min_value(1), max_value(100000), label = "number of snapshots")]
    retention_keep_last: Option<u32>,
    #[validate(min_value(1), max_value(36500), label = "number of days")]
    retention_max_age_days: Option<u32>,
}

/// `PATCH /connections/{connection}`: rename and schedule.
pub async fn update(Params(id): Params<String>, Valid(form): Valid<Update>) -> laravel::Result<Redirect> {
    let Some(connection) = find_by_uuid(&id).await? else {
        return gone();
    };

    if form.schedule != BackupSchedule::Manual && form.schedule_time.is_none() {
        invalid!(schedule_time => "The backup time field is required.");
    }

    let saved = connection_settings::save(
        &connection,
        Settings {
            display_name: form.display_name,
            lists: form.lists,
            schedule: form.schedule,
            schedule_time: form.schedule_time,
            schedule_timezone: form.schedule_timezone,
            keep_last: form.retention_keep_last,
            max_age_days: form.retention_max_age_days,
        },
    )
    .await;

    match saved {
        Ok(()) => flash_toast(
            ToastKind::Success,
            format!("Saved the settings of {}.", connection.username),
        )?,
        Err(SettingsError::NoList) => invalid!(lists => "Choose at least one list to back up."),
        Err(SettingsError::TimeTooClose(message)) => invalid!(schedule_time => message),
        Err(SettingsError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::back())
}

/// `DELETE /connections/{connection}`: remove the account and everything stored for it.
pub async fn destroy(Params(id): Params<String>) -> laravel::Result<Redirect> {
    let Some(connection) = find_by_uuid(&id).await? else {
        return gone();
    };

    let provider = display_name(&connection.provider);

    match connections::remove(&connection).await {
        Ok(Removal::Removed) => inertia::flash(
            "pairingNotice",
            format!(
                "Removed the {provider} account {} and everything stored for it.",
                connection.username
            ),
        )?,
        Ok(Removal::FilesRemain) => inertia::flash(
            "pairingNotice",
            format!(
                "Removed the {provider} account {}, but some of its files could not be deleted from the backups storage.",
                connection.username
            ),
        )?,
        Err(RemoveError::InProgress) => inertia::flash("pairingError", RemoveError::InProgress.to_string())?,
        Err(RemoveError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::to("/connections"))
}

fn gone() -> laravel::Result<Redirect> {
    flash_toast(ToastKind::Danger, "That connection no longer exists.")?;

    Ok(Redirect::to("/connections"))
}
