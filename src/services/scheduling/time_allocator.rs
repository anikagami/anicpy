use super::{administrator_zone, clock, minutes_of, offset_minutes, resolve_zone};
use crate::constants::{CHOSEN_TIME_SPACING_MINUTES, RANDOM_TIME_SPACING_MINUTES};
use crate::models::Connection;
use crate::support::BackupSchedule;

const DAY: i32 = 24 * 60;

/// The nearest account that runs too close to a time the administrator chose.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Conflict {
    pub username: String,
    pub schedule_time: String,
    /// The zone that time is read in, by name.
    pub zone: String,
    pub minutes_apart: u32,
}

/// A time of day for a new account: at least 30 minutes from every other scheduled account of the same
/// provider, or when no such time exists, the one with the most room.
pub async fn random_time(provider: &str) -> laravel::Result<String> {
    let administrator = administrator_zone().await?;
    let offset = offset_minutes(&resolve_zone(None, &administrator));
    let others = scheduled_accounts(provider, None, &administrator).await?;
    let occupied: Vec<i32> = others.iter().map(|other| other.utc_minute).collect();

    let minute = pick_minute(&occupied, offset, RANDOM_TIME_SPACING_MINUTES, random_index);

    Ok(clock(minute))
}

/// Whether `time` (read in `zone`, else the administrator's zone) is within ten minutes of another scheduled
/// account of the same provider, and if so the nearest one. `excluding` is the account being edited.
pub async fn conflicting_account(
    provider: &str,
    excluding: Option<i64>,
    time: &str,
    zone: Option<&str>,
) -> laravel::Result<Option<Conflict>> {
    let Some(minute) = minutes_of(time) else {
        return Ok(None);
    };

    let administrator = administrator_zone().await?;
    let utc_minute = to_utc_minute(minute as i32, offset_minutes(&resolve_zone(zone, &administrator)));
    let others = scheduled_accounts(provider, excluding, &administrator).await?;

    let nearest = others
        .into_iter()
        .map(|other| (distance(other.utc_minute, utc_minute), other))
        .min_by_key(|(apart, _)| *apart);

    Ok(nearest
        .filter(|(apart, _)| *apart < CHOSEN_TIME_SPACING_MINUTES as i32)
        .map(|(apart, other)| Conflict {
            username: other.username,
            schedule_time: other.schedule_time,
            zone: other.zone,
            minutes_apart: apart as u32,
        }))
}

struct Scheduled {
    utc_minute: i32,
    username: String,
    schedule_time: String,
    zone: String,
}

/// Disconnected accounts still count; only a manual schedule frees its time.
async fn scheduled_accounts(
    provider: &str,
    excluding: Option<i64>,
    administrator: &str,
) -> laravel::Result<Vec<Scheduled>> {
    let connections = Connection::query()
        .filter(Connection::provider.eq(provider))
        .filter(Connection::schedule.ne(BackupSchedule::Manual))
        .get()
        .await?;

    Ok(connections
        .into_iter()
        .filter(|connection| Some(connection.id) != excluding)
        .filter_map(|connection| {
            let local = minutes_of(&connection.schedule_time)? as i32;
            let zone = resolve_zone(connection.schedule_timezone.as_deref(), administrator);
            let offset = offset_minutes(&zone);

            Some(Scheduled {
                utc_minute: to_utc_minute(local, offset),
                username: connection.username,
                schedule_time: connection.schedule_time,
                zone,
            })
        })
        .collect())
}

/// Picks a minute of the administrator's day (as minutes after local midnight): uniformly among those at least
/// `spacing` away from every occupied UTC minute, else among those with the largest clearance.
pub fn pick_minute(occupied: &[i32], offset: i32, spacing: u32, pick: impl FnOnce(usize) -> usize) -> u32 {
    let clearances: Vec<(i32, i32)> = (0..DAY)
        .map(|local| (local, clearance(occupied, to_utc_minute(local, offset))))
        .collect();

    let enough: Vec<_> = clearances.iter().filter(|(_, room)| *room >= spacing as i32).collect();

    let candidates: Vec<_> = if enough.is_empty() {
        let best = clearances.iter().map(|(_, room)| *room).max().unwrap_or(0);

        clearances.iter().filter(|(_, room)| *room == best).collect()
    } else {
        enough
    };

    candidates[pick(candidates.len())].0 as u32
}

pub fn clearance(occupied: &[i32], utc_minute: i32) -> i32 {
    occupied
        .iter()
        .map(|other| distance(*other, utc_minute))
        .min()
        .unwrap_or(DAY)
}

pub fn to_utc_minute(local: i32, offset: i32) -> i32 {
    (local - offset).rem_euclid(DAY)
}

/// The distance on a clock that wraps at midnight.
fn distance(first: i32, second: i32) -> i32 {
    let apart = (first - second).rem_euclid(DAY);

    apart.min(DAY - apart)
}

fn random_index(length: usize) -> usize {
    (laravel::str::uuid().as_u128() % length as u128) as usize
}
