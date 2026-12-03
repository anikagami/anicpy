mod support;

use app::actions::backups::{BackupError, Promotion, promote, run_backup};
use app::events::BackupFinished;
use app::jobs::RunBackup;
use app::models::{BackupRun, Connection, ConnectionList, Credential, ListEntry, ListVersion, Snapshot};
use app::services::archive::{ArchiveLocation, ArchiveSource, ArchiveWriter};
use app::services::canonical::plan_backup;
use app::support::{ConnectionStatus, MediaType, Provider, RunStatus, Trigger};
use laravel::cache;
use laravel::db;
use laravel::event;
use laravel::http::client;
use laravel::model::update;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use support::{anica_connection, anica_item, anica_list};

const LIST_URL: &str = "api.anica.jp/v1/me/animelist*";

fn at(moment: &str) -> Timestamp {
    moment.parse().unwrap()
}

async fn backup(connection: &Connection) -> BackupRun {
    run_backup(connection, Trigger::Manual, MediaType::Anime).await.unwrap()
}

async fn list_of(connection: &Connection) -> laravel::Result<ConnectionList> {
    ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(MediaType::Anime))
        .first()
        .await
        .map(Option::unwrap)
}

async fn files(disk: &storage::FakeDisk) -> Vec<String> {
    let mut files: Vec<String> = disk.all_files("").try_collect().await.unwrap();
    files.sort();
    files
}

// 9.2 BackupService::run

#[laravel::test]
async fn the_first_backup_stores_version_one_with_every_entry_added(app: Application) -> laravel::Result<()> {
    app.travel_to(at("2026-12-02T10:00:00Z"));
    let disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, 1), anica_item(2, 5)]));
    let connection = anica_connection().await?;

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Completed);
    assert_eq!((run.added_count, run.removed_count, run.updated_count), (2, 0, 0));
    assert_eq!(run.error, None);
    assert_eq!(run.finished_at, Some(at("2026-12-02T10:00:00Z")));

    let snapshot = Snapshot::find_or_fail(run.snapshot_id.unwrap()).await?;
    assert_eq!((snapshot.version_number, snapshot.entry_count), (1, 2));
    assert_eq!(files(&disk).await, std::slice::from_ref(&snapshot.path));
    assert!(snapshot.path.ends_with("2026/12/20261202T100000Z-v0001.json.gz"));
    disk.assert_exists(&snapshot.path).await;

    let list = list_of(&connection).await?;
    let version = ListVersion::find_or_fail(list.current_version_id.unwrap()).await?;
    assert_eq!((version.version_number, version.entry_count), (1, 2));
    assert_eq!(list.previous_version_id, None);
    assert_eq!(ListEntry::of_version(&version).await?.len(), 2);

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.last_synced_at, Some(at("2026-12-02T10:00:00Z")));
    assert_eq!(connection.last_changed_at, Some(at("2026-12-02T10:00:00Z")));

    Ok(())
}

#[laravel::test]
async fn an_empty_list_is_still_version_one(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![]));
    let connection = anica_connection().await?;

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Completed);
    assert_eq!(run.added_count, 0);
    let snapshot = Snapshot::find_or_fail(run.snapshot_id.unwrap()).await?;
    assert_eq!((snapshot.version_number, snapshot.entry_count), (1, 0));

    Ok(())
}

#[laravel::test]
async fn an_unchanged_list_stores_nothing_but_moves_the_sync_time(app: Application) -> laravel::Result<()> {
    app.travel_to(at("2026-12-02T10:00:00Z"));
    let disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, 1)]));
    let connection = anica_connection().await?;
    backup(&connection).await;

    app.travel_to(at("2026-12-09T10:00:00Z"));
    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Completed);
    assert_eq!((run.added_count, run.removed_count, run.updated_count), (0, 0, 0));
    assert_eq!(run.snapshot_id, None);
    assert_eq!(files(&disk).await.len(), 1);
    assert_eq!(Snapshot::query().count().await?, 1);
    assert_eq!(ListVersion::query().count().await?, 1);

    let list = list_of(&connection).await?;
    assert_eq!(list.last_synced_at, Some(at("2026-12-09T10:00:00Z")));
    assert_eq!(list.last_changed_at, Some(at("2026-12-02T10:00:00Z")));
    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.last_synced_at, Some(at("2026-12-09T10:00:00Z")));
    assert_eq!(connection.last_changed_at, Some(at("2026-12-02T10:00:00Z")));

    Ok(())
}

