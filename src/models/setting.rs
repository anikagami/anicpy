use std::collections::HashMap;
use std::ops::RangeInclusive;

use laravel::Enum;
use laravel::model::{create, model};
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::constants::{DEFAULT_HISTORY_MONTHS, DEFAULT_LIST_PAGE_SIZE, HISTORY_MONTHS, LIST_PAGE_SIZES};
use crate::support::{BackupSchedule, write_transaction};

const TIMEZONE: &str = "timezone";
const DEFAULT_SCHEDULE: &str = "default_schedule";
const DEFAULT_KEEP_LAST: &str = "default_retention_keep_last";
const DEFAULT_MAX_AGE_DAYS: &str = "default_retention_max_age_days";
const REPORT_STATUS_TO_ANICA: &str = "report_status_to_anica";
const HISTORY_RETENTION_MONTHS: &str = "sync_history_months";
const LIST_VIEW: &str = "list_view";
const TITLE_LANGUAGE: &str = "title_language";
const LIST_PAGE_SIZE: &str = "list_page_size";

const BACKUP_KEYS: [&str; 6] = [
    TIMEZONE,
    DEFAULT_SCHEDULE,
    DEFAULT_KEEP_LAST,
    DEFAULT_MAX_AGE_DAYS,
    REPORT_STATUS_TO_ANICA,
    HISTORY_RETENTION_MONTHS,
];

const KEEP_LAST_WHEN_NEVER_STORED: u32 = 3;

#[model]
pub struct Setting {
    pub id: i64,
    pub key: String,
    pub value: Option<Value>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl Setting {
    pub async fn put(key: &str, value: Option<Value>) -> laravel::Result<()> {
        Setting::update_or_create(Setting::key.eq(key), create!(Setting { value, .. })).await?;

        Ok(())
    }

    async fn stored(keys: &[&str]) -> laravel::Result<HashMap<String, Option<Value>>> {
        let rows = Setting::query().filter(Setting::key.is_in(keys.to_vec())).get().await?;

        Ok(rows.into_iter().map(|row| (row.key, row.value)).collect())
    }

    async fn forget(keys: &[&str]) -> laravel::Result<()> {
        Setting::query()
            .filter(Setting::key.is_in(keys.to_vec()))
            .delete()
            .await?;

        Ok(())
    }
}

/// What a stored key holds: absent from the table, present without a value, or present with one.
type Stored = HashMap<String, Option<Value>>;

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct BackupSettings {
    pub timezone: String,
    pub default_schedule: BackupSchedule,
    pub default_keep_last: Option<u32>,
    pub default_max_age_days: Option<u32>,
    pub reports_status_to_anica: bool,
    /// How many months of synchronization history are kept.
    pub history_months: u32,
}

impl BackupSettings {
    pub async fn load() -> laravel::Result<Self> {
        let stored = Setting::stored(&BACKUP_KEYS).await?;

        Ok(Self {
            timezone: timezone(&stored),
            default_schedule: value(&stored, DEFAULT_SCHEDULE)
                .and_then(|schedule| serde_json::from_value(schedule.clone()).ok())
                .unwrap_or(BackupSchedule::Weekly),
            default_keep_last: keep_last(&stored),
            default_max_age_days: value(&stored, DEFAULT_MAX_AGE_DAYS).and_then(|days| whole_number(days, 1..=36_500)),
            reports_status_to_anica: value(&stored, REPORT_STATUS_TO_ANICA) == Some(&Value::Bool(true)),
            history_months: value(&stored, HISTORY_RETENTION_MONTHS)
                .and_then(|months| whole_number(months, 1..=120))
                .filter(|months| HISTORY_MONTHS.contains(months))
                .unwrap_or(DEFAULT_HISTORY_MONTHS),
        })
    }

    pub async fn reset() -> laravel::Result<()> {
        Setting::forget(&BACKUP_KEYS).await
    }

