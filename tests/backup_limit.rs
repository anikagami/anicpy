mod support;

use app::actions::backups::{Requested, manual_limit, request_backups};
use app::jobs::RunBackup;
use app::models::{BackupRun, Connection, ConnectionList, Setting};
use app::support::{ConnectionStatus, MediaType, RunStatus, Trigger};
use laravel::model::{create, update};
use laravel::queue;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::json;

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
}

async fn connection_with(last_synced: Option<Timestamp>) -> laravel::Result<(Connection, ConnectionList)> {
    let connection = create!(Connection::factory() { provider: "anica", username: "ada" }).await?;
    let mut list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();
    update!(list {
        last_synced_at: last_synced
    })
    .await?;

    Ok((connection, list))
}

async fn failed_run(connection: &Connection, media_type: MediaType, finished_at: Timestamp) -> laravel::Result<()> {
    create!(BackupRun {
        connection: connection,
        media_type: media_type,
        trigger: Trigger::Manual,
        status: RunStatus::Failed,
        started_at: finished_at.minus(1.minute()),
        finished_at: finished_at,
    })
    .await?;

    Ok(())
}

// 9.1 Manual limit

#[laravel::test]
async fn a_list_is_free_when_it_never_synced(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let (_, list) = connection_with(None).await?;

    assert_eq!(manual_limit(&list).await?, None);

    Ok(())
}

#[laravel::test]
async fn a_synced_list_is_limited_for_twenty_four_hours(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let (_, list) = connection_with(Some(now().minus(23.hours()))).await?;

    let limit = manual_limit(&list).await?.unwrap();
    assert_eq!(limit.until, now().plus(1.hour()));
    assert!(!limit.after_failure);

    app.travel(2.hours());
    assert_eq!(manual_limit(&list).await?, None);

    Ok(())
}

#[laravel::test]
async fn a_failed_run_pauses_the_list_for_five_minutes_from_when_it_finished(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let (connection, list) = connection_with(None).await?;
    failed_run(&connection, MediaType::Anime, now().minus(2.minutes())).await?;

    let limit = manual_limit(&list).await?.unwrap();
    assert_eq!(limit.until, now().plus(3.minutes()));
    assert!(limit.after_failure);

    app.travel(4.minutes());
    assert_eq!(manual_limit(&list).await?, None);

    Ok(())
}

#[laravel::test]
async fn a_failed_run_without_a_finish_time_counts_from_its_start(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let (connection, list) = connection_with(None).await?;
    create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        status: RunStatus::Failed,
        started_at: now().minus(1.minute()),
    })
    .await?;

    assert_eq!(manual_limit(&list).await?.unwrap().until, now().plus(4.minutes()));

    Ok(())
}

#[laravel::test]
async fn the_later_time_wins_and_only_the_failures_of_the_same_list_count(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let (connection, list) = connection_with(Some(now().minus(23.hours()))).await?;
    failed_run(&connection, MediaType::Anime, now().minus(1.minute())).await?;
    failed_run(&connection, MediaType::Manga, now()).await?;

    let limit = manual_limit(&list).await?.unwrap();

    assert_eq!(limit.until, now().plus(1.hour()));
    assert!(!limit.after_failure);

    Ok(())
}

// The queue helper

#[laravel::test]
async fn a_connected_account_queues_one_job_per_enabled_list(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let (connection, _) = connection_with(None).await?;
    create!(ConnectionList {
        connection: &connection,
        media_type: MediaType::Manga
    })
    .await?;
    create!(ConnectionList {
        connection: &Connection::factory().create().await?,
        media_type: MediaType::Manga
    })
    .await?;

    let requested = request_backups(&connection, Trigger::Manual, true).await?;

    assert_eq!(requested, Requested::Queued(2));
    jobs.assert_pushed_times::<RunBackup>(2);
    jobs.assert_pushed_where::<RunBackup>(|job| {
        job.connection.id == connection.id
            && job.trigger == Trigger::Manual
            && job.limited
            && job.media_type == MediaType::Manga
    });

    Ok(())
}

#[laravel::test]
async fn disabled_lists_are_not_queued(_app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let (connection, mut list) = connection_with(None).await?;
    create!(ConnectionList {
        connection: &connection,
        media_type: MediaType::Manga,
        enabled: false
    })
    .await?;

    request_backups(&connection, Trigger::Scheduled, false).await?;
    jobs.assert_pushed_times::<RunBackup>(1);

    update!(list { enabled: false }).await?;
    assert_eq!(
        request_backups(&connection, Trigger::Scheduled, false).await?,
        Requested::Queued(0)
    );

    Ok(())
}

#[laravel::test]
async fn an_account_that_is_not_connected_is_not_queued(_app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();

    for status in [
        ConnectionStatus::Disconnected,
        ConnectionStatus::ReauthorizationRequired,
    ] {
        let connection = create!(Connection::factory() { status: status }).await?;

        assert_eq!(
            request_backups(&connection, Trigger::Manual, true).await?,
            Requested::NotConnected
        );
    }

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn an_account_whose_lists_are_not_chosen_yet_is_not_queued(_app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let connection = create!(Connection::factory() { provider: "mal", lists_chosen_at: None::<Timestamp> }).await?;

    for (trigger, limited) in [(Trigger::Manual, true), (Trigger::Scheduled, false)] {
        assert_eq!(
            request_backups(&connection, trigger, limited).await?,
            Requested::ChoosingLists
        );
    }

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn only_the_free_lists_are_queued_and_the_connection_is_blocked_when_none_is(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let (connection, _) = connection_with(Some(now().minus(1.hour()))).await?;
    let mut manga = create!(ConnectionList {
        connection: &connection,
        media_type: MediaType::Manga,
        last_synced_at: now().minus(2.hours()),
    })
    .await?;

    // Both lists are limited: refused, with the earliest free time.
    let refused = request_backups(&connection, Trigger::Manual, true).await?;
    assert_eq!(
        refused,
        Requested::Refused(
            "Backups of Anica · ada by hand are limited to one every 24 hours. The next one is available at Dec 3, 2026 08:00 UTC."
                .to_owned()
        )
    );
    jobs.assert_nothing_pushed();

    // Unlimited requests (the scheduler, a new pairing) ignore the window.
    assert_eq!(
        request_backups(&connection, Trigger::Scheduled, false).await?,
        Requested::Queued(2)
    );

    // One free list is enough, and only it is queued.
    update!(manga {
        last_synced_at: None::<Timestamp>
    })
    .await?;
    assert_eq!(
        request_backups(&connection, Trigger::Manual, true).await?,
        Requested::Queued(1)
    );
    jobs.assert_pushed_where::<RunBackup>(|job| job.limited && job.media_type == MediaType::Manga);

    Ok(())
}

#[laravel::test]
async fn the_refusal_after_a_failure_names_the_time_in_the_administrators_zone(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    Setting::put("timezone", Some(json!("Europe/Berlin"))).await?;
    let (connection, _) = connection_with(None).await?;
    failed_run(&connection, MediaType::Anime, now()).await?;

    assert_eq!(
        request_backups(&connection, Trigger::Manual, true).await?,
        Requested::Refused(
            "The last backup of Anica · ada failed. Backups by hand are paused for 5 minutes after a failure, so the next one is available at Dec 2, 2026 11:05 CET."
                .to_owned()
        )
    );

    Ok(())
}