#[laravel::test]
async fn a_changed_list_keeps_at_most_two_working_versions_but_every_snapshot(app: Application) -> laravel::Result<()> {
    app.travel_to(at("2026-12-02T10:00:00Z"));
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;

    for (day, episodes) in [(2, 1), (3, 2), (4, 3)] {
        app.travel_to(at(&format!("2026-12-0{day}T10:00:00Z")));
        let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, episodes)]));

        let run = backup(&connection).await;

        assert_eq!(run.status, RunStatus::Completed, "{:?}", run.error);
    }

    assert_eq!(Snapshot::query().count().await?, 3);
    assert_eq!(files(&disk).await.len(), 3);

    let list = list_of(&connection).await?;
    let current = ListVersion::find_or_fail(list.current_version_id.unwrap()).await?;
    let previous = ListVersion::find_or_fail(list.previous_version_id.unwrap()).await?;
    assert_eq!((current.version_number, previous.version_number), (3, 2));
    assert_eq!(ListVersion::query().count().await?, 2);
    assert_eq!(
        ListEntry::query().count().await?,
        2,
        "the dropped version's entries go with it"
    );

    let last = BackupRun::query().latest(BackupRun::id).first().await?.unwrap();
    assert_eq!((last.added_count, last.removed_count, last.updated_count), (0, 0, 1));

    Ok(())
}

#[laravel::test]
async fn a_failed_backup_changes_nothing_but_the_run(app: Application) -> laravel::Result<()> {
    app.travel_to(at("2026-12-02T10:00:00Z"));
    let disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, 1)]));
    backup(&connection).await;

    app.travel_to(at("2026-12-09T10:00:00Z"));
    let _http = client::fake().with(LIST_URL, 500);

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Failed);
    assert_eq!(run.error.as_deref(), Some("Anica responded with HTTP 500."));
    assert_eq!(run.snapshot_id, None);
    assert_eq!(run.finished_at, Some(at("2026-12-09T10:00:00Z")));
    assert_eq!(Snapshot::query().count().await?, 1);
    assert_eq!(files(&disk).await.len(), 1);
    assert_eq!(
        list_of(&connection).await?.last_synced_at,
        Some(at("2026-12-02T10:00:00Z"))
    );
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.last_synced_at,
        Some(at("2026-12-02T10:00:00Z"))
    );
    assert_eq!(
        BackupRun::query()
            .filter(BackupRun::status.eq(RunStatus::Running))
            .count()
            .await?,
        0
    );

    Ok(())
}

#[laravel::test]
async fn a_rejected_token_flags_the_account(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(LIST_URL, 401);
    let connection = anica_connection().await?;

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Failed);
    assert_eq!(run.error.as_deref(), Some("Anica rejected the access token."));
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.status,
        ConnectionStatus::ReauthorizationRequired
    );

    Ok(())
}

#[laravel::test]
async fn a_disconnected_account_stays_disconnected_when_a_backup_fails_for_authorization(
    _app: Application,
) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let mut connection = anica_connection().await?;
    update!(connection {
        status: ConnectionStatus::Disconnected
    })
    .await?;

    let run = backup(&connection).await;

    assert_eq!(run.error.as_deref(), Some("This account is disconnected."));
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.status,
        ConnectionStatus::Disconnected
    );

    Ok(())
}

#[laravel::test]
async fn a_list_the_provider_does_not_have_is_a_failed_run(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;

    let run = run_backup(&connection, Trigger::Manual, MediaType::Manga)
        .await
        .unwrap();

    assert_eq!(run.status, RunStatus::Failed);
    assert_eq!(run.error.as_deref(), Some("Anica does not supply a list of manga."));

    Ok(())
}

#[laravel::test]
async fn an_unexpected_failure_is_logged_and_shown_as_one_sentence(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, 1)]));
    let connection = anica_connection().await?;
    db::query!(
        "CREATE TRIGGER refuse_snapshots BEFORE INSERT ON snapshots BEGIN SELECT RAISE(ABORT, 'secret detail'); END"
    )
    .statement()
    .await?;

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Failed);
    assert_eq!(
        run.error.as_deref(),
        Some("The backup failed unexpectedly. The details are in the application log.")
    );
    assert_eq!(
        files(&disk).await,
        Vec::<String>::new(),
        "the file that was not indexed is deleted"
    );
    assert_eq!(ListVersion::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn a_backup_while_another_holds_the_lock_records_nothing(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;
    let other = anica_connection_named("43").await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    let refused = run_backup(&connection, Trigger::Manual, MediaType::Anime).await;

    assert!(matches!(refused, Err(BackupError::InProgress)));
    assert_eq!(BackupRun::query().count().await?, 0);

    // Another connection is not blocked by it.
    let _disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![]));
    assert_eq!(backup(&other).await.status, RunStatus::Completed);

    lock.release().await?;
    assert_eq!(backup(&connection).await.status, RunStatus::Completed);

    Ok(())
}

