mod support;

use app::actions::backups::{Recovered, recover, recover_while_locked};
use app::models::{BackupRun, Connection, Snapshot};
use app::support::{MediaType, RunStatus, Trigger};
use laravel::cache;
use laravel::model::create;
use laravel::storage::{self, FakeDisk};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::{Dates, ToSpan};
use support::anica_connection;

async fn put(disk: &FakeDisk, connection: &Connection, relative: &str) -> String {
    let path = format!("anica/{}/{relative}", connection.uuid);
    disk.put(&path, b"bytes".as_slice()).await.unwrap();

    path
}

async fn files(disk: &FakeDisk) -> Vec<String> {
    let mut files: Vec<String> = disk.all_files("").try_collect().await.unwrap();
    files.sort();
    files
}

async fn index(connection: &Connection, media_type: MediaType, path: &str, version: u32) -> laravel::Result<()> {
    create!(Snapshot::factory() { connection: connection, media_type: media_type, path: path, version_number: version }).await?;

    Ok(())
}

async fn running_run(connection: &Connection) -> laravel::Result<BackupRun> {
    create!(BackupRun {
        connection: connection,
        trigger: Trigger::Scheduled,
        status: RunStatus::Running,
        started_at: laravel::now().minus(1.hour()),
    })
    .await
}

// 9.5 Recovery

#[laravel::test]
async fn runs_left_running_are_failed_as_interrupted_for_this_connection_only(
    _app: Application,
) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let other = Connection::factory().create().await?;
    let stuck = running_run(&connection).await?;
    let manga = create!(BackupRun {
        connection: &connection,
        media_type: MediaType::Manga,
        trigger: Trigger::Manual,
        status: RunStatus::Running,
        started_at: laravel::now(),
    })
    .await?;
    let elsewhere = running_run(&other).await?;
    let finished = create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        status: RunStatus::Completed,
        started_at: laravel::now()
    })
    .await?;

    let recovered = recover(&connection).await?.unwrap();

    assert_eq!(recovered.failed_runs, 2);
    for id in [stuck.id, manga.id] {
        let run = BackupRun::find_or_fail(id).await?;
        assert_eq!(run.status, RunStatus::Failed);
        assert_eq!(
            run.error.as_deref(),
            Some("The backup was interrupted before it finished, so nothing from it was stored.")
        );
        assert!(run.finished_at.is_some());
    }
    assert_eq!(BackupRun::find_or_fail(elsewhere.id).await?.status, RunStatus::Running);
    assert_eq!(BackupRun::find_or_fail(finished.id).await?.status, RunStatus::Completed);

    Ok(())
}

#[laravel::test]
async fn staged_files_and_unindexed_archives_are_removed_and_everything_else_stays(
    _app: Application,
) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;

    let indexed = put(&disk, &connection, "2026/11/20261127T030000Z-v0001.json.gz").await;
    index(&connection, MediaType::Anime, &indexed, 1).await?;
    let manga_indexed = put(&disk, &connection, "manga/2026/11/20261127T030000Z-v0001.json.gz").await;
    index(&connection, MediaType::Manga, &manga_indexed, 1).await?;

    let staged = put(&disk, &connection, "tmp/0a1b.part").await;
    let manga_staged = put(&disk, &connection, "manga/tmp/0a1b.part").await;
    let orphan = put(&disk, &connection, "2026/12/20261202T100000Z-v0002.json.gz").await;
    let manga_orphan = put(&disk, &connection, "manga/2026/12/20261202T100000Z-v0002.json.gz").await;
    let large_version = put(&disk, &connection, "2026/12/20261203T100000Z-v10000.json.gz").await;

    let keep = [
        put(&disk, &connection, "notes.txt").await,
        put(&disk, &connection, "tmp/readme.txt").await,
        put(&disk, &connection, "2026/12/20261202T100000Z-v2.json.gz").await,
        put(&disk, &connection, "2026/12/backup.json.gz").await,
        put(&disk, &connection, "2026/12/sub/20261202T100000Z-v0002.json.gz").await,
        put(&disk, &connection, "tmp/sub/x.part").await,
    ];
    let foreign = "anica/someone-else/2026/12/20261202T100000Z-v0002.json.gz";
    disk.put(foreign, b"bytes".as_slice()).await.unwrap();

    let recovered = recover(&connection).await?.unwrap();

    assert_eq!(
        recovered,
        Recovered {
            failed_runs: 0,
            temporary_files: 2,
            archives: 3,
            not_removed: 0
        }
    );

    let mut expected: Vec<String> = [indexed, manga_indexed, foreign.to_owned()]
        .into_iter()
        .chain(keep)
        .collect();
    expected.sort();
    assert_eq!(files(&disk).await, expected);
    for gone in [staged, manga_staged, orphan, manga_orphan, large_version] {
        disk.assert_missing(&gone).await;
    }

    Ok(())
}

#[laravel::test]
async fn a_second_recovery_finds_nothing(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    put(&disk, &connection, "tmp/a.part").await;
    running_run(&connection).await?;

    assert_ne!(recover(&connection).await?.unwrap(), Recovered::default());
    assert_eq!(recover(&connection).await?.unwrap(), Recovered::default());

    Ok(())
}

#[laravel::test]
async fn a_connection_that_never_had_files_recovers_cleanly(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;

    assert_eq!(recover(&connection).await?.unwrap(), Recovered::default());

    Ok(())
}

#[laravel::test]
async fn a_connection_whose_lock_is_held_is_skipped_untouched(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let staged = put(&disk, &connection, "tmp/a.part").await;
    let run = running_run(&connection).await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    assert_eq!(recover(&connection).await?, None);

    disk.assert_exists(&staged).await;
    assert_eq!(BackupRun::find_or_fail(run.id).await?.status, RunStatus::Running);

    // The caller that already holds the lock recovers directly.
    assert_eq!(recover_while_locked(&connection).await?.failed_runs, 1);

    Ok(())
}
