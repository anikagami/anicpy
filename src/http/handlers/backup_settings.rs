use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::actions::backup_settings::{accounts_to_reconnect, save};
use crate::actions::eraser::Totals;
use crate::config::anicpy::Anicpy;
use crate::constants::HISTORY_MONTHS;
use crate::models::BackupSettings;
use crate::support::{BackupSchedule, ToastKind, flash_toast};

#[laravel::input]
#[validate(anyone)]
pub struct Update {
    #[validate(required, timezone)]
    timezone: String,
    schedule: BackupSchedule,
    #[validate(min_value(1), max_value(100000), label = "number of snapshots")]
    keep_last: Option<u32>,
    #[validate(min_value(1), max_value(36500), label = "number of days")]
    max_age_days: Option<u32>,
    #[serde(default)]
    report_status: bool,
    history_months: Option<u32>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Form {
    timezone: String,
    schedule: BackupSchedule,
    keep_last: Option<u32>,
    max_age_days: Option<u32>,
    report_status: bool,
    history_months: u32,
    history_month_choices: [u32; 3],
}

pub async fn edit() -> laravel::Result<Page> {
    let settings = BackupSettings::load().await?;
    let accounts_enabled = laravel::config().section::<Anicpy>().accounts_enabled;

    Ok(inertia::render(
        "Settings/Backups",
        props! {
            settings => Form {
                timezone: settings.timezone,
                schedule: settings.default_schedule,
                keep_last: settings.default_keep_last,
                max_age_days: settings.default_max_age_days,
                report_status: settings.reports_status_to_anica,
                history_months: settings.history_months,
                history_month_choices: HISTORY_MONTHS,
            },
            accountsToReconnect => accounts_to_reconnect().await?,
            // The erase section exists only without accounts.
            erasure => if accounts_enabled { None } else { Some(Totals::load().await?) },
        },
    ))
}

pub async fn update(Valid(form): Valid<Update>) -> laravel::Result<Redirect> {
    let history_months = match form.history_months {
        Some(months) if HISTORY_MONTHS.contains(&months) => months,
        Some(_) => invalid!(history_months => "Choose 3, 4 or 12 months."),
        None => BackupSettings::load().await?.history_months,
    };

    save(BackupSettings {
        timezone: form.timezone,
        default_schedule: form.schedule,
        default_keep_last: form.keep_last,
        default_max_age_days: form.max_age_days,
        reports_status_to_anica: form.report_status,
        history_months,
    })
    .await?;

    flash_toast(ToastKind::Success, "Backup settings saved.")?;

    Ok(Redirect::back())
}