    /// Stores the form's settings together, then the reporting flag. A cleared number is stored empty, which
    /// reads as "keep every snapshot" or "never", not as the default.
    pub async fn store(&self) -> laravel::Result<()> {
        let number = |value: Option<u32>| value.map(|value| json!(value));
        let settings = self.clone();

        write_transaction(async move |_| {
            Setting::put(TIMEZONE, Some(json!(settings.timezone))).await?;
            Setting::put(DEFAULT_SCHEDULE, Some(json!(settings.default_schedule))).await?;
            Setting::put(DEFAULT_KEEP_LAST, number(settings.default_keep_last)).await?;
            Setting::put(DEFAULT_MAX_AGE_DAYS, number(settings.default_max_age_days)).await?;
            Setting::put(HISTORY_RETENTION_MONTHS, Some(json!(settings.history_months))).await
        })
        .await?;

        Setting::put(REPORT_STATUS_TO_ANICA, Some(json!(self.reports_status_to_anica))).await
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ListView {
    Paginated,
    Full,
}

/// Which of an anime's or manga's titles the lists show first. The other two follow as fallbacks: English then
/// romaji then Japanese, romaji then English then Japanese, or Japanese then romaji then English.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum TitleLanguage {
    English,
    Romaji,
    Japanese,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct DisplaySettings {
    pub list_view: ListView,
    pub title_language: TitleLanguage,
    /// Entries to a page of a list in the paginated view.
    pub page_size: u32,
}

impl DisplaySettings {
    pub async fn load() -> laravel::Result<Self> {
        let stored = Setting::stored(&[LIST_VIEW, TITLE_LANGUAGE, LIST_PAGE_SIZE]).await?;

        Ok(Self {
            list_view: value(&stored, LIST_VIEW)
                .and_then(|view| serde_json::from_value(view.clone()).ok())
                .unwrap_or(ListView::Paginated),
            title_language: value(&stored, TITLE_LANGUAGE)
                .and_then(|language| serde_json::from_value(language.clone()).ok())
                .unwrap_or(TitleLanguage::Romaji),
            page_size: value(&stored, LIST_PAGE_SIZE)
                .and_then(|size| whole_number(size, 1..=1000))
                .filter(|size| LIST_PAGE_SIZES.contains(size))
                .unwrap_or(DEFAULT_LIST_PAGE_SIZE),
        })
    }

    pub async fn reset() -> laravel::Result<()> {
        Setting::forget(&[LIST_VIEW, TITLE_LANGUAGE, LIST_PAGE_SIZE]).await
    }

    pub async fn store(&self) -> laravel::Result<()> {
        Setting::put(LIST_VIEW, Some(json!(self.list_view))).await?;
        Setting::put(TITLE_LANGUAGE, Some(json!(self.title_language))).await?;
        Setting::put(LIST_PAGE_SIZE, Some(json!(self.page_size))).await
    }
}

fn value<'a>(stored: &'a Stored, key: &str) -> Option<&'a Value> {
    stored.get(key)?.as_ref()
}

fn timezone(stored: &Stored) -> String {
    value(stored, TIMEZONE)
        .and_then(Value::as_str)
        .filter(|name| laravel::now().in_tz(name).is_ok())
        .unwrap_or("UTC")
        .to_owned()
}

// A key that was never stored keeps the latest three; one stored empty means every snapshot is kept...
fn keep_last(stored: &Stored) -> Option<u32> {
    match stored.get(DEFAULT_KEEP_LAST) {
        None => Some(KEEP_LAST_WHEN_NEVER_STORED),
        Some(None | Some(Value::Null)) => None,
        Some(Some(count)) => whole_number(count, 1..=100_000).or(Some(KEEP_LAST_WHEN_NEVER_STORED)),
    }
}

fn whole_number(value: &Value, range: RangeInclusive<u32>) -> Option<u32> {
    let number = u32::try_from(value.as_u64()?).ok()?;

    range.contains(&number).then_some(number)
}