async fn anica_connection_named(user_id: &str) -> laravel::Result<Connection> {
    let connection =
        laravel::model::create!(Connection::factory() { provider: "anica", provider_user_id: user_id }).await?;
    laravel::model::create!(app::models::Credential::factory() { connection: &connection }).await?;

    Ok(connection)
}

#[laravel::test]
async fn the_lock_is_released_after_a_failure(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(LIST_URL, 500);
    let connection = anica_connection().await?;

    assert_eq!(backup(&connection).await.status, RunStatus::Failed);
    assert_eq!(backup(&connection).await.status, RunStatus::Failed);

    Ok(())
}

#[laravel::test]
async fn a_run_left_running_by_a_dead_worker_is_failed_by_the_next_backup(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![]));
    let connection = anica_connection().await?;
    let stale = laravel::model::create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Scheduled,
        status: RunStatus::Running,
        started_at: laravel::now().minus(1.hour()),
    })
    .await?;

    let run = backup(&connection).await;

    assert_eq!(run.status, RunStatus::Completed);
    let stale = BackupRun::find_or_fail(stale.id).await?;
    assert_eq!(stale.status, RunStatus::Failed);
    assert_eq!(
        stale.error.as_deref(),
        Some("The backup was interrupted before it finished, so nothing from it was stored.")
    );

    Ok(())
}

#[laravel::test]
async fn a_finished_backup_is_announced_with_its_run(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let events = event::fake().only::<BackupFinished>();
    let _http = client::fake().with(LIST_URL, 500);
    let connection = anica_connection().await?;

    let run = backup(&connection).await;

    events.assert_dispatched_times::<BackupFinished>(1);
    events.assert_dispatched_where::<BackupFinished>(|event| {
        event.run.id == run.id && event.connection.id == connection.id
    });

    Ok(())
}

// 9.3 Version promotion

async fn planned(
    connection: &Connection,
    current: Option<&ListVersion>,
    items: Vec<serde_json::Value>,
) -> laravel::Result<(
    app::services::canonical::BackupPlan,
    app::services::archive::BuiltArchive,
    ArchiveLocation,
)> {
    let _http = client::fake().with(LIST_URL, anica_list(items));
    let credentials = app::services::providers::ProviderCredentials::new("access");
    let fetched = Provider::Anica
        .fetch_list(&credentials, MediaType::Anime)
        .await
        .unwrap();
    let format = Provider::Anica.entry_format(MediaType::Anime).unwrap();
    let plan = plan_backup(format, current, fetched).await?;
    let version = plan.version_number.unwrap();
    let created_at = at("2026-12-05T10:00:00Z");

    let built = ArchiveSource {
        list: plan.candidate.clone(),
        account_id: "42".to_owned(),
        username: "ada".to_owned(),
        version_number: version,
        created_at,
        change_summary: plan.summary(),
    }
    .build()
    .await?;
    let location = ArchiveLocation::new("anica", &connection.uuid, MediaType::Anime, created_at, version).unwrap();

    Ok((plan, built, location))
}

#[laravel::test]
async fn a_plan_made_before_another_backup_finished_is_stale(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let list = list_of(&connection).await?;
    let run = laravel::model::create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        started_at: laravel::now()
    })
    .await?;

    let (plan, built, location) = planned(&connection, None, vec![anica_item(1, 1)]).await?;
    ArchiveWriter::backups()?.write(&location, &built).await.unwrap();

    // A second plan, made against the same (empty) state, loses the race.
    let (rival, rival_built, _) = planned(&connection, None, vec![anica_item(2, 1)]).await?;
    let rival_location = ArchiveLocation::new(
        "anica",
        &connection.uuid,
        MediaType::Anime,
        at("2026-12-05T10:00:01Z"),
        1,
    )
    .unwrap();
    ArchiveWriter::backups()?
        .write(&rival_location, &rival_built)
        .await
        .unwrap();

    let first = promote(Promotion {
        run: &run,
        connection: &connection,
        list: &list,
        plan: &plan,
        built: &built,
        location: &location,
        created_at: at("2026-12-05T10:00:00Z"),
    })
    .await;
    assert!(first.is_ok());

    let stale = promote(Promotion {
        run: &run,
        connection: &connection,
        list: &list,
        plan: &rival,
        built: &rival_built,
        location: &rival_location,
        created_at: at("2026-12-05T10:00:01Z"),
    })
    .await;

    assert_eq!(
        stale.unwrap_err().to_string(),
        "The list changed while this backup was running, so it was not stored. Run the backup again."
    );
    assert_eq!(Snapshot::query().count().await?, 1);
    assert_eq!(ListVersion::query().count().await?, 1);

    Ok(())
}

