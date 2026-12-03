//! One walk through the whole product per provider, over HTTP with the providers faked: pair, back up, change,
//! back up again, compare, prune by retention, delete, remove.

mod support;

use app::models::{
    BackupRun, Connection, Credential, DeviceAuthorization, ListVersion, ProviderConfiguration, Snapshot,
};
use app::support::RunStatus;
use laravel::db;
use laravel::http::client::{self, HttpFake};
use laravel::model::create;
use laravel::storage::{self, FakeDisk};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};
use support::{anica_item, anica_list};

fn day(day: u32) -> Timestamp {
    format!("2026-12-{day:02}T10:00:00Z").parse().unwrap()
}

/// The list as the provider returns it on the numbered visit: two shows, then a third added, then the first
/// watched further. Every visit after the second is a change, and the visit repeated is not.
fn shows(visit: u32) -> (Vec<u64>, i64) {
    match visit {
        1 => (vec![1, 2], 1),
        2 => (vec![1, 2, 3], 2),
        _ => (vec![1, 2, 3], 3),
    }
}

fn lasting_tokens() -> Value {
    json!({ "token_type": "Bearer", "access_token": "access", "refresh_token": "refresh", "expires_in": 31_536_000 })
}

fn state_of(location: &str) -> String {
    location
        .split("state=")
        .nth(1)
        .and_then(|rest| rest.split('&').next())
        .unwrap()
        .to_owned()
}

async fn files(disk: &FakeDisk) -> Vec<String> {
    let mut files: Vec<String> = disk.all_files("").try_collect().await.unwrap();
    files.sort();
    files
}

async fn the_connection() -> laravel::Result<Connection> {
    Ok(Connection::query().first().await?.expect("the account was paired"))
}

async fn save_app(provider: &str, secret: &str) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: provider,
        client_id: "client-123",
        client_secret: secret,
        callback_url: "http://localhost:8000/oauth/callback",
    })
    .await?;

    Ok(())
}

async fn authorize(app: &Application, slug: &str, identifier: &str) -> laravel::Result<()> {
    let start = app
        .post("/connections/pairings")
        .json(json!({ "provider": slug }))
        .await;
    let location = start
        .header("x-inertia-location")
        .or_else(|| start.header("location"))
        .unwrap()
        .to_owned();

    let back = app
        .get(format!(
            "/oauth/{identifier}/callback?code=the-code&state={}",
            state_of(&location)
        ))
        .with_cookies_from(&start)
        .await;
    back.assert_redirect();

    Ok(())
}

// --- Anica ---------------------------------------------------------------------------------------------

fn anica_visit(visit: u32) -> HttpFake {
    let (ids, watched) = shows(visit);
    let items = ids
        .iter()
        .map(|id| anica_item(*id, if *id == 1 { watched } else { 1 }))
        .collect();

    client::fake()
        .with(
            "anica.jp/oauth2/device/code",
            json!({
                "device_code": "device-secret", "user_code": "ABCD1234", "verification_uri": "https://anica.jp/oauth2/device",
                "expires_in": 600, "interval": 5,
            }),
        )
        .with("anica.jp/oauth2/token", lasting_tokens())
        .with("api.anica.jp/v1/me", json!({ "data": { "id": 42, "username": "ada" } }))
        .with("api.anica.jp/v1/me/animelist*", anica_list(items))
}

async fn pair_anica(app: &Application) -> laravel::Result<()> {
    app.post("/connections/pairings")
        .json(json!({ "provider": "anica" }))
        .await;
    let session = DeviceAuthorization::query().first().await?.unwrap();

    app.travel(6.seconds());
    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .equals("pairing.state", "completed");

    Ok(())
}

// --- MyAnimeList ---------------------------------------------------------------------------------------

fn mal_visit(visit: u32) -> HttpFake {
    let (ids, watched) = shows(visit);
    let items: Vec<Value> = ids
        .iter()
        .map(|id| {
            json!({
                "node": { "id": id, "title": format!("Anime {id}"), "media_type": "tv", "num_episodes": 12, "nsfw": "white" },
                "list_status": {
                    "status": "watching", "score": 8, "num_episodes_watched": if *id == 1 { watched } else { 1 },
                    "is_rewatching": false, "priority": 0, "num_times_rewatched": 0, "rewatch_value": 0,
                    "tags": [], "comments": "", "updated_at": "2026-11-01T10:00:00+00:00"
                }
            })
        })
        .collect();

    client::fake()
        .with("myanimelist.net/v1/oauth2/token", lasting_tokens())
        .with("api.myanimelist.net/v2/users/@me", json!({ "id": 7, "name": "demo" }))
        .with(
            "api.myanimelist.net/v2/users/@me/animelist*",
            json!({ "data": items, "paging": { "next": null } }),
        )
}

