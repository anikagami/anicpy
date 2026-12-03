use app::actions::backups::dispatch_due_backups;
use app::console::{dispatch_due, recover_interrupted_backups, scheduler_heartbeat};
use app::jobs::RunBackup;
use app::models::{
    Connection, ConnectionList, DeviceAuthorization, DeviceAuthorizationState, ProviderConfiguration, Setting,
};
use app::services::scheduling::{
    SchedulePlan, SchedulerHeartbeat, SchedulerStatus, clearance, conflicting_account, pick_minute, random_time,
    reschedule, reschedule_from_now, to_utc_minute,
};
use app::support::{BackupSchedule, ConnectionStatus, MediaType, Trigger};
use laravel::model::{create, update};
use laravel::queue;
use laravel::task;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::json;

fn at(moment: &str) -> Timestamp {
    moment.parse().unwrap()
}

fn plan(schedule: BackupSchedule, time: &str, zone: Option<&str>) -> SchedulePlan {
    SchedulePlan::new(schedule, time, zone, "UTC").unwrap()
}

// 10.1 Next-backup calculator

#[test]
fn a_missed_occurrence_is_skipped_and_the_cadence_kept() {
    // Three weeks overdue: the claim moves on to the first occurrence in the future, still on its weekday.
    let plan = plan(BackupSchedule::Weekly, "03:00", Some("Europe/Berlin"));
    let claimed = at("2026-11-04T02:00:00Z");
    let now = at("2026-11-25T12:00:00Z");

    assert_eq!(plan.following(claimed, now), Some(at("2026-12-02T02:00:00Z")));
}

#[test]
fn the_following_occurrence_counts_from_the_claim_not_from_when_the_job_ran() {
    let plan = plan(BackupSchedule::EveryTwoWeeks, "03:00", None);

    let following = plan.following(at("2026-12-01T03:00:00Z"), at("2026-12-01T09:41:00Z"));

    assert_eq!(following, Some(at("2026-12-15T03:00:00Z")));
}

#[test]
fn the_time_of_day_is_kept_across_a_daylight_saving_change() {
    let plan = plan(BackupSchedule::Weekly, "03:00", Some("Europe/Berlin"));

    // 03:00 CET is 02:00Z; a week later, after the clocks went forward, 03:00 CEST is 01:00Z.
    let following = plan.following(at("2027-03-22T02:00:00Z"), at("2027-03-22T02:00:30Z"));

    assert_eq!(following, Some(at("2027-03-29T01:00:00Z")));
}

#[test]
fn monthly_means_a_fixed_thirty_days() {
    let plan = plan(BackupSchedule::Monthly, "06:30", None);

    let first = plan.first_due(at("2026-12-02T10:00:00Z"), at("2026-12-02T10:00:00Z"));

    assert_eq!(first, Some(at("2027-01-01T06:30:00Z")));
}

#[test]
fn changing_the_time_keeps_the_interval_counted_from_the_last_sync() {
    // Synced two days ago, time moved from 03:00 to 05:00: due in five days, not seven.
    let plan = plan(BackupSchedule::Weekly, "05:00", None);
    let now = at("2026-12-02T10:00:00Z");

    assert_eq!(
        plan.first_due(at("2026-11-30T10:00:00Z"), now),
        Some(at("2026-12-07T05:00:00Z"))
    );
}

#[test]
fn an_overdue_connection_gets_the_next_time_of_day_after_now() {
    let now = at("2026-12-02T10:00:00Z");
    let anchor = at("2026-10-01T10:00:00Z");

    let earlier = plan(BackupSchedule::Weekly, "03:00", None);
    let later = plan(BackupSchedule::Weekly, "12:00", None);

    assert_eq!(earlier.first_due(anchor, now), Some(at("2026-12-03T03:00:00Z")));
    assert_eq!(later.first_due(anchor, now), Some(at("2026-12-02T12:00:00Z")));
}

