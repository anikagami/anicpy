use laravel::model::update;
use laravel::time::civil::Date;
use laravel::time::{Timestamp, ToSpan, ZonedDateTime};

use super::{administrator_zone, minutes_of, resolve_zone};
use crate::models::Connection;
use crate::support::{BackupSchedule, ConnectionStatus};

/// A connection's schedule, ready to compute with. Occurrences are worked out in the connection's zone so the
/// time of day survives daylight saving changes, and stored in UTC.
#[derive(Clone, Debug)]
pub struct SchedulePlan {
    schedule: BackupSchedule,
    minutes_after_midnight: u32,
    zone: String,
}

impl SchedulePlan {
    pub fn new(schedule: BackupSchedule, time: &str, own_zone: Option<&str>, administrator_zone: &str) -> Option<Self> {
        Some(Self {
            schedule,
            minutes_after_midnight: minutes_of(time)?,
            zone: resolve_zone(own_zone, administrator_zone),
        })
    }

    pub async fn of(connection: &Connection) -> laravel::Result<Option<Self>> {
        let administrator = administrator_zone().await?;

        Ok(Self::new(
            connection.schedule,
            &connection.schedule_time,
            connection.schedule_timezone.as_deref(),
            &administrator,
        ))
    }

    /// One interval after `anchor`, at the time of day. A connection that is already overdue gets the next
    /// time of day after `now` instead. Nothing is due on a manual schedule.
    pub fn first_due(&self, anchor: Timestamp, now: Timestamp) -> Option<Timestamp> {
        let days = self.schedule.interval_days()?;
        let due = self.at(self.local_date(anchor)?.checked_add(i64::from(days).days()).ok()?)?;

        if due > now {
            return Some(due);
        }

        let today = self.at(self.local_date(now)?)?;

        if today > now {
            return Some(today);
        }

        self.at(self.local_date(now)?.tomorrow().ok()?)
    }

    /// The occurrence after the claimed one: whole intervals from the claimed time, never from when the job
    /// ran, until the result lies in the future. A missed occurrence is never made up.
    pub fn following(&self, claimed: Timestamp, now: Timestamp) -> Option<Timestamp> {
        let days = i64::from(self.schedule.interval_days()?);
        let mut date = self.local_date(claimed)?;

        loop {
            date = date.checked_add(days.days()).ok()?;
            let due = self.at(date)?;

            if due > now {
                return Some(due);
            }
        }
    }

    fn local_date(&self, moment: Timestamp) -> Option<Date> {
        let zoned: ZonedDateTime = moment.in_tz(&self.zone).ok()?;

        Some(zoned.date())
    }

    fn at(&self, date: Date) -> Option<Timestamp> {
        let hours = i8::try_from(self.minutes_after_midnight / 60).ok()?;
        let minutes = i8::try_from(self.minutes_after_midnight % 60).ok()?;

        Some(date.at(hours, minutes, 0, 0).in_tz(&self.zone).ok()?.timestamp())
    }
}

/// After the administrator changes a connection's schedule, time or zone. The anchor is the last sync, so
/// moving the time of day does not push the next backup out by a whole interval.
pub async fn reschedule(connection: &mut Connection) -> laravel::Result<()> {
    let anchor = connection.last_synced_at.unwrap_or_else(|| laravel::now().timestamp());

    persist(connection, anchor).await
}

/// After an account is paired or reconnected: a full interval from now.
pub async fn reschedule_from_now(connection: &mut Connection) -> laravel::Result<()> {
    persist(connection, laravel::now().timestamp()).await
}

async fn persist(connection: &mut Connection, anchor: Timestamp) -> laravel::Result<()> {
    let next = match SchedulePlan::of(connection).await? {
        Some(plan) if connection.status == ConnectionStatus::Connected => {
            plan.first_due(anchor, laravel::now().timestamp())
        }
        _ => None,
    };

    update!(connection { next_backup_at: next }).await?;

    Ok(())
}