#[laravel::test]
async fn a_file_that_is_not_there_is_not_indexed(_app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let connection = anica_connection().await?;
    let list = list_of(&connection).await?;
    let run = laravel::model::create!(BackupRun {
        connection: &connection,
        trigger: Trigger::Manual,
        started_at: laravel::now()
    })
    .await?;
    let (plan, built, location) = planned(&connection, None, vec![anica_item(1, 1)]).await?;

    let result = promote(Promotion {
        run: &run,
        connection: &connection,
        list: &list,
        plan: &plan,
        built: &built,
        location: &location,
        created_at: at("2026-12-05T10:00:00Z"),
    })
    .await;

    assert_eq!(
        result.unwrap_err().to_string(),
        "The snapshot file is missing from the archive."
    );
    assert_eq!(Snapshot::query().count().await?, 0);

    Ok(())
}

// 9.4 RunBackup job

fn job(connection: &Connection, trigger: Trigger, limited: bool) -> RunBackup {
    RunBackup {
        connection: connection.clone(),
        trigger,
        limited,
        media_type: MediaType::Anime,
    }
}

#[laravel::test]
async fn the_job_runs_the_backup_with_its_trigger(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let _http = client::fake().with(LIST_URL, anica_list(vec![anica_item(1, 1)]));
    let connection = anica_connection().await?;

    app.job(job(&connection, Trigger::Scheduled, false))
        .await
        .assert_succeeded();

    let run = BackupRun::query().first().await?.unwrap();
    assert_eq!((run.trigger, run.status), (Trigger::Scheduled, RunStatus::Completed));

    Ok(())
}

#[laravel::test]
async fn the_job_does_nothing_for_an_account_that_is_not_connected(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let mut connection = anica_connection().await?;
    update!(connection {
        status: ConnectionStatus::Disconnected
    })
    .await?;

    app.job(job(&connection, Trigger::Manual, false))
        .await
        .assert_succeeded();

    assert_eq!(BackupRun::query().count().await?, 0);
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn the_job_does_nothing_for_a_list_that_is_not_enabled(app: Application) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;
    let mut list = list_of(&connection).await?;
    update!(list { enabled: false }).await?;

    app.job(job(&connection, Trigger::Manual, false))
        .await
        .assert_succeeded();
    app.job(RunBackup {
        media_type: MediaType::Manga,
        ..job(&connection, Trigger::Manual, false)
    })
    .await
    .assert_succeeded();

    assert_eq!(BackupRun::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn a_limited_job_exits_when_the_list_was_synced_meanwhile(app: Application) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;
    let mut list = list_of(&connection).await?;
    update!(list {
        last_synced_at: laravel::now().timestamp().minus(1.hour())
    })
    .await?;

    app.job(job(&connection, Trigger::Manual, true))
        .await
        .assert_succeeded();

    assert_eq!(BackupRun::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn a_job_for_a_busy_connection_goes_back_to_the_queue_for_a_few_seconds(app: Application) -> laravel::Result<()> {
    let _http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    app.job(job(&connection, Trigger::Manual, false))
        .await
        .assert_released_after(5.seconds());

    assert_eq!(BackupRun::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn a_failed_backup_is_recorded_and_the_job_still_succeeds(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(LIST_URL, 500);
    let connection = anica_connection().await?;

    app.job(job(&connection, Trigger::Manual, false))
        .await
        .assert_succeeded();

    assert_eq!(BackupRun::query().first().await?.unwrap().status, RunStatus::Failed);

    Ok(())
}

#[laravel::test]
async fn a_job_for_a_deleted_connection_is_dropped_without_a_run(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let connection = anica_connection().await?;
    Credential::query()
        .filter(Credential::connection_id.eq(connection.id))
        .delete()
        .await?;
    ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .delete()
        .await?;
    Connection::query()
        .filter(Connection::id.eq(connection.id))
        .delete()
        .await?;

    // The test queue is synchronous: the job is stored, its model reloaded, and the missing one drops it.
    job(&connection, Trigger::Manual, false).dispatch().await?;

    assert_eq!(BackupRun::query().count().await?, 0);
    http.assert_nothing_sent();

    Ok(())
}
