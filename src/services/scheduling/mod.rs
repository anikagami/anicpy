//! When backups are due and at which time of day each account runs. Spec: `docu/functionality/scheduling.md`.

mod heartbeat;
mod next_backup;
mod time_allocator;

pub use heartbeat::{SchedulerHeartbeat, SchedulerStatus};
pub use next_backup::{SchedulePlan, reschedule, reschedule_from_now};
pub use time_allocator::{Conflict, clearance, conflicting_account, pick_minute, random_time, to_utc_minute};

use laravel::time::tz::TimeZone;

use crate::models::BackupSettings;

/// The zone a time of day is read in: the connection's own, else the administrator's, else UTC. A name the
/// zone database doesn't know is skipped.
pub(crate) fn resolve_zone(own: Option<&str>, administrator: &str) -> String {
    [own, Some(administrator)]
        .into_iter()
        .flatten()
        .find(|name| TimeZone::get(name).is_ok())
        .unwrap_or("UTC")
        .to_owned()
}

pub(crate) async fn administrator_zone() -> laravel::Result<String> {
    Ok(BackupSettings::load().await?.timezone)
}

/// `HH:MM` as minutes after midnight.
pub(crate) fn minutes_of(time: &str) -> Option<u32> {
    let (hours, minutes) = time.split_once(':')?;
    let valid = |part: &str| part.len() == 2 && part.bytes().all(|byte| byte.is_ascii_digit());

    if !valid(hours) || !valid(minutes) {
        return None;
    }

    let (hours, minutes) = (hours.parse::<u32>().ok()?, minutes.parse::<u32>().ok()?);

    (hours < 24 && minutes < 60).then_some(hours * 60 + minutes)
}

pub(crate) fn clock(minutes: u32) -> String {
    format!("{:02}:{:02}", minutes / 60, minutes % 60)
}

/// The zone's offset from UTC right now, in minutes.
pub(crate) fn offset_minutes(zone: &str) -> i32 {
    laravel::now()
        .in_tz(zone)
        .map_or(0, |now| now.offset().seconds().div_euclid(60))
}
