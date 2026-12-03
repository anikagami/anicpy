mod support;

use app::actions::backups::run_backup;
use app::actions::retention::{expired, summary};
use app::actions::snapshots::{SnapshotError, delete, prune, prune_locked};
use app::models::{BackupRun, Connection, ConnectionList, ListVersion, Snapshot};
use app::support::{MediaType, RunStatus, Trigger};
use laravel::cache;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use support::{anica_connection, anica_item, anica_list};

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
}

fn path(connection: &Connection, media_type: MediaType, number: u32) -> String {
    let directory = if media_type == MediaType::Manga { "/manga" } else { "" };

    format!(
        "anica/{}{directory}/2026/11/2026110{number}T000000Z-v{number:04}.json.gz",
        connection.uuid
    )
}

/// Snapshots v1..=count of a list, one a day, the last two being the list's working versions.
async fn snapshots(
    connection: &Connection,
    media_type: MediaType,
    count: u32,
    disk: &storage::FakeDisk,
) -> laravel::Result<Vec<Snapshot>> {
    let mut made = Vec::new();

    for number in 1..=count {
        let location = path(connection, media_type, number);
        disk.put(&location, b"archive".as_slice()).await?;
        made.push(
            create!(Snapshot::factory() {
                connection: connection,
                media_type: media_type,
                version_number: number,
                path: location.as_str(),
                created_at: now().minus(i64::from(count - number).days()),
            })
            .await?,
        );
    }

    let version = |number| create!(ListVersion::factory() { connection: connection, media_type: media_type, version_number: number });
    let (previous, current) = (version(count - 1).await?, version(count).await?);
    let mut list = match ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(media_type))
        .first()
        .await?
    {
        Some(list) => list,
        None => {
            create!(ConnectionList {
                connection: connection,
                media_type: media_type
            })
            .await?
        }
    };
    update!(list {
        current_version_id: current.id,
        previous_version_id: previous.id
    })
    .await?;

    Ok(made)
}

fn numbers(list: &[Snapshot]) -> Vec<u32> {
    list.iter().map(|snapshot| snapshot.version_number).collect()
}

async fn files(disk: &storage::FakeDisk) -> usize {
    disk.all_files("").try_collect::<Vec<String>>().await.unwrap().len()
}

// 17.1 Retention policy

#[test]
fn the_summary_names_each_limit_or_says_everything_is_kept() {
    assert_eq!(summary(None, None), "Keeps every snapshot");
    assert_eq!(summary(Some(3), None), "Keeps the latest 3");
    assert_eq!(summary(None, Some(30)), "Deletes after 30 days");
    assert_eq!(summary(Some(3), Some(30)), "Keeps the latest 3 · Deletes after 30 days");
}

#[laravel::test]
async fn keep_last_expires_the_oldest_snapshots_oldest_first(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    snapshots(&connection, MediaType::Anime, 6, &disk).await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;

    assert_eq!(numbers(&expired(&connection, MediaType::Anime).await?), [1, 2, 3]);

    Ok(())
}