#[test]
fn a_manual_schedule_is_never_due() {
    let plan = plan(BackupSchedule::Manual, "03:00", None);
    let now = at("2026-12-02T10:00:00Z");

    assert_eq!(plan.first_due(now, now), None);
    assert_eq!(plan.following(now, now), None);
}

#[test]
fn an_unknown_zone_falls_back_to_the_administrators() {
    let plan = SchedulePlan::new(BackupSchedule::Weekly, "03:00", Some("Not/AZone"), "Europe/Berlin").unwrap();

    let first = plan.first_due(at("2026-12-02T10:00:00Z"), at("2026-12-02T10:00:00Z"));

    assert_eq!(first, Some(at("2026-12-09T02:00:00Z")));
}

#[laravel::test]
async fn rescheduling_stores_the_next_backup_only_for_a_connected_account(_app: Application) -> laravel::Result<()> {
    let mut connection = create!(Connection::factory() { schedule_time: "04:15" }).await?;

    reschedule_from_now(&mut connection).await?;

    let next = Connection::find_or_fail(connection.id).await?.next_backup_at.unwrap();
    let a_week = laravel::now().timestamp().plus(7.days());
    assert!(next > laravel::now().timestamp().plus(6.days()) && next <= a_week.plus(1.day()));

    update!(connection {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    reschedule_from_now(&mut connection).await?;

    assert_eq!(Connection::find_or_fail(connection.id).await?.next_backup_at, None);

    Ok(())
}

#[laravel::test]
async fn rescheduling_anchors_on_the_last_sync(app: Application) -> laravel::Result<()> {
    app.travel_to(at("2026-12-02T10:00:00Z"));

    let mut connection = create!(Connection::factory() {
        schedule_time: "05:00",
        last_synced_at: at("2026-11-30T10:00:00Z"),
    })
    .await?;

    reschedule(&mut connection).await?;

    let stored = Connection::find_or_fail(connection.id).await?;
    assert_eq!(stored.next_backup_at, Some(at("2026-12-07T05:00:00Z")));

    Ok(())
}

// 10.2 Time-of-day allocator

#[test]
fn a_chosen_minute_keeps_its_distance_from_every_taken_time() {
    let taken = [0, 6 * 60, 12 * 60, 18 * 60];

    for pick in [0, 1, 100, 10_000] {
        let minute = pick_minute(&taken, 0, 30, |length| pick % length);

        assert!(clearance(&taken, minute as i32) >= 30);
    }
}

#[test]
fn the_administrators_offset_moves_the_day_but_not_the_distance() {
    // 02:00 in UTC+2 is midnight UTC, which is taken.
    let taken = [0];

    for pick in 0..1440 {
        let minute = pick_minute(&taken, 120, 30, |length| pick % length) as i32;

        assert!(clearance(&taken, to_utc_minute(minute, 120)) >= 30);
    }
}

#[test]
fn a_crowded_day_falls_back_to_the_most_room() {
    let taken: Vec<i32> = (0..1440).step_by(20).collect();

    for pick in 0..50 {
        let minute = pick_minute(&taken, 0, 30, |length| pick % length) as i32;

        assert_eq!(clearance(&taken, minute), 10);
    }
}

#[test]
fn clearance_wraps_around_midnight() {
    assert_eq!(clearance(&[23 * 60 + 50], 10), 20);
    assert_eq!(clearance(&[], 10), 1440);
}

#[laravel::test]
async fn a_new_accounts_time_avoids_scheduled_accounts_of_the_same_provider(_app: Application) -> laravel::Result<()> {
    Setting::put("timezone", Some(json!("Europe/Berlin"))).await?;

    for time in ["00:00", "06:00", "12:00", "18:00"] {
        create!(Connection::factory() { provider: "anica", schedule_time: time }).await?;
    }

    // Other providers and manual schedules take up no room.
    create!(Connection::factory() { provider: "mal", schedule_time: "09:00" }).await?;
    create!(Connection::factory() { provider: "anica", schedule_time: "03:00", schedule: BackupSchedule::Manual })
        .await?;

    for _ in 0..30 {
        let time = random_time("anica").await?;
        let (hours, minutes) = time.split_once(':').unwrap();
        let minute = hours.parse::<i32>().unwrap() * 60 + minutes.parse::<i32>().unwrap();
        let taken = [0, 360, 720, 1080];

        assert!(
            clearance(&taken, minute) >= 30,
            "{time} is too close to another account"
        );
    }

    Ok(())
}

#[laravel::test]
async fn a_hand_chosen_time_names_the_nearest_conflict(_app: Application) -> laravel::Result<()> {
    let near = create!(Connection::factory() { provider: "anica", username: "near", schedule_time: "10:05" }).await?;
    create!(Connection::factory() { provider: "anica", username: "far", schedule_time: "10:09" }).await?;
    create!(Connection::factory() { provider: "mal", username: "other", schedule_time: "10:00" }).await?;
    create!(Connection::factory() {
        provider: "anica",
        username: "manual",
        schedule_time: "10:00",
        schedule: BackupSchedule::Manual,
    })
    .await?;

    let conflict = conflicting_account("anica", None, "10:03", None).await?.unwrap();
    assert_eq!((conflict.username.as_str(), conflict.minutes_apart), ("near", 2));
    assert_eq!(conflict.schedule_time, "10:05");

    // Ten minutes apart is allowed, and the account being edited never conflicts with itself.
    assert_eq!(conflicting_account("anica", Some(near.id), "10:19", None).await?, None);
    assert_eq!(
        conflicting_account("anica", Some(near.id), "10:05", None)
            .await?
            .map(|c| c.username),
        Some("far".to_owned())
    );
    assert_eq!(conflicting_account("anica", None, "11:00", None).await?, None);

    Ok(())
}

// 10.3 Due-backup dispatcher

fn now() -> Timestamp {
    at("2026-12-02T10:00:00Z")
}

async fn due_connection(next_backup_at: Timestamp) -> laravel::Result<Connection> {
    let connection = create!(Connection::factory() {
        provider: "anica",
        schedule_time: "03:00",
        schedule_timezone: "Europe/Berlin",
        next_backup_at: next_backup_at,
    })
    .await?;
    create!(ConnectionList {
        connection: &connection,
        media_type: MediaType::Manga
    })
    .await?;

    Ok(connection)
}

#[laravel::test]
async fn a_due_account_is_queued_once_per_list_and_moves_to_the_next_occurrence_on_its_cadence(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    // Weekly at 03:00 Berlin, three weeks overdue.
    let connection = due_connection(at("2026-11-11T02:00:00Z")).await?;

    assert_eq!(dispatch_due_backups().await?, 1);

    jobs.assert_pushed_times::<RunBackup>(2);
    jobs.assert_pushed_where::<RunBackup>(|job| {
        job.connection.id == connection.id && job.trigger == Trigger::Scheduled && !job.limited
    });
    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.next_backup_at, Some(at("2026-12-09T02:00:00Z")));

    // The claim moved on, so the next tick has nothing to do.
    assert_eq!(dispatch_due_backups().await?, 0);
    jobs.assert_pushed_times::<RunBackup>(2);

    Ok(())
}

#[laravel::test]
async fn a_due_account_still_waiting_for_its_lists_is_not_queued(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let mut connection = due_connection(at("2026-12-02T09:00:00Z")).await?;
    update!(connection {
        lists_chosen_at: None::<Timestamp>
    })
    .await?;

    assert_eq!(dispatch_due_backups().await?, 0);

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn an_account_that_is_not_yet_due_waits(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    due_connection(now().plus(1.minute())).await?;

    assert_eq!(dispatch_due_backups().await?, 0);
    jobs.assert_nothing_pushed();

    app.travel(2.minutes());
    assert_eq!(dispatch_due_backups().await?, 1);

    Ok(())
}

#[laravel::test]
async fn manual_disconnected_and_flagged_accounts_are_never_selected(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let due = now().minus(1.hour());

    create!(Connection::factory() { schedule: BackupSchedule::Manual, next_backup_at: due }).await?;
    create!(Connection::factory() { status: ConnectionStatus::Disconnected, next_backup_at: due }).await?;
    create!(Connection::factory() { status: ConnectionStatus::ReauthorizationRequired, next_backup_at: due }).await?;

    assert_eq!(dispatch_due_backups().await?, 0);
    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn two_simultaneous_ticks_queue_one_backup_per_list(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    due_connection(now().minus(1.hour())).await?;

    let (first, second) = task::join!(dispatch_due_backups(), dispatch_due_backups());

    assert_eq!(first? + second?, 1);
    jobs.assert_pushed_times::<RunBackup>(2);

    Ok(())
}

#[laravel::test]
async fn an_account_without_an_enabled_list_is_claimed_but_queues_nothing(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection = due_connection(now().minus(1.hour())).await?;
    update!(ConnectionList::query().filter(ConnectionList::connection_id.eq(connection.id)) { enabled: false }).await?;

    assert_eq!(dispatch_due_backups().await?, 1);
    jobs.assert_nothing_pushed();
    assert!(Connection::find_or_fail(connection.id).await?.next_backup_at.unwrap() > now());

    Ok(())
}

// 10.4 Scheduled tasks and heartbeat

#[laravel::test]
async fn the_scheduled_dispatch_task_queues_due_backups(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    due_connection(now().minus(1.hour())).await?;

    dispatch_due().await?;

    jobs.assert_pushed_times::<RunBackup>(2);

    Ok(())
}

#[laravel::test]
async fn the_scheduler_is_waiting_until_it_beats_or_somebody_has_watched_for_three_minutes(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());

    // A new install: nobody has watched yet, so the scheduler gets a chance to report in.
    SchedulerHeartbeat::observe().await?;
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Waiting);

    app.travel(2.minutes());
    SchedulerHeartbeat::observe().await?;
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Waiting);

    // Watched for more than three minutes without a beat.
    app.travel(2.minutes());
    SchedulerHeartbeat::observe().await?;
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Unhealthy);

    // The first beat makes it healthy at once.
    scheduler_heartbeat().await?;
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Healthy);

    Ok(())
}

