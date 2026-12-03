use laravel::cache;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde::{Deserialize, Serialize};

use crate::constants::{SCHEDULER_HEARTBEAT_RECENT, SCHEDULER_WATCH_REFRESH};

const BEAT_KEY: &str = "scheduler:last-beat";
const WATCH_KEY: &str = "scheduler:watch";

/// Entries only matter for a few minutes; the lifetime just keeps a dead scheduler's keys from living forever.
const KEPT_FOR_DAYS: i64 = 30;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SchedulerStatus {
    Waiting,
    Healthy,
    Unhealthy,
}

/// How long somebody has been looking at the scheduler without it reporting in.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
struct Watch {
    since: Timestamp,
    seen: Timestamp,
}

/// The scheduler writes a beat every minute; the dashboard reads it. Both live in the cache store (the
/// `database` store, shared by the processes), so showing the status never writes to the domain tables.
pub struct SchedulerHeartbeat;

impl SchedulerHeartbeat {
    pub async fn beat() -> laravel::Result<()> {
        cache::put(BEAT_KEY, laravel::now().timestamp(), KEPT_FOR_DAYS.days()).await
    }

    /// When the scheduler last reported in.
    pub async fn last_report() -> laravel::Result<Option<Timestamp>> {
        cache::get(BEAT_KEY).await
    }

    /// Called whenever the status is shown. A watch record that nobody refreshed for three minutes starts over,
    /// so a scheduler that was down while nobody looked gets a fresh chance to report in.
    pub async fn observe() -> laravel::Result<()> {
        let now = laravel::now().timestamp();
        let recent = SCHEDULER_HEARTBEAT_RECENT.as_secs().cast_signed().seconds();
        let refresh = SCHEDULER_WATCH_REFRESH.as_secs().cast_signed().seconds();

        let watch = match cache::get::<Watch>(WATCH_KEY).await? {
            Some(watch) if watch.seen.plus(recent) >= now => {
                if watch.seen.plus(refresh) >= now {
                    return Ok(());
                }

                Watch { seen: now, ..watch }
            }
            _ => Watch { since: now, seen: now },
        };

        cache::put(WATCH_KEY, watch, KEPT_FOR_DAYS.days()).await
    }

    pub async fn status() -> laravel::Result<SchedulerStatus> {
        let now = laravel::now().timestamp();
        let recent = SCHEDULER_HEARTBEAT_RECENT.as_secs().cast_signed().seconds();

        let beat = cache::get::<Timestamp>(BEAT_KEY).await?;

        if beat.is_some_and(|beat| beat.plus(recent) >= now) {
            return Ok(SchedulerStatus::Healthy);
        }

        let since = cache::get::<Watch>(WATCH_KEY).await?.map_or(now, |watch| watch.since);

        Ok(if since.plus(recent) >= now {
            SchedulerStatus::Waiting
        } else {
            SchedulerStatus::Unhealthy
        })
    }
}
