mod support;

use app::jobs::RunBackup;
use app::models::{BackupRun, Connection, ConnectionList, Credential, Setting, Snapshot};
use app::support::{BackupSchedule, ConnectionStatus, MediaType, RunStatus, Trigger};
use laravel::cache;
use laravel::model::{create, update};
use laravel::queue;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::json;

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
}

async fn account(provider: &str, username: &str) -> laravel::Result<Connection> {
    create!(Connection::factory() { provider: provider, username: username, schedule_time: "03:00" }).await
}

fn toast(kind: &str, message: &str) -> serde_json::Value {
    json!({ "kind": kind, "message": message })
}

// 12.1 Connections index

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_empty_installation_lists_nothing(app: Application) {
    app.get("/connections")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Connections/Index")
        .has_count("accounts", 0)
        .has_count("notes", 0)
        .equals("setAndForget", false)
        .equals("addOpen", false)
        .equals("awaiting", json!(null))
        .equals("pairing", json!(null));
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn rows_carry_everything_the_table_and_the_dialogs_need(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let mut connection = account("anica", "ada").await?;
    update!(connection {
        display_name: "Ada (main)",
        schedule_timezone: "Europe/Berlin",
        retention_keep_last: 3u32,
        retention_max_age_days: 30u32,
        next_backup_at: now().plus(3.days()),
    })
    .await?;
    create!(Snapshot::factory() { connection: &connection, size_bytes: 2000 }).await?;

    app.get("/connections").await.assert_inertia().first("accounts", |row| {
        row.equals("id", connection.uuid.to_string())
            .equals("provider", "anica")
            .equals("providerName", "Anica")
            .equals("username", "ada")
            .equals("displayName", "Ada (main)")
            .equals("status", "connected")
            .equals("health", "waiting_for_first_backup")
            .equals("needsAttention", false)
            .equals("lists", json!(["anime"]))
            .equals("availableLists", json!(["anime"]))
            .equals("schedule", "weekly")
            .equals("scheduleLabel", "Weekly")
            .equals("scheduleTime", "03:00")
            .equals("scheduleTimezone", "Europe/Berlin")
            .equals("timezone", "Europe/Berlin")
            .equals("keepLast", 3)
            .equals("maxAgeDays", 30)
            .equals("retention", "Keeps the latest 3 · Deletes after 30 days")
            .equals("nextBackup", "2026-12-05T10:00:00Z")
            .equals("snapshots", 1)
            .equals("snapshotBytes", 2000)
            .etc()
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn disconnected_accounts_are_listed_too_ordered_by_provider_then_username(
    app: Application,
) -> laravel::Result<()> {
    account("mal", "zed").await?;
    let mut gone = account("anica", "beta").await?;
    update!(gone {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    account("anica", "alpha").await?;

    app.get("/connections")
        .await
        .assert_inertia()
        .has_count("accounts", 3)
        .equals("accounts.0.username", "alpha")
        .equals("accounts.1.username", "beta")
        .equals("accounts.1.status", "disconnected")
        .equals("accounts.2.provider", "myanimelist")
        .equals("accounts.2.availableLists", json!(["anime", "manga"]));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_anica_note_shows_only_while_an_anica_account_exists(app: Application) -> laravel::Result<()> {
    account("mal", "zed").await?;
    app.get("/connections").await.assert_inertia().has_count("notes", 0);

    account("anica", "ada").await?;
    app.get("/connections")
        .await
        .assert_inertia()
        .has_count("notes", 1)
        .equals("notes.0.provider", "anica")
        .equals("notes.0.name", "Anica")
        .has("notes.0.note");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn set_and_forget_is_offered_while_reporting_is_off_and_an_anica_account_is_connected(
    app: Application,
) -> laravel::Result<()> {
    let mut anica = account("anica", "ada").await?;
    app.get("/connections")
        .await
        .assert_inertia()
        .equals("setAndForget", true);

    Setting::put("report_status_to_anica", Some(json!(true))).await?;
    app.get("/connections")
        .await
        .assert_inertia()
        .equals("setAndForget", false);

    Setting::put("report_status_to_anica", Some(json!(false))).await?;
    update!(anica {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    app.get("/connections")
        .await
        .assert_inertia()
        .equals("setAndForget", false);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_add_query_opens_the_add_dialog(app: Application) {
    app.get("/connections?add=1")
        .await
        .assert_inertia()
        .equals("addOpen", true);
}

#[laravel::test]
async fn the_page_needs_a_signed_in_administrator(app: Application) {
    app.get("/connections").await.assert_redirect_to("/login");
}

// 12.3 Options

async fn patch(app: &Application, connection: &Connection, body: serde_json::Value) -> TestResponse {
    app.patch(format!("/connections/{}", connection.uuid))
        .json(body)
        .follow_redirects()
        .await
}

fn settings(schedule: &str, time: &str) -> serde_json::Value {
    json!({ "schedule": schedule, "schedule_time": time, "schedule_timezone": null })
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn renaming_alone_never_moves_the_next_backup(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let mut connection = account("anica", "ada").await?;
    let due = now().plus(4.days());
    update!(connection { next_backup_at: due }).await?;

    let mut body = settings("weekly", "03:00");
    body["display_name"] = json!("Ada (main)");
    patch(&app, &connection, body)
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Saved the settings of ada."));

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.display_name.as_deref(), Some("Ada (main)"));
    assert_eq!(connection.next_backup_at, Some(due));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn changing_the_time_reschedules_from_the_last_sync(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let mut connection = account("anica", "ada").await?;
    update!(connection {
        last_synced_at: now().minus(2.days()),
        next_backup_at: now().plus(5.days())
    })
    .await?;

    patch(&app, &connection, settings("weekly", "05:00")).await.assert_ok();

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.schedule_time, "05:00");
    // 2 days ago + 7 days, at 05:00 UTC: five days ahead, not seven.
    assert_eq!(connection.next_backup_at, Some("2026-12-07T05:00:00Z".parse().unwrap()));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_manual_schedule_clears_the_due_time_and_keeps_the_time_of_day(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let mut connection = account("anica", "ada").await?;
    update!(connection {
        next_backup_at: now().plus(5.days())
    })
    .await?;

    patch(&app, &connection, settings("manual", "")).await.assert_ok();

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.schedule, BackupSchedule::Manual);
    assert_eq!(connection.schedule_time, "03:00");
    assert_eq!(connection.next_backup_at, None);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_time_too_close_to_another_account_of_the_provider_is_refused(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = account("anica", "ada").await?;
    create!(Connection::factory() { provider: "anica", username: "grace", schedule_time: "10:05" }).await?;
    // Another provider at the same time is no conflict.
    create!(Connection::factory() { provider: "mal", username: "other", schedule_time: "10:00" }).await?;

    patch(&app, &connection, settings("weekly", "10:00"))
        .await
        .assert_invalid_messages(&[(
            "schedule_time",
            "Another Anica account, grace, is backed up at 10:05 UTC. Choose a time at least 10 minutes away from it.",
        )]);
    assert_eq!(Connection::find_or_fail(connection.id).await?.schedule_time, "03:00");

    patch(&app, &connection, settings("weekly", "10:15")).await.assert_ok();
    assert_eq!(Connection::find_or_fail(connection.id).await?.schedule_time, "10:15");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_form_is_validated(app: Application) -> laravel::Result<()> {
    let connection = account("anica", "ada").await?;

    for (field, value) in [
        ("display_name", json!("x".repeat(101))),
        ("schedule_time", json!("25:00")),
        ("schedule_timezone", json!("Mars/Olympus")),
        ("retention_keep_last", json!(0)),
        ("retention_keep_last", json!(100001)),
        ("retention_max_age_days", json!(36501)),
        ("schedule", json!("daily")),
    ] {
        let mut body = settings("weekly", "03:00");
        body[field] = value;

        patch(&app, &connection, body).await.assert_invalid(&[field]);
    }

    let unchanged = Connection::find_or_fail(connection.id).await?;
    assert_eq!(
        (unchanged.schedule_time.as_str(), unchanged.retention_keep_last),
        ("03:00", None)
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_blank_name_and_blank_limits_are_stored_as_null(app: Application) -> laravel::Result<()> {
    let mut connection = account("anica", "ada").await?;
    update!(connection {
        display_name: "Old",
        retention_keep_last: 3u32
    })
    .await?;

    let mut body = settings("weekly", "03:00");
    body["display_name"] = json!("");
    body["retention_keep_last"] = json!("");
    body["retention_max_age_days"] = json!(60);
    patch(&app, &connection, body).await.assert_ok();

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.display_name, None);
    assert_eq!(
        (connection.retention_keep_last, connection.retention_max_age_days),
        (None, Some(60))
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn switching_a_list_on_queues_a_limited_backup_for_it_and_one_list_must_stay(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection = account("mal", "zed").await?;

    let mut body = settings("weekly", "03:00");
    body["lists"] = json!(["anime", "manga"]);
    patch(&app, &connection, body.clone()).await.assert_ok();

    let lists = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .order_by(ConnectionList::id)
        .get()
        .await?;
    assert_eq!(
        lists
            .iter()
            .map(|list| (list.media_type, list.enabled))
            .collect::<Vec<_>>(),
        [(MediaType::Anime, true), (MediaType::Manga, true)]
    );
    jobs.assert_pushed_times::<RunBackup>(1);
    jobs.assert_pushed_where::<RunBackup>(|job| {
        job.media_type == MediaType::Manga && job.limited && job.trigger == Trigger::Manual
    });

    // Saving the same lists again queues nothing; switching one off disables it.
    patch(&app, &connection, body).await.assert_ok();
    jobs.assert_pushed_times::<RunBackup>(1);

    let mut body = settings("weekly", "03:00");
    body["lists"] = json!(["manga"]);
    patch(&app, &connection, body).await.assert_ok();
    let anime = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(MediaType::Anime))
        .first()
        .await?
        .unwrap();
    assert!(!anime.enabled);

    let mut body = settings("weekly", "03:00");
    body["lists"] = json!([]);
    patch(&app, &connection, body)
        .await
        .assert_invalid_messages(&[("lists", "Choose at least one list to back up.")]);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_provider_with_one_list_ignores_submitted_lists(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let connection = account("anica", "ada").await?;

    let mut body = settings("weekly", "03:00");
    body["lists"] = json!(["manga"]);
    patch(&app, &connection, body).await.assert_ok();

    assert_eq!(
        ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(connection.id))
            .count()
            .await?,
        1
    );
    jobs.assert_nothing_pushed();

    Ok(())
}

async fn choose(app: &Application, connection: &Connection, lists: serde_json::Value) -> TestResponse {
    app.put(format!("/connections/{}/lists", connection.uuid))
        .json(json!({ "lists": lists }))
        .follow_redirects()
        .await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn choosing_the_lists_of_a_new_account_queues_their_first_backup(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let jobs = queue::fake();
    let connection =
        create!(Connection::factory() { provider: "mal", username: "zed", lists_chosen_at: None::<Timestamp> }).await?;

    app.get("/connections")
        .await
        .assert_inertia()
        .first("accounts", |row| row.equals("needsListChoice", true).etc());

    choose(&app, &connection, json!(["manga"]))
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast("success", "Backing up zed. The first backup is on its way."),
        );

    let lists = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .order_by(ConnectionList::id)
        .get()
        .await?;
    assert_eq!(
        lists
            .iter()
            .map(|list| (list.media_type, list.enabled))
            .collect::<Vec<_>>(),
        [(MediaType::Anime, false), (MediaType::Manga, true)]
    );
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.lists_chosen_at,
        Some(now())
    );
    jobs.assert_pushed_times::<RunBackup>(1);
    jobs.assert_pushed_where::<RunBackup>(|job| {
        job.media_type == MediaType::Manga && !job.limited && job.trigger == Trigger::Manual
    });

    app.get("/connections")
        .await
        .assert_inertia()
        .first("accounts", |row| row.equals("needsListChoice", false).etc());

    // A second submit queues nothing.
    choose(&app, &connection, json!(["anime", "manga"])).await.assert_ok();
    jobs.assert_pushed_times::<RunBackup>(1);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn both_lists_can_be_chosen_and_one_is_required(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let connection =
        create!(Connection::factory() { provider: "anilist", username: "mika", lists_chosen_at: None::<Timestamp> })
            .await?;

    choose(&app, &connection, json!([]))
        .await
        .assert_invalid_messages(&[("lists", "Choose at least one list to back up.")]);
    jobs.assert_nothing_pushed();
    assert_eq!(Connection::find_or_fail(connection.id).await?.lists_chosen_at, None);

    choose(&app, &connection, json!(["anime", "manga"])).await.assert_ok();
    jobs.assert_pushed_times::<RunBackup>(2);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn settings_of_a_vanished_connection_report_it(app: Application) {
    app.patch("/connections/0197a2c4-0000-7000-8000-000000000000")
        .json(settings("weekly", "03:00"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("danger", "That connection no longer exists."));
}

// 12.4 Disconnect and remove

#[laravel::test(app = app::testing::create_without_accounts)]
async fn disconnecting_keeps_the_backups_and_says_so(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = support::anica_connection().await?;
    create!(Snapshot::factory() { connection: &connection }).await?;

    app.post(format!("/connections/{}/disconnection", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "pairingNotice",
            "Disconnected the Anica account ada. Its backups were kept.",
        )
        .has_count("accounts", 1)
        .equals("accounts.0.status", "disconnected")
        .equals("accounts.0.snapshots", 1);

    assert!(
        Credential::query()
            .filter(Credential::connection_id.eq(connection.id))
            .first()
            .await?
            .is_none()
    );
    assert_eq!(Connection::find_or_fail(connection.id).await?.next_backup_at, None);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn removing_deletes_everything_stored_for_the_account(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = support::anica_connection().await?;
    let other = account("anica", "other").await?;
    let path = format!("anica/{}/2026/12/20261202T000000Z-v0001.json.gz", connection.uuid);
    disk.put(&path, b"archive".as_slice()).await?;
    disk.put(&format!("anica/{}/tmp/left.part", connection.uuid), b"x".as_slice())
        .await?;
    disk.put(&format!("anica/{}/2026/12/kept.json.gz", other.uuid), b"y".as_slice())
        .await?;
    let snapshot = create!(Snapshot::factory() { connection: &connection, path: path.as_str() }).await?;
    create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        started_at: now(),
        status: RunStatus::Completed,
        snapshot_id: snapshot.id
    })
    .await?;

    app.delete(format!("/connections/{}", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "pairingNotice",
            "Removed the Anica account ada and everything stored for it.",
        )
        .has_count("accounts", 1);

    assert!(Connection::find(connection.id).await?.is_none());
    assert_eq!(BackupRun::query().count().await?, 0);
    assert_eq!(Snapshot::query().count().await?, 0);
    let left: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(left, [format!("anica/{}/2026/12/kept.json.gz", other.uuid)]);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn removing_a_connection_whose_backup_is_running_deletes_nothing(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = account("anica", "ada").await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    let held = lock.acquire().await?;
    assert!(held);

    app.delete(format!("/connections/{}", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "pairingError",
            "A backup of this account is running. Try again when it has finished.",
        );

    assert!(Connection::find(connection.id).await?.is_some());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn removing_or_disconnecting_a_vanished_connection_reports_it(app: Application) {
    let missing = "0197a2c4-0000-7000-8000-000000000000";

    app.delete(format!("/connections/{missing}"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("danger", "That connection no longer exists."));
    app.post(format!("/connections/{missing}/disconnection"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("danger", "That connection no longer exists."));
}