async fn pair_mal(app: &Application) -> laravel::Result<()> {
    save_app("mal", "secret").await?;

    authorize(app, "myanimelist", "mal").await?;

    choose_anime(app).await
}

// --- AniList -------------------------------------------------------------------------------------------

fn anilist_visit(visit: u32) -> HttpFake {
    let (ids, watched) = shows(visit);
    let entries: Vec<Value> = ids
        .iter()
        .map(|id| {
            json!({
                "status": "CURRENT", "score": 85, "progress": if *id == 1 { watched } else { 1 }, "repeat": 0, "priority": 0,
                "private": false, "hiddenFromStatusLists": false, "advancedScores": {}, "notes": null,
                "createdAt": 1_696_075_200, "updatedAt": 1_704_443_400, "startedAt": null, "completedAt": null,
                "media": {
                    "id": id, "idMal": null, "title": { "romaji": format!("Romaji {id}"), "english": null, "native": null },
                    "synonyms": [], "format": "TV", "isAdult": false, "episodes": 12
                }
            })
        })
        .collect();
    let viewer = json!({ "data": { "Viewer": { "id": 11, "name": "alice" } } });
    let chunk =
        json!({ "data": { "MediaListCollection": { "hasNextChunk": false, "lists": [{ "entries": entries }] } } });

    client::fake()
        .with(
            "anilist.co/api/v2/oauth/token",
            json!({ "token_type": "Bearer", "access_token": "access", "expires_in": 31_536_000 }),
        )
        .with(
            "graphql.anilist.co*",
            if visit == 1 {
                // Pairing asks for the account first, then the backup asks for the list.
                client::sequence().push(viewer.clone()).push(viewer).push(chunk)
            } else {
                client::sequence().push(viewer).push(chunk)
            },
        )
}

/// A new MyAnimeList or AniList account is backed up once its lists are chosen.
async fn choose_anime(app: &Application) -> laravel::Result<()> {
    let connection = the_connection().await?;

    app.put(format!("/connections/{}/lists", connection.uuid))
        .json(json!({ "lists": ["anime"] }))
        .await
        .assert_redirect();

    Ok(())
}

async fn pair_anilist(app: &Application) -> laravel::Result<()> {
    save_app("anilist", "secret").await?;

    authorize(app, "anilist", "anilist").await?;

    choose_anime(app).await
}

// --- The walk ------------------------------------------------------------------------------------------

/// `visit` installs the provider's fakes for the numbered visit. Pairing already made visit one. Each step is
/// boxed so the test's future stays small.
async fn walk(app: &Application, disk: &FakeDisk, visit: fn(u32) -> HttpFake) -> laravel::Result<()> {
    let connection = the_connection().await?;

    Box::pin(paired(disk, &connection)).await?;
    Box::pin(backed_up_three_times(app, disk, &connection, visit)).await?;
    Box::pin(compared_and_pruned(app, disk, &connection)).await?;
    Box::pin(deleted_and_removed(app, disk, &connection)).await
}

async fn back_up(app: &Application, connection: &Connection, on: u32, fake: HttpFake) -> HttpFake {
    app.travel_to(day(on));
    app.post(format!("/connections/{}/backups", connection.uuid))
        .await
        .assert_redirect();

    fake
}

/// One credential, version one with both shows, one archive on disk.
async fn paired(disk: &FakeDisk, connection: &Connection) -> laravel::Result<()> {
    assert_eq!(Credential::query().count().await?, 1);
    assert_eq!(files(disk).await.len(), 1);
    let first = Snapshot::query().first().await?.unwrap();
    assert_eq!((first.version_number, first.entry_count), (1, 2));
    assert!(
        first
            .path
            .starts_with(&format!("{}/{}/2026/", connection.provider, connection.uuid))
    );

    Ok(())
}