#[laravel::test]
async fn nothing_expires_without_a_limit(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    snapshots(&connection, MediaType::Anime, 6, &disk).await?;

    assert!(expired(&connection, MediaType::Anime).await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn the_working_versions_are_never_expired_whatever_the_limits(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    snapshots(&connection, MediaType::Anime, 6, &disk).await?;
    update!(connection {
        retention_keep_last: 1u32,
        retention_max_age_days: 1u32
    })
    .await?;

    // Version 5 and 6 are current and previous: both limits would take them.
    assert_eq!(numbers(&expired(&connection, MediaType::Anime).await?), [1, 2, 3, 4]);

    Ok(())
}

#[laravel::test]
async fn age_expires_an_old_snapshot_unless_it_is_a_working_version(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    let made = snapshots(&connection, MediaType::Anime, 3, &disk).await?;
    update!(connection {
        retention_max_age_days: 30u32
    })
    .await?;
    for (snapshot, days) in made.into_iter().zip([45, 45, 1]) {
        let mut snapshot = snapshot;
        update!(snapshot {
            created_at: now().minus(days.days())
        })
        .await?;
    }

    // Version 2 is 45 days old but the previous version, so only version 1 goes.
    assert_eq!(numbers(&expired(&connection, MediaType::Anime).await?), [1]);

    Ok(())
}

#[laravel::test]
async fn each_list_is_judged_on_its_own(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    snapshots(&connection, MediaType::Anime, 6, &disk).await?;
    snapshots(&connection, MediaType::Manga, 6, &disk).await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;

    let deleted = prune(&connection, MediaType::Anime).await.unwrap();

    assert_eq!(deleted, 3);
    let left: Vec<(MediaType, u32)> = Snapshot::query()
        .order_by(Snapshot::media_type)
        .order_by(Snapshot::version_number)
        .get()
        .await?
        .into_iter()
        .map(|snapshot| (snapshot.media_type, snapshot.version_number))
        .collect();
    assert_eq!(
        left.iter()
            .filter(|(media, _)| *media == MediaType::Anime)
            .map(|(_, number)| *number)
            .collect::<Vec<_>>(),
        [4, 5, 6]
    );
    assert_eq!(left.iter().filter(|(media, _)| *media == MediaType::Manga).count(), 6);
    assert_eq!(files(&disk).await, 9);

    Ok(())
}

// 17.2 Delete one snapshot

#[laravel::test]
async fn deleting_a_snapshot_removes_its_row_and_file_but_keeps_the_run_history(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let made = snapshots(&connection, MediaType::Anime, 3, &disk).await?;
    let run = create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        status: RunStatus::Completed,
        snapshot_id: made[0].id,
        started_at: now(),
    })
    .await?;

    delete(&connection, &made[0]).await.unwrap();

    assert!(Snapshot::find(made[0].id).await?.is_none());
    assert!(!disk.exists(&made[0].path).await?);
    assert_eq!(files(&disk).await, 2);
    let run = BackupRun::find_or_fail(run.id).await?;
    assert_eq!((run.status, run.snapshot_id), (RunStatus::Completed, None));

    Ok(())
}

#[laravel::test]
async fn the_working_versions_snapshot_can_be_deleted_by_hand_and_the_list_stays(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let made = snapshots(&connection, MediaType::Anime, 3, &disk).await?;

    delete(&connection, &made[2]).await.unwrap();

    let list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();
    assert!(list.current_version_id.is_some());
    assert_eq!(ListVersion::query().count().await?, 2);

    Ok(())
}

#[laravel::test]
async fn a_locked_connection_deletes_nothing(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    let made = snapshots(&connection, MediaType::Anime, 6, &disk).await?;
    update!(connection {
        retention_keep_last: 3u32
    })
    .await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    assert!(matches!(
        delete(&connection, &made[0]).await,
        Err(SnapshotError::InProgress)
    ));
    assert!(matches!(
        prune(&connection, MediaType::Anime).await,
        Err(SnapshotError::InProgress)
    ));

    assert_eq!(Snapshot::query().count().await?, 6);
    assert_eq!(files(&disk).await, 6);

    Ok(())
}

#[laravel::test]
async fn a_file_that_is_already_gone_does_not_stop_the_delete(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let made = snapshots(&connection, MediaType::Anime, 3, &disk).await?;
    disk.delete(&made[0].path).await?;

    delete(&connection, &made[0]).await.unwrap();

    assert!(Snapshot::find(made[0].id).await?.is_none());

    Ok(())
}

#[laravel::test]
async fn a_successful_backup_applies_retention_under_its_own_lock(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let disk = storage::fake("backups")?;
    let mut connection = anica_connection().await?;
    update!(connection {
        retention_keep_last: 1u32
    })
    .await?;

    for (day, episodes) in [(2, 1), (3, 2), (4, 3)] {
        app.travel_to(format!("2026-12-0{day}T10:00:00Z").parse::<Timestamp>().unwrap());
        let _http = client::fake().with(
            "api.anica.jp/v1/me/animelist*",
            anica_list(vec![anica_item(1, episodes)]),
        );

        let run = run_backup(&connection, Trigger::Manual, MediaType::Anime)
            .await
            .unwrap();
        assert_eq!(run.status, RunStatus::Completed, "{:?}", run.error);
    }

    // Version 1 is outside "the latest 1" and no longer a working version, so it went; 2 and 3 are working.
    let left: Vec<u32> = Snapshot::query()
        .order_by(Snapshot::version_number)
        .get()
        .await?
        .iter()
        .map(|s| s.version_number)
        .collect();
    assert_eq!(left, [2, 3]);
    assert_eq!(files(&disk).await, 2);

    // An unchanged list ages the snapshots too: nothing is left to delete here, and the run still completes.
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", anica_list(vec![anica_item(1, 3)]));
    let run = run_backup(&connection, Trigger::Manual, MediaType::Anime)
        .await
        .unwrap();
    assert_eq!(run.status, RunStatus::Completed);
    assert_eq!(prune_locked(&connection, MediaType::Anime).await?, 0);

    Ok(())
}
