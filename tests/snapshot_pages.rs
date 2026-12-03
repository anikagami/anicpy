mod support;

use std::io::Read;

use app::actions::backups::run_backup;
use app::models::{Connection, ConnectionList, Snapshot};
use app::support::{MediaType, RunStatus, Trigger};
use flate2::read::GzDecoder;
use laravel::cache;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::storage;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::json;
use support::{anica_connection, anica_item, anica_list};

fn day(day: u32) -> Timestamp {
    format!("2026-12-{day:02}T10:00:00Z").parse().unwrap()
}

fn toast(kind: &str, message: &str) -> serde_json::Value {
    json!({ "kind": kind, "message": message })
}

/// Real backups, one a day, each with the first show watched one episode further: snapshots v1..=count.
async fn backed_up(app: &Application, connection: &Connection, count: u32) -> laravel::Result<()> {
    for number in 1..=count {
        app.travel_to(day(number));
        let _http = client::fake().with(
            "api.anica.jp/v1/me/animelist*",
            anica_list(vec![anica_item(1, i64::from(number))]),
        );
        let run = run_backup(connection, Trigger::Manual, MediaType::Anime).await.unwrap();

        assert_eq!(run.status, RunStatus::Completed, "{:?}", run.error);
    }

    Ok(())
}

async fn snapshot(connection: &Connection, number: u32) -> laravel::Result<Snapshot> {
    Ok(Snapshot::query()
        .filter(Snapshot::connection_id.eq(connection.id))
        .filter(Snapshot::version_number.eq(number))
        .first()
        .await?
        .unwrap())
}

fn gunzip(bytes: &[u8]) -> String {
    let mut text = String::new();
    GzDecoder::new(bytes).read_to_string(&mut text).unwrap();

    text
}

// 14.1 Snapshots index