async fn backed_up_three_times(
    app: &Application,
    disk: &FakeDisk,
    connection: &Connection,
    visit: fn(u32) -> HttpFake,
) -> laravel::Result<()> {
    // A day later, a third show and further progress make version two.
    let _http = back_up(app, connection, 3, visit(2)).await;
    assert_eq!(Snapshot::query().count().await?, 2);

    // The same list again: nothing new is stored, and the run says so.
    let _http = back_up(app, connection, 5, visit(2)).await;
    assert_eq!(Snapshot::query().count().await?, 2);
    assert_eq!(ListVersion::query().count().await?, 2);
    let unchanged = BackupRun::query().latest(BackupRun::id).first().await?.unwrap();
    assert_eq!(
        (
            unchanged.status,
            unchanged.added_count,
            unchanged.removed_count,
            unchanged.updated_count,
            unchanged.snapshot_id
        ),
        (RunStatus::Completed, 0, 0, 0, None)
    );

    // Further progress: version three.
    let _http = back_up(app, connection, 7, visit(3)).await;
    assert_eq!(Snapshot::query().count().await?, 3);
    assert_eq!(files(disk).await.len(), 3);

    // The history shows every attempt, and nothing failed.
    assert_eq!(BackupRun::query().count().await?, 4);
    assert_eq!(
        BackupRun::query()
            .filter(BackupRun::status.ne(RunStatus::Completed))
            .count()
            .await?,
        0
    );
    app.get(format!("/sync-history?connection={}", connection.uuid))
        .await
        .assert_inertia()
        .has_count("runs.data", 4);

    Ok(())
}

async fn compared_and_pruned(app: &Application, disk: &FakeDisk, connection: &Connection) -> laravel::Result<()> {
    let uuid = connection.uuid;
    let list = format!("connection={uuid}&list=anime");

    // The first and the third version, compared straight from their files.
    app.get(format!("/snapshots/compare?connection={uuid}&from=1&to=3"))
        .await
        .assert_inertia()
        .equals("state", "ready")
        .load_deferred_props()
        .await
        .scope("comparison", |comparison| {
            comparison
                .equals("summary", json!({ "added": 1, "removed": 0, "updated": 1 }))
                .etc()
        });

    // Keeping one snapshot expires only the oldest, because the two working versions stay.
    app.patch(format!("/connections/{uuid}"))
        .json(json!({ "schedule": "weekly", "schedule_time": "03:00", "schedule_timezone": null, "lists": ["anime"], "retention_keep_last": 1 }))
        .follow_redirects()
        .await
        .assert_ok();
    app.delete(format!("/snapshots/expired?{list}"))
        .follow_redirects()
        .await
        .assert_ok();
    assert_eq!(Snapshot::query().count().await?, 2);
    assert!(
        Snapshot::query()
            .filter(Snapshot::version_number.eq(1u32))
            .first()
            .await?
            .is_none()
    );
    assert_eq!(files(disk).await.len(), 2);

    Ok(())
}

async fn deleted_and_removed(app: &Application, disk: &FakeDisk, connection: &Connection) -> laravel::Result<()> {
    let uuid = connection.uuid;
    let list = format!("connection={uuid}&list=anime");

    // Delete one by hand: its row and file go, the run history stays.
    let second = Snapshot::query()
        .filter(Snapshot::version_number.eq(2u32))
        .first()
        .await?
        .unwrap();
    app.delete(format!("/snapshots/{}?{list}", second.uuid))
        .follow_redirects()
        .await
        .assert_ok();
    assert_eq!(Snapshot::query().count().await?, 1);
    assert_eq!(files(disk).await.len(), 1);
    assert_eq!(BackupRun::query().count().await?, 4);

    // The remaining archive downloads even though the stored credentials can no longer be read.
    db::query!("UPDATE credentials SET token = 'encrypted-with-another-key'")
        .update()
        .await?;
    let third = Snapshot::query().first().await?.unwrap();
    app.get(format!("/snapshots/{}/download", third.uuid)).await.assert_ok();

    // Remove the account: nothing is left behind and the provider is not asked.
    let http = client::fake().prevent_stray_requests();
    app.delete(format!("/connections/{uuid}"))
        .follow_redirects()
        .await
        .assert_ok();
    http.assert_nothing_sent();
    assert!(Connection::find(connection.id).await?.is_none());
    for rows in [
        Snapshot::query().count().await?,
        BackupRun::query().count().await?,
        ListVersion::query().count().await?,
        Credential::query().count().await?,
    ] {
        assert_eq!(rows, 0);
    }
    assert!(files(disk).await.is_empty());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_anica_account_goes_through_its_whole_life(app: Application) -> laravel::Result<()> {
    app.travel_to(day(1));
    let _http = anica_visit(1);
    let disk = storage::fake("backups")?;
    pair_anica(&app).await?;

    walk(&app, &disk, anica_visit).await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_myanimelist_account_goes_through_its_whole_life(app: Application) -> laravel::Result<()> {
    app.travel_to(day(1));
    let _http = mal_visit(1);
    let disk = storage::fake("backups")?;
    pair_mal(&app).await?;

    walk(&app, &disk, mal_visit).await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_anilist_account_goes_through_its_whole_life(app: Application) -> laravel::Result<()> {
    app.travel_to(day(1));
    let _http = anilist_visit(1);
    let disk = storage::fake("backups")?;
    pair_anilist(&app).await?;

    walk(&app, &disk, anilist_visit).await
}
