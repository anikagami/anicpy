use app::jobs::RunBackup;
use app::models::{BackupRun, Connection, ConnectionList, ListVersion, Snapshot};
use app::services::scheduling::SchedulerHeartbeat;
use app::support::{ConnectionStatus, MediaType, RunStatus, Trigger};
use laravel::model::{create, update};
use laravel::queue;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::json;

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
}

async fn account(provider: &str, username: &str, status: ConnectionStatus) -> laravel::Result<Connection> {
    create!(Connection::factory() { provider: provider, username: username, status: status }).await
}

async fn run(
    connection: &Connection,
    media_type: MediaType,
    status: RunStatus,
    started: Timestamp,
) -> laravel::Result<BackupRun> {
    create!(BackupRun {
        connection: connection,
        media_type: media_type,
        trigger: Trigger::Scheduled,
        status: status,
        started_at: started,
    })
    .await
}

// 11.1 Real dashboard data

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_empty_installation_shows_zeros_and_a_waiting_scheduler(app: Application) {
    app.get("/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Dashboard")
        .equals("stats.accounts", 0)
        .equals("stats.needsAttention", 0)
        .equals("stats.snapshots", 0)
        .equals("stats.storageBytes", 0)
        .equals("scheduler.status", "waiting")
        .equals("scheduler.lastReport", json!(null))
        .has_count("accounts", 0)
        .has_count("recentRuns", 0);
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_disconnected_account_has_no_card_but_its_runs_appear_in_recent_activity(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    account("anica", "active", ConnectionStatus::Connected).await?;
    let gone = account("anilist", "gone", ConnectionStatus::Disconnected).await?;
    run(&gone, MediaType::Anime, RunStatus::Completed, now().minus(1.day())).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("stats.accounts", 1)
        .has_count("accounts", 1)
        .first("accounts", |card| card.equals("username", "active").etc())
        .has_count("recentRuns", 1)
        .first("recentRuns", |run| run.equals("account.username", "gone").etc());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn cards_are_ordered_by_provider_then_username(app: Application) -> laravel::Result<()> {
    account("mal", "zed", ConnectionStatus::Connected).await?;
    account("anica", "beta", ConnectionStatus::Connected).await?;
    account("anica", "alpha", ConnectionStatus::Connected).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("accounts.0.username", "alpha")
        .equals("accounts.1.username", "beta")
        .equals("accounts.2.username", "zed")
        // The front end knows the page slug, not the stored identifier.
        .equals("accounts.2.provider", "myanimelist");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_card_carries_its_health_lists_and_latest_versions(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let mut connection = account("anica", "ada", ConnectionStatus::Connected).await?;
    update!(connection {
        display_name: "Ada (main)",
        last_synced_at: now().minus(2.minutes()),
        last_changed_at: now().minus(1.hour()),
        next_backup_at: now().plus(6.days()),
    })
    .await?;

    let mut anime = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();
    let version = create!(ListVersion::factory() {
        connection: &connection,
        media_type: MediaType::Anime,
        version_number: 5,
        entry_count: 14
    })
    .await?;
    update!(anime {
        current_version_id: version.id
    })
    .await?;
    // A list with nothing backed up yet has no button and no version.
    create!(ConnectionList {
        connection: &connection,
        media_type: MediaType::Manga
    })
    .await?;

    app.get("/dashboard").await.assert_inertia().first("accounts", |card| {
        card.equals("id", connection.uuid.to_string())
            .equals("displayName", "Ada (main)")
            .equals("status", "connected")
            .equals("health", "healthy")
            .equals("healthDetail", json!(null))
            .equals("lists", json!(["anime"]))
            .equals(
                "latestVersions",
                json!([{ "media": "anime", "version": 5, "entries": 14 }]),
            )
            .equals("nextBackup", "2026-12-08T10:00:00Z")
            .etc()
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn attention_is_counted_from_the_health_of_the_cards(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    account("anica", "flagged", ConnectionStatus::ReauthorizationRequired).await?;
    let failing = account("anica", "failing", ConnectionStatus::Connected).await?;
    let mut failed = run(&failing, MediaType::Anime, RunStatus::Failed, now()).await?;
    update!(failed {
        error: "AniList responded with HTTP 503."
    })
    .await?;
    account("anica", "fine", ConnectionStatus::Connected).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("stats.accounts", 3)
        .equals("stats.needsAttention", 2)
        .equals("accounts.0.username", "failing")
        .equals("accounts.0.health", "last_backup_failed")
        .equals("accounts.0.healthDetail", "AniList responded with HTTP 503.")
        .equals("accounts.1.health", "waiting_for_first_backup")
        .equals("accounts.2.health", "needs_reauthorization");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn snapshot_stats_sum_every_connection(app: Application) -> laravel::Result<()> {
    let first = account("anica", "one", ConnectionStatus::Connected).await?;
    let second = account("anica", "two", ConnectionStatus::Disconnected).await?;
    create!(Snapshot::factory() { connection: &first, size_bytes: 1000 }).await?;
    create!(Snapshot::factory() { connection: &first, version_number: 2, size_bytes: 500 }).await?;
    create!(Snapshot::factory() { connection: &second, size_bytes: 24 }).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("stats.snapshots", 3)
        .equals("stats.storageBytes", 1524);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn recent_activity_is_the_eight_newest_runs_with_ties_broken_by_id(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = account("anica", "ada", ConnectionStatus::Connected).await?;

    for minutes in 0..10 {
        run(
            &connection,
            MediaType::Anime,
            RunStatus::Completed,
            now().minus(minutes.minutes()),
        )
        .await?;
    }
    let tied = run(&connection, MediaType::Anime, RunStatus::Completed, now()).await?;

    let page = app.get("/dashboard").await;
    page.assert_inertia()
        .has_count("recentRuns", 8)
        .equals("recentRuns.0.id", tied.id)
        .equals("recentRuns.7.startedAt", "2026-12-02T09:54:00Z");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_run_row_names_its_list_only_when_the_account_has_several(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let single = account("anica", "single", ConnectionStatus::Connected).await?;
    let double = account("anilist", "double", ConnectionStatus::Connected).await?;
    create!(ConnectionList {
        connection: &double,
        media_type: MediaType::Manga
    })
    .await?;
    let mut done = run(
        &single,
        MediaType::Anime,
        RunStatus::Completed,
        now().minus(3.minutes()),
    )
    .await?;
    update!(done {
        added_count: 2,
        removed_count: 1,
        updated_count: 3
    })
    .await?;
    run(&double, MediaType::Manga, RunStatus::Running, now().minus(2.minutes())).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("recentRuns.0.media", "manga")
        .equals("recentRuns.0.status", "running")
        .equals("recentRuns.0.changes", json!(null))
        .equals("recentRuns.1.media", json!(null))
        .equals(
            "recentRuns.1.changes",
            json!({ "added": 2, "removed": 1, "updated": 3 }),
        );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn showing_the_dashboard_starts_the_watch_and_the_last_beat_is_reported(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("scheduler.status", "waiting");

    // Somebody keeps looking, so the watch runs unbroken and the missing beat is noticed.
    for _ in 0..2 {
        app.travel(2.minutes());
        app.get("/dashboard").await.assert_ok();
    }
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("scheduler.status", "unhealthy");

    app::console::scheduler_heartbeat().await?;
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("scheduler.status", "healthy")
        .equals("scheduler.lastReport", "2026-12-02T10:04:00Z");
    assert_eq!(SchedulerHeartbeat::last_report().await?, Some(now().plus(4.minutes())));

    Ok(())
}

// 11.2 Back up now

#[laravel::test(app = app::testing::create_without_accounts)]
async fn backing_up_now_queues_one_job_per_list_and_confirms_with_a_toast(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection = account("anica", "ada", ConnectionStatus::Connected).await?;

    app.post(format!("/connections/{}/backups", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            json!({ "kind": "success", "message": "Backup of Anica · ada queued." }),
        );

    jobs.assert_pushed_times::<RunBackup>(1);
    jobs.assert_pushed_where::<RunBackup>(|job| job.trigger == Trigger::Manual && job.limited);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_account_waiting_for_its_lists_is_flagged_and_cannot_be_backed_up(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection = create!(Connection::factory() {
        provider: "mal",
        username: "zed",
        lists_chosen_at: None::<Timestamp>
    })
    .await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .first("accounts", |card| card.equals("needsListChoice", true).etc());

    app.post(format!("/connections/{}/backups", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .component("Connections/Index")
        .flash(
            "toast",
            json!({ "kind": "warning", "message": "Choose which lists to back up for MyAnimeList · zed first." }),
        );

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn pressing_it_twice_within_a_day_queues_once(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection = account("anica", "ada", ConnectionStatus::Connected).await?;
    let uri = format!("/connections/{}/backups", connection.uuid);

    app.post(uri.as_str()).await;
    // The first backup finished: the list is now inside its 24-hour window.
    update!(ConnectionList::query().filter(ConnectionList::connection_id.eq(connection.id)) {
        last_synced_at: now()
    })
    .await?;

    app.post(uri.as_str())
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            json!({
                "kind": "warning",
                "message": "Backups of Anica · ada by hand are limited to one every 24 hours. The next one is available at Dec 3, 2026 10:00 UTC.",
            }),
        );

    jobs.assert_pushed_times::<RunBackup>(1);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_account_that_is_not_connected_cannot_be_backed_up(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let connection = account("anica", "ada", ConnectionStatus::ReauthorizationRequired).await?;

    app.post(format!("/connections/{}/backups", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            json!({ "kind": "warning", "message": "Anica · ada is not connected, so it cannot be backed up. Reconnect it first." }),
        );

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_connection_that_is_gone_is_reported_with_a_danger_toast(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();

    for uri in [
        "/connections/0197a2c4-0000-7000-8000-000000000000/backups",
        "/connections/not-a-uuid/backups",
    ] {
        app.post(uri).follow_redirects().await.assert_inertia().flash(
            "toast",
            json!({ "kind": "danger", "message": "That connection no longer exists." }),
        );
    }

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn backing_up_now_needs_a_signed_in_administrator(app: Application) {
    app.post("/connections/0197a2c4-0000-7000-8000-000000000000/backups")
        .await
        .assert_redirect_to("/login");
}