#[laravel::test(app = app::testing::create_without_accounts)]
async fn without_accounts_there_is_nothing_to_list(app: Application) {
    app.get("/snapshots")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Snapshots/Index")
        .has_count("candidates", 0)
        .equals("connection", json!(null))
        .equals("snapshots", json!(null));
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_table_lists_versions_newest_first_with_the_working_ones_marked(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;
    backed_up(&app, &connection, 3).await?;

    let page = app.get("/snapshots").await.assert_inertia();
    page.equals("media", "anime")
        .equals("total", 3)
        .equals("expiredCount", 0)
        .equals("hasPrevious", true)
        .equals("connection.retention", "Keeps the latest 3")
        .equals("lists", json!([{ "media": "anime", "enabled": true, "version": { "number": 3, "entries": 1 }, "changedAt": "2026-12-03T10:00:00Z" }]))
        .has_count("snapshots.data", 3)
        .equals("snapshots.data.0.version", 3)
        .equals("snapshots.data.0.current", true)
        .equals("snapshots.data.1.previous", true)
        .equals("snapshots.data.2.current", false)
        .equals("snapshots.data.2.previous", false)
        .equals("snapshots.data.2.version", 1)
        .equals("snapshots.data.0.changes", json!({ "added": 0, "removed": 0, "updated": 1 }))
        .equals("snapshots.data.2.changes", json!({ "added": 1, "removed": 0, "updated": 0 }))
        .equals("snapshots.data.0.entries", 1)
        .equals("snapshots.data.0.createdAt", "2026-12-03T10:00:00Z")
        .each("snapshots.data", |row| row.has("id").has("sizeBytes").equals("fileMissing", false).etc());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_snapshot_whose_file_is_gone_is_flagged_on_every_render(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 2).await?;
    let first = snapshot(&connection, 1).await?;
    disk.delete(&first.path).await?;

    app.get("/snapshots")
        .await
        .assert_inertia()
        .equals("snapshots.data.0.fileMissing", false)
        .equals("snapshots.data.1.fileMissing", true);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_prune_button_needs_something_retention_would_delete(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    backed_up(&app, &connection, 4).await?;

    // No limit: nothing to delete.
    app.get("/snapshots").await.assert_inertia().equals("expiredCount", 0);

    // Keep the latest 1: version 1 is outside it and no longer a working version; version 2 is outside it too.
    update!(connection {
        retention_keep_last: 1u32
    })
    .await?;
    app.get("/snapshots").await.assert_inertia().equals("expiredCount", 2);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn pruning_deletes_the_expired_snapshots_of_one_list_and_says_how_many(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    backed_up(&app, &connection, 4).await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;

    app.delete(format!("/snapshots/expired?connection={}&list=anime", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Deleted 1 snapshot."))
        .equals("total", 3)
        .equals("expiredCount", 0);
    assert_eq!(Snapshot::query().count().await?, 3);
    assert_eq!(disk.all_files("").try_collect::<Vec<String>>().await?.len(), 3);

    Ok(())
}

use laravel::stream::TryStreamExt;

#[laravel::test(app = app::testing::create_without_accounts)]
async fn pruning_while_a_backup_runs_deletes_nothing(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    backed_up(&app, &connection, 4).await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    app.delete(format!("/snapshots/expired?connection={}&list=anime", connection.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast(
                "warning",
                "A backup of this account is running. Try again when it has finished.",
            ),
        );
    assert_eq!(Snapshot::query().count().await?, 4);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_pointed_out_version_opens_its_page_and_is_reported(app: Application) -> laravel::Result<()> {
    let connection = anica_connection().await?;
    for number in 1..=30 {
        create!(Snapshot::factory() {
            connection: &connection,
            version_number: number,
            path: format!("anica/x/{number}.json.gz"),
        })
        .await?;
    }
    let list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .first()
        .await?;
    assert!(list.is_some());

    // 30 snapshots, 25 to a page: version 3 sits on the second page, version 28 on the first.
    app.get("/snapshots?version=3")
        .await
        .assert_inertia()
        .equals("highlight", 3)
        .equals("snapshots.current_page", 2)
        .has_count("snapshots.data", 5);
    app.get("/snapshots?version=28")
        .await
        .assert_inertia()
        .equals("snapshots.current_page", 1)
        .has_count("snapshots.data", 25);
    app.get("/snapshots?page=2")
        .await
        .assert_inertia()
        .has_count("snapshots.data", 5);
    app.get("/snapshots?version=3&page=1")
        .await
        .assert_inertia()
        .equals("snapshots.current_page", 1);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn every_account_is_selectable_and_lists_are_those_on_or_with_a_version(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let ada = anica_connection().await?;
    backed_up(&app, &ada, 1).await?;
    let zed = create!(Connection::factory() { provider: "mal", username: "zed", status: app::support::ConnectionStatus::Disconnected }).await?;
    create!(Snapshot::factory() { connection: &zed, media_type: MediaType::Manga, path: "mal/x/1.json.gz" }).await?;
    let mut manga = create!(ConnectionList {
        connection: &zed,
        media_type: MediaType::Manga
    })
    .await?;
    update!(manga { enabled: false }).await?;

    let page = app
        .get(format!("/snapshots?connection={}", zed.uuid))
        .await
        .assert_inertia();
    page.has_count("candidates", 2)
        .equals("connection.username", "zed")
        // Anime is on; manga is off with no version, so it is not offered.
        .satisfies("lists", |lists: Vec<serde_json::Value>| {
            lists.len() == 1 && lists[0]["media"] == "anime"
        })
        .equals("media", "anime")
        .equals("total", 0);

    // An unknown list falls back to the first.
    app.get(format!("/snapshots?connection={}&list=bogus", ada.uuid))
        .await
        .assert_inertia()
        .equals("media", "anime");

    Ok(())
}

// 14.2 Delete one snapshot

#[laravel::test(app = app::testing::create_without_accounts)]
async fn deleting_a_snapshot_removes_it_and_confirms(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 3).await?;
    let first = snapshot(&connection, 1).await?;

    app.delete(format!(
        "/snapshots/{}?connection={}&list=anime",
        first.uuid, connection.uuid
    ))
    .follow_redirects()
    .await
    .assert_inertia()
    .flash("toast", toast("success", "Deleted version 1."))
    .equals("total", 2);

    assert!(Snapshot::find(first.id).await?.is_none());
    assert!(!disk.exists(&first.path).await?);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn another_accounts_snapshot_is_never_deleted(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let ada = anica_connection().await?;
    backed_up(&app, &ada, 2).await?;
    let other = create!(Connection::factory() { provider: "anica", username: "other" }).await?;
    let theirs = create!(Snapshot::factory() { connection: &other, path: "anica/other/1.json.gz" }).await?;

    app.delete(format!("/snapshots/{}?connection={}&list=anime", theirs.uuid, ada.uuid))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("danger", "That snapshot no longer exists."));

    assert!(Snapshot::find(theirs.id).await?.is_some());
    assert_eq!(Snapshot::query().count().await?, 3);

    // Garbage and missing selections are the same answer.
    for uri in [
        format!("/snapshots/not-a-uuid?connection={}", ada.uuid),
        format!("/snapshots/{}", theirs.uuid),
        format!("/snapshots/{}?connection=nope", theirs.uuid),
    ] {
        app.delete(uri)
            .follow_redirects()
            .await
            .assert_inertia()
            .flash("toast", toast("danger", "That snapshot no longer exists."));
    }
    assert_eq!(Snapshot::query().count().await?, 3);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn deleting_while_a_backup_runs_is_refused(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 2).await?;
    let first = snapshot(&connection, 1).await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    app.delete(format!(
        "/snapshots/{}?connection={}&list=anime",
        first.uuid, connection.uuid
    ))
    .follow_redirects()
    .await
    .assert_inertia()
    .flash(
        "toast",
        toast(
            "warning",
            "A backup of this account is running. Try again when it has finished.",
        ),
    );
    assert!(Snapshot::find(first.id).await?.is_some());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn emptying_the_last_page_steps_back_one(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let mut last = None;
    for number in 1..=26 {
        last = Some(
            create!(Snapshot::factory() {
                connection: &connection,
                version_number: number,
                path: format!("anica/x/{number}.json.gz"),
            })
            .await?,
        );
    }
    let _ = last;
    let oldest = snapshot(&connection, 1).await?;

    // Page 2 holds only version 1; deleting it leaves one page.
    app.delete(format!(
        "/snapshots/{}?connection={}&list=anime&page=2",
        oldest.uuid, connection.uuid
    ))
    .follow_redirects()
    .await
    .assert_inertia()
    .equals("snapshots.current_page", 1)
    .has_count("snapshots.data", 25);

    Ok(())
}

// 14.3 Compare

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_compare_states_without_a_comparison(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    app.get("/snapshots/compare")
        .await
        .assert_inertia()
        .component("Snapshots/Compare")
        .equals("state", "none");

    let connection = anica_connection().await?;
    app.get("/snapshots/compare")
        .await
        .assert_inertia()
        .equals("state", "no_backup")
        .missing("comparison");

    backed_up(&app, &connection, 1).await?;
    app.get("/snapshots/compare")
        .await
        .assert_inertia()
        .equals("state", "single_version");

    backed_up(&app, &connection, 3).await?;
    app.get("/snapshots/compare?from=1")
        .await
        .assert_inertia()
        .equals("state", "incomplete");
    app.get("/snapshots/compare?to=2")
        .await
        .assert_inertia()
        .equals("state", "incomplete");
    app.get("/snapshots/compare?from=1&to=99")
        .await
        .assert_inertia()
        .equals("state", "unknown");
    app.get("/snapshots/compare?from=x&to=2")
        .await
        .assert_inertia()
        .equals("state", "unknown");
    app.get("/snapshots/compare?from=2&to=2")
        .await
        .assert_inertia()
        .equals("state", "same");
    app.get("/snapshots/compare?from=5&to=5")
        .await
        .assert_inertia()
        .equals("state", "same");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_latest_two_versions_come_from_the_database_as_a_deferred_prop(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 3).await?;

    let page = app.get("/snapshots/compare").await.assert_inertia();
    page.equals("state", "ready")
        .missing("comparison")
        .deferred("default", &["comparison"])
        .equals("header.from.number", 2)
        .equals("header.to.number", 3)
        .equals("header.fromFiles", false)
        .equals("header.backwards", false)
        .has_count("snapshots", 3)
        .equals("snapshots.0.number", 3)
        .equals("from", json!(null));

    page.load_deferred_props().await.scope("comparison", |comparison| {
        comparison
            .equals("error", json!(null))
            .equals("summary", json!({ "added": 0, "removed": 0, "updated": 1 }))
            .equals("identical", false)
            .equals("added.total", 0)
            .equals("removed.total", 0)
            .has_count("updated", 1)
            .equals("updated.0.title", "Anime 1")
            .satisfies("updated.0.fields", |fields: Vec<serde_json::Value>| {
                fields.iter().any(|field| {
                    field["field"] == "Episodes watched" && field["before"] == "2" && field["after"] == "3"
                })
            })
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn two_chosen_snapshots_are_read_from_their_files_and_compared_fresh(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 3).await?;

    let page = app.get("/snapshots/compare?from=1&to=3").await.assert_inertia();
    page.equals("state", "ready")
        .equals("header.fromFiles", true)
        .equals("header.from.number", 1)
        .equals("header.to.number", 3)
        .equals("from", "1")
        .equals("to", "3");

    // Two steps of change are one comparison of the files, not two summed.
    page.load_deferred_props().await.scope("comparison", |comparison| {
        comparison
            .equals("summary", json!({ "added": 0, "removed": 0, "updated": 1 }))
            .satisfies("updated.0.fields", |fields: Vec<serde_json::Value>| {
                fields.iter().any(|field| {
                    field["field"] == "Episodes watched" && field["before"] == "1" && field["after"] == "3"
                })
            })
            .etc()
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn watched_episodes_are_shown_as_ranges_with_what_changed(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;

    let first: Vec<i64> = (1..=1020).collect();
    let second: Vec<i64> = (1..=1019).chain(1021..=1023).collect();

    for (number, watched) in [(1, first), (2, second)] {
        app.travel_to(day(number));
        let mut item = anica_item(1, i64::from(number));
        item["watched_episode_numbers"] = json!(watched);
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", anica_list(vec![item]));
        let run = run_backup(&connection, Trigger::Manual, MediaType::Anime)
            .await
            .unwrap();

        assert_eq!(run.status, RunStatus::Completed, "{:?}", run.error);
    }

    let page = app.get("/snapshots/compare").await.assert_inertia();

    page.load_deferred_props().await.scope("comparison", |comparison| {
        comparison
            .satisfies("updated.0.fields", |fields: Vec<serde_json::Value>| {
                fields.iter().any(|field| {
                    field["field"] == "Watched episode numbers"
                        && field["before"] == "1–1020 (1020 of 24 watched)"
                        && field["after"] == "1–1019, 1021–1023 (1022 of 24 watched)"
                        && field["delta"] == "+1021–1023, −1020"
                })
            })
            .etc()
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn choosing_the_newer_snapshot_first_is_flagged_as_backwards(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 3).await?;

    let page = app.get("/snapshots/compare?from=3&to=1").await.assert_inertia();
    page.equals("header.backwards", true);
    page.load_deferred_props().await.equals("comparison.summary.updated", 1);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_snapshot_file_that_cannot_be_read_says_why(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 3).await?;
    disk.delete(&snapshot(&connection, 1).await?.path).await?;

    let page = app.get("/snapshots/compare?from=1&to=3").await.assert_inertia();
    page.equals("state", "ready");
    page.load_deferred_props().await.equals(
        "comparison.error",
        "These snapshots could not be compared. The snapshot file is missing from the archive.",
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn long_lists_of_added_entries_are_capped_but_counted(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    app.travel_to(day(1));
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", anica_list(vec![anica_item(1, 1)]));
    run_backup(&connection, Trigger::Manual, MediaType::Anime)
        .await
        .unwrap();
    app.travel_to(day(2));
    let items = (1..=250).map(|id| anica_item(id, 1)).collect();
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", anica_list(items));
    run_backup(&connection, Trigger::Manual, MediaType::Anime)
        .await
        .unwrap();

    app.get("/snapshots/compare")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("comparison", |comparison| {
            comparison
                .equals("added.total", 249)
                .has_count("added.shown", 200)
                .equals("summary.added", 249)
                .etc()
        });

    Ok(())
}

// 14.4 Downloads

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_gzip_download_is_the_stored_file(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 1).await?;
    let snapshot = snapshot(&connection, 1).await?;
    let stored = disk.get(&snapshot.path).await?;

    let response = app.get(format!("/snapshots/{}/download", snapshot.uuid)).await;

    response
        .assert_ok()
        .assert_header("content-type", "application/gzip")
        .assert_header("x-content-type-options", "nosniff")
        .assert_header("content-length", &stored.len().to_string())
        .assert_header_contains("content-disposition", "attachment")
        .assert_header_contains("content-disposition", "anica-ada-20261201T100000Z-v0001.json.gz");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_json_download_is_the_decompressed_document(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 1).await?;
    let snapshot = snapshot(&connection, 1).await?;
    let expected = gunzip(&disk.get(&snapshot.path).await?);

    let response = app.get(format!("/snapshots/{}/download.json", snapshot.uuid)).await;

    response
        .assert_ok()
        .assert_header("content-type", "application/json")
        .assert_header_contains("content-disposition", "anica-ada-20261201T100000Z-v0001.json")
        .assert_header("x-content-type-options", "nosniff");
    assert_eq!(response.text(), expected);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_missing_file_is_a_404_and_a_damaged_one_a_500(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    backed_up(&app, &connection, 2).await?;
    let (gone, damaged) = (snapshot(&connection, 1).await?, snapshot(&connection, 2).await?);

    disk.delete(&gone.path).await?;
    for suffix in ["download", "download.json"] {
        app.get(format!("/snapshots/{}/{suffix}", gone.uuid))
            .await
            .assert_not_found();
    }

    let mut bytes = disk.get(&damaged.path).await?.to_vec();
    bytes.push(0);
    disk.put(&damaged.path, bytes).await?;
    for suffix in ["download", "download.json"] {
        let response = app.get(format!("/snapshots/{}/{suffix}", damaged.uuid)).await;

        response.assert_internal_server_error();
    }

    app.get("/snapshots/0197a2c4-0000-7000-8000-000000000000/download")
        .await
        .assert_not_found();

    Ok(())
}

#[laravel::test]
async fn the_pages_and_downloads_need_a_signed_in_administrator(app: Application) {
    for uri in [
        "/snapshots",
        "/snapshots/compare",
        "/snapshots/0197a2c4-0000-7000-8000-000000000000/download",
    ] {
        app.get(uri).await.assert_redirect_to("/login");
    }
}
