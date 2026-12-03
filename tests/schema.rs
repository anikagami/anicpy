use app::constants::ANICA_CLIENT_ID;
use app::models::{
    BackupRun, Connection, ConnectionList, Credential, DeviceAuthorization, ListEntry, ListVersion,
    ProviderConfiguration, Snapshot,
};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;

async fn count(table: &str) -> laravel::Result<u64> {
    db::table(table).count().await
}

#[laravel::test]
async fn the_anica_configuration_is_seeded_without_a_secret(_app: Application) -> laravel::Result<()> {
    let anica = ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq("anica"))
        .first()
        .await?
        .expect("the migration seeds the anica row");

    assert_eq!(anica.client_id.as_deref(), Some(ANICA_CLIENT_ID));
    assert!(anica.client_secret.is_none());
    assert!(anica.callback_url.is_none());

    Ok(())
}

#[laravel::test]
async fn deleting_a_connection_cascades_to_what_it_owns(_app: Application) -> laravel::Result<()> {
    let connection = Connection::factory().create().await?;
    let anica = ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq("anica"))
        .first()
        .await?
        .unwrap();
    let version = ListVersion::factory()
        .for_(ListVersion::connection, &connection)
        .create()
        .await?;
    ListEntry::factory()
        .for_(ListEntry::list_version, &version)
        .create()
        .await?;
    Credential::factory()
        .for_(Credential::connection, &connection)
        .create()
        .await?;
    DeviceAuthorization::factory()
        .for_(DeviceAuthorization::provider_configuration, &anica)
        .for_(DeviceAuthorization::connection, &connection)
        .create()
        .await?;

    assert_eq!(count("connection_lists").await?, 1);

    connection.delete().await?;

    for table in [
        "connection_lists",
        "credentials",
        "device_authorizations",
        "list_versions",
        "list_entries",
    ] {
        assert_eq!(count(table).await?, 0, "{table}");
    }

    Ok(())
}

#[laravel::test]
async fn a_connection_with_snapshots_or_runs_cannot_be_deleted(_app: Application) -> laravel::Result<()> {
    let with_snapshot = Connection::factory().create().await?;
    Snapshot::factory()
        .for_(Snapshot::connection, &with_snapshot)
        .create()
        .await?;
    let with_run = Connection::factory().create().await?;
    BackupRun::factory()
        .for_(BackupRun::connection, &with_run)
        .create()
        .await?;

    for connection in [&with_snapshot, &with_run] {
        let error = connection.clone().delete().await.unwrap_err();

        assert!(
            format!("{error:?}").contains("FOREIGN KEY constraint failed"),
            "{error:?}"
        );
    }

    assert!(Connection::find(with_snapshot.id).await?.is_some());
    assert!(Connection::find(with_run.id).await?.is_some());

    Ok(())
}

#[laravel::test]
async fn deleting_a_version_or_snapshot_clears_the_pointers_to_it(_app: Application) -> laravel::Result<()> {
    let connection = Connection::factory().create().await?;
    let version = ListVersion::factory()
        .for_(ListVersion::connection, &connection)
        .create()
        .await?;
    let snapshot = Snapshot::factory()
        .for_(Snapshot::connection, &connection)
        .create()
        .await?;
    let mut list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();
    laravel::model::update!(list {
        current_version_id: version.id,
        previous_version_id: version.id,
    })
    .await?;
    let run = create!(BackupRun::factory() {
        connection: &connection,
        snapshot: &snapshot,
    })
    .await?;

    version.delete().await?;
    snapshot.delete().await?;

    let list = ConnectionList::find_or_fail(list.id).await?;
    assert_eq!(list.current_version_id, None);
    assert_eq!(list.previous_version_id, None);
    assert_eq!(BackupRun::find_or_fail(run.id).await?.snapshot_id, None);

    Ok(())
}

#[laravel::test]
async fn an_account_is_unique_per_provider(_app: Application) -> laravel::Result<()> {
    let first = Connection::factory().create().await?;

    let duplicate = create!(Connection::factory() {
        provider: first.provider.clone(),
        provider_user_id: first.provider_user_id.clone(),
    })
    .await;
    let other_provider = create!(Connection::factory() {
        provider: "mal",
        provider_user_id: first.provider_user_id.clone(),
    })
    .await;

    assert!(duplicate.is_err());
    assert!(other_provider.is_ok());

    Ok(())
}