#[laravel::test]
async fn a_beat_stays_healthy_for_three_minutes_and_then_lapses(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    scheduler_heartbeat().await?;
    SchedulerHeartbeat::observe().await?;

    // The dashboard keeps polling, so the watch runs unbroken.
    for _ in 0..3 {
        app.travel(1.minute());
        SchedulerHeartbeat::observe().await?;
    }
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Healthy);

    app.travel(1.minute());
    SchedulerHeartbeat::observe().await?;
    // Somebody has been watching since the first look, four minutes ago.
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Unhealthy);

    Ok(())
}

#[laravel::test]
async fn watching_again_after_a_long_absence_gives_the_scheduler_a_fresh_chance(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    SchedulerHeartbeat::observe().await?;

    app.travel(1.hour());
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Unhealthy);

    // The old record is stale, so the next look starts a new watch.
    SchedulerHeartbeat::observe().await?;
    assert_eq!(SchedulerHeartbeat::status().await?, SchedulerStatus::Waiting);

    Ok(())
}

#[laravel::test]
async fn the_hourly_task_prunes_old_finished_device_sessions_only(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let configuration = ProviderConfiguration::factory().create().await?;
    let old = now().minus(2.days());

    let finished_long_ago = create!(DeviceAuthorization::factory() {
        provider_configuration: &configuration,
        state: DeviceAuthorizationState::Completed,
        expires_at: old,
        updated_at: old,
    })
    .await?;
    let finished_recently = create!(DeviceAuthorization::factory() {
        provider_configuration: &configuration,
        state: DeviceAuthorizationState::Completed,
    })
    .await?;
    let pending = create!(DeviceAuthorization::factory() { provider_configuration: &configuration }).await?;

    recover_interrupted_backups().await?;

    assert!(DeviceAuthorization::find(finished_long_ago.id).await?.is_none());
    assert!(DeviceAuthorization::find(finished_recently.id).await?.is_some());
    assert!(DeviceAuthorization::find(pending.id).await?.is_some());

    Ok(())
}
