mod support;

use app::actions::sync_history::prune_history;
use app::models::{BackupRun, BackupSettings, Connection, ConnectionList, Snapshot};
use app::support::{MediaType, RunStatus, Trigger};
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::json;

fn at(text: &str) -> Timestamp {
    text.parse().unwrap()
}

async fn account(username: &str) -> laravel::Result<Connection> {
    create!(Connection::factory() { provider: "anica", provider_user_id: username, username: username }).await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn with_no_runs_at_all_the_page_says_so(app: Application) {
    app.get("/sync-history")
        .await
        .assert_ok()
        .assert_inertia()
        .component("SyncHistory/Index")
        .equals("any", false)
        .equals("runs.total", 0)
        .equals("filters", json!({ "connection": "", "status": "" }));
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn every_attempt_is_listed_newest_first_with_its_outcome(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    let snapshot =
        create!(Snapshot::factory() { connection: &ada, version_number: 4, path: "anica/ada/4.json.gz" }).await?;

    // A scheduled run that found nothing: completed, no snapshot.
    create!(BackupRun::factory() {
        connection: &ada,
        trigger: Trigger::Scheduled,
        status: RunStatus::Completed,
        started_at: at("2026-12-01T10:00:00Z"),
        finished_at: at("2026-12-01T10:00:03Z"),
    })
    .await?;
    create!(BackupRun::factory() {
        connection: &ada,
        status: RunStatus::Completed,
        snapshot: &snapshot,
        added_count: 2u32,
        updated_count: 5u32,
        started_at: at("2026-12-02T10:00:00Z"),
        finished_at: at("2026-12-02T10:01:12Z"),
    })
    .await?;
    create!(BackupRun::factory() {
        connection: &ada,
        status: RunStatus::Failed,
        error: "Anica could not be reached.",
        added_count: 9u32,
        started_at: at("2026-12-03T10:00:00Z"),
        finished_at: at("2026-12-03T10:00:01Z"),
    })
    .await?;
    create!(BackupRun::factory() { connection: &ada, status: RunStatus::Running, started_at: at("2026-12-04T10:00:00Z") })
        .await?;

    let page = app.get("/sync-history").await.assert_inertia();
    page.equals("any", true)
        .equals("runs.total", 4)
        .has_count("candidates", 1)
        .equals("runs.data.0.status", "running")
        .equals("runs.data.0.finishedAt", json!(null))
        .equals("runs.data.0.changes", json!(null))
        .equals("runs.data.1.status", "failed")
        .equals("runs.data.1.error", "Anica could not be reached.")
        // A failed run shows no changes, whatever its counters hold.
        .equals("runs.data.1.changes", json!(null))
        .equals("runs.data.2.changes", json!({ "added": 2, "removed": 0, "updated": 5 }))
        .equals("runs.data.2.finishedAt", "2026-12-02T10:01:12Z")
        .equals(
            "runs.data.2.snapshot",
            json!({ "connection": ada.uuid.to_string(), "media": "anime", "version": 4 }),
        )
        .equals("runs.data.3.trigger", "scheduled")
        .equals("runs.data.3.changes", json!({ "added": 0, "removed": 0, "updated": 0 }))
        .equals("runs.data.3.snapshot", json!(null))
        .equals("runs.data.3.account.username", "ada")
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn runs_started_together_are_ordered_by_id_descending(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    let first = create!(BackupRun::factory() { connection: &ada, started_at: at("2026-12-01T10:00:00Z") }).await?;
    let second = create!(BackupRun::factory() { connection: &ada, started_at: at("2026-12-01T10:00:00Z") }).await?;

    app.get("/sync-history")
        .await
        .assert_inertia()
        .equals("runs.data.0.id", second.id)
        .equals("runs.data.1.id", first.id)
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_status_narrows_the_list_and_an_unknown_one_narrows_nothing(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    create!(BackupRun::factory() { connection: &ada, status: RunStatus::Completed }).await?;
    create!(BackupRun::factory() { connection: &ada, status: RunStatus::Failed, error: "No." }).await?;

    app.get("/sync-history?status=failed")
        .await
        .assert_inertia()
        .equals("runs.total", 1)
        .equals("runs.data.0.status", "failed")
        .equals("filters.status", "failed")
        .etc();
    app.get("/sync-history?status=bogus")
        .await
        .assert_inertia()
        .equals("runs.total", 2)
        .equals("filters.status", "")
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_connection_narrows_the_list_and_an_unknown_one_narrows_nothing(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    let mut grace = account("grace").await?;
    create!(BackupRun::factory() { connection: &ada }).await?;
    create!(BackupRun::factory() { connection: &grace }).await?;
    create!(BackupRun::factory() { connection: &grace }).await?;
    update!(grace {
        status: app::support::ConnectionStatus::Disconnected
    })
    .await?;

    app.get(format!("/sync-history?connection={}", ada.uuid))
        .await
        .assert_inertia()
        .equals("runs.total", 1)
        .equals("runs.data.0.account.username", "ada")
        .equals("filters.connection", ada.uuid.to_string())
        .has_count("candidates", 2)
        .etc();
    // A disconnected account still has its history.
    app.get(format!("/sync-history?connection={}", grace.uuid))
        .await
        .assert_inertia()
        .equals("runs.total", 2)
        .etc();
    app.get("/sync-history?connection=0197a2c4-0000-7000-8000-000000000000")
        .await
        .assert_inertia()
        .equals("runs.total", 3)
        .equals("filters.connection", "")
        .etc();
    app.get("/sync-history?connection=nonsense")
        .await
        .assert_inertia()
        .equals("runs.total", 3)
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn filters_that_match_nothing_are_told_apart_from_no_history(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    create!(BackupRun::factory() { connection: &ada, status: RunStatus::Completed }).await?;

    app.get("/sync-history?status=running")
        .await
        .assert_inertia()
        .equals("runs.total", 0)
        .equals("any", true)
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_deleted_snapshot_leaves_the_run_without_a_link(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    let snapshot = create!(Snapshot::factory() { connection: &ada, path: "anica/ada/1.json.gz" }).await?;
    create!(BackupRun::factory() { connection: &ada, status: RunStatus::Completed, snapshot: &snapshot }).await?;

    app.get("/sync-history")
        .await
        .assert_inertia()
        .equals("runs.data.0.snapshot.version", 1)
        .etc();

    snapshot.delete().await?;

    app.get("/sync-history")
        .await
        .assert_inertia()
        .equals("runs.data.0.snapshot", json!(null))
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_list_is_named_only_for_an_account_that_backs_up_more_than_one(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    let grace = account("grace").await?;
    for connection in [&ada, &grace] {
        create!(BackupRun::factory() { connection: connection, media_type: MediaType::Anime }).await?;
    }
    create!(ConnectionList {
        connection: &ada,
        media_type: MediaType::Manga
    })
    .await?;

    let page = app.get("/sync-history").await.assert_inertia();
    page.satisfies("runs.data", |rows: Vec<serde_json::Value>| {
        rows.iter().all(|row| {
            let named = row["media"] == "anime";

            named == (row["account"]["username"] == "ada")
        })
    })
    .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn runs_come_twenty_five_to_a_page(app: Application) -> laravel::Result<()> {
    let ada = account("ada").await?;
    for _ in 0..30 {
        create!(BackupRun::factory() { connection: &ada, status: RunStatus::Completed }).await?;
    }

    app.get("/sync-history")
        .await
        .assert_inertia()
        .equals("runs.total", 30)
        .has_count("runs.data", 25)
        .etc();
    app.get("/sync-history?page=2")
        .await
        .assert_inertia()
        .has_count("runs.data", 5)
        .etc();
    // The filters ride along in the page links.
    app.get("/sync-history?status=completed")
        .await
        .assert_inertia()
        .equals("runs.total", 30)
        .satisfies("runs.links", |links: Vec<serde_json::Value>| {
            links
                .iter()
                .filter_map(|link| link["url"].as_str())
                .all(|url| url.contains("status=completed"))
        })
        .etc();

    Ok(())
}

#[laravel::test]
async fn the_page_needs_a_signed_in_administrator(app: Application) {
    app.get("/sync-history").await.assert_redirect_to("/login");
}

async fn run(connection: &Connection, status: RunStatus, started: &str) -> laravel::Result<BackupRun> {
    create!(BackupRun::factory() { connection: connection, status: status, started_at: at(started) }).await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn pruning_drops_runs_past_the_kept_months_but_never_a_lists_latest_or_a_running_one(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(at("2026-12-03T10:00:00Z"));
    let ada = account("ada").await?;
    let zed = account("zed").await?;

    // Ada's history is all old: the latest of it stays, so her health still has something to read.
    let ada_old = run(&ada, RunStatus::Completed, "2025-06-01T10:00:00Z").await?;
    let ada_latest = run(&ada, RunStatus::Failed, "2025-07-01T10:00:00Z").await?;

    // Zed has an old run, one still going, a recent one and a run in the window of 3 but not 12 months.
    let zed_old = run(&zed, RunStatus::Completed, "2025-08-01T10:00:00Z").await?;
    let zed_running = run(&zed, RunStatus::Running, "2025-08-02T10:00:00Z").await?;
    let zed_spring = run(&zed, RunStatus::Completed, "2026-06-01T10:00:00Z").await?;
    let zed_latest = run(&zed, RunStatus::Completed, "2026-12-01T10:00:00Z").await?;

    let remaining = || async {
        BackupRun::query()
            .order_by(BackupRun::id)
            .get()
            .await
            .map(|runs| runs.into_iter().map(|run| run.id).collect::<Vec<_>>())
    };

    assert_eq!(BackupSettings::load().await?.history_months, 12);
    assert_eq!(prune_history().await?, 2);
    assert_eq!(
        remaining().await?,
        [ada_latest.id, zed_running.id, zed_spring.id, zed_latest.id]
    );
    assert!(BackupRun::find(ada_old.id).await?.is_none() && BackupRun::find(zed_old.id).await?.is_none());

    let mut settings = BackupSettings::load().await?;
    settings.history_months = 3;
    settings.store().await?;

    assert_eq!(prune_history().await?, 1);
    assert_eq!(remaining().await?, [ada_latest.id, zed_running.id, zed_latest.id]);
    assert_eq!(prune_history().await?, 0);

    Ok(())
}
