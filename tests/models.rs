use app::models::{
    BackupRun, Connection, Credential, DeviceAuthorization, DeviceAuthorizationState, ListEntry, ListVersion,
    NewListEntry, ProviderConfiguration, Snapshot,
};
use app::support::{BackupSchedule, ChangeSummary, ConnectionStatus, MediaType, RunStatus};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;
use serde_json::json;

#[laravel::test]
async fn a_new_connection_gets_defaults_a_uuid_and_an_enabled_anime_list(_app: Application) -> laravel::Result<()> {
    let first = Connection::factory().create().await?;
    let second = Connection::factory().create().await?;

    assert_eq!(first.status, ConnectionStatus::Connected);
    assert_eq!(first.schedule, BackupSchedule::Weekly);
    assert_ne!(first.uuid, second.uuid);

    let connection = Connection::query()
        .with(Connection::lists)
        .find_or_fail(first.id)
        .await?;

    assert_eq!(connection.lists.len(), 1);
    assert_eq!(connection.lists[0].media_type, MediaType::Anime);
    assert!(connection.lists[0].enabled);

    Ok(())
}

#[laravel::test]
async fn connections_can_be_looked_up_by_uuid(_app: Application) -> laravel::Result<()> {
    let connection = Connection::factory().create().await?;

    let found = Connection::query()
        .filter(Connection::uuid.eq(connection.uuid))
        .first()
        .await?;

    assert_eq!(found.map(|found| found.id), Some(connection.id));

    Ok(())
}

#[laravel::test]
async fn relationships_load_only_when_requested(_app: Application) -> laravel::Result<()> {
    let connection = Connection::factory().create().await?;
    Credential::factory()
        .for_(Credential::connection, &connection)
        .create()
        .await?;

    let plain = Connection::find_or_fail(connection.id).await?;
    let loaded = Connection::query()
        .with((Connection::credential, Connection::lists))
        .find_or_fail(connection.id)
        .await?;

    assert!(!plain.credential.is_loaded());
    assert!(loaded.credential.is_some());
    assert_eq!(loaded.lists.len(), 1);

    Ok(())
}

#[laravel::test]
async fn secrets_are_encrypted_at_rest_and_read_back_in_plain_text(_app: Application) -> laravel::Result<()> {
    let configuration = create!(ProviderConfiguration::factory() { client_secret: "client-secret-value" }).await?;
    let credential = create!(Credential::factory() {
        token: "access-token-value",
        refresh_token: "refresh-token-value",
        metadata: json!({ "account": "details" }),
    })
    .await?;
    let authorization = create!(DeviceAuthorization::factory() { device_code: "device-code-value" }).await?;

    let token = db::query!("SELECT token FROM credentials WHERE id = {credential.id}")
        .scalar::<String>()
        .await?
        .unwrap();
    let refresh = db::query!("SELECT refresh_token FROM credentials WHERE id = {credential.id}")
        .scalar::<String>()
        .await?
        .unwrap();
    let metadata = db::query!("SELECT metadata FROM credentials WHERE id = {credential.id}")
        .scalar::<String>()
        .await?
        .unwrap();
    let secret = db::query!("SELECT client_secret FROM provider_configurations WHERE id = {configuration.id}")
        .scalar::<String>()
        .await?
        .unwrap();
    let code = db::query!("SELECT device_code FROM device_authorizations WHERE id = {authorization.id}")
        .scalar::<String>()
        .await?
        .unwrap();

    for (stored, plain) in [
        (&token, "access-token-value"),
        (&refresh, "refresh-token-value"),
        (&metadata, "details"),
        (&secret, "client-secret-value"),
        (&code, "device-code-value"),
    ] {
        assert!(!stored.contains(plain), "{plain} is stored in plain text");
    }

    let credential = Credential::find_or_fail(credential.id).await?;
    assert_eq!(&**credential.token, "access-token-value");
    assert_eq!(
        credential.refresh_token.as_deref().map(String::as_str),
        Some("refresh-token-value")
    );
    assert_eq!(credential.metadata.as_deref(), Some(&json!({ "account": "details" })));

    let configuration = ProviderConfiguration::find_or_fail(configuration.id).await?;
    assert_eq!(
        configuration.client_secret.as_deref().map(String::as_str),
        Some("client-secret-value")
    );

    Ok(())
}

#[laravel::test]
async fn no_secret_column_serializes(_app: Application) -> laravel::Result<()> {
    let configuration = create!(ProviderConfiguration::factory() { client_secret: "client-secret-value" }).await?;
    let credential = create!(Credential::factory() {
        token: "access-token-value",
        refresh_token: "refresh-token-value",
        metadata: json!({ "account": "details" }),
    })
    .await?;
    let authorization = create!(DeviceAuthorization::factory() { device_code: "device-code-value" }).await?;

    for (json, hidden) in [
        (
            serde_json::to_string(&configuration)?,
            ["client_secret", "client-secret-value"],
        ),
        (serde_json::to_string(&credential)?, ["token", "access-token-value"]),
        (
            serde_json::to_string(&credential)?,
            ["refresh_token", "refresh-token-value"],
        ),
        (serde_json::to_string(&credential)?, ["metadata", "details"]),
        (
            serde_json::to_string(&authorization)?,
            ["device_code", "device-code-value"],
        ),
    ] {
        for needle in hidden {
            assert!(!json.contains(needle), "{needle} appears in {json}");
        }
    }

    Ok(())
}

#[laravel::test]
async fn device_authorizations_start_pending_with_a_five_second_interval(_app: Application) -> laravel::Result<()> {
    let authorization = DeviceAuthorization::factory().create().await?;

    assert_eq!(authorization.state, DeviceAuthorizationState::Pending);
    assert_eq!(authorization.polling_interval, 5);
    assert!(authorization.connection_id.is_none());

    Ok(())
}

#[laravel::test]
async fn snapshots_and_versions_keep_their_change_summary(_app: Application) -> laravel::Result<()> {
    let summary = ChangeSummary {
        added: 3,
        removed: 1,
        updated: 2,
    };
    let version = create!(ListVersion::factory() { change_summary: summary }).await?;
    let snapshot = create!(Snapshot::factory() { change_summary: summary }).await?;

    let version = ListVersion::find_or_fail(version.id).await?;
    let snapshot = Snapshot::find_or_fail(snapshot.id).await?;

    assert_eq!(version.change_summary, Some(summary));
    assert_eq!(snapshot.change_summary, Some(summary));
    assert_eq!(version.media_type, MediaType::Anime);
    assert_ne!(version.uuid, ListVersion::factory().create().await?.uuid);

    Ok(())
}

#[laravel::test]
async fn a_run_starts_running_with_zero_counts(_app: Application) -> laravel::Result<()> {
    let run = BackupRun::factory().create().await?;

    assert_eq!(run.status, RunStatus::Running);
    assert_eq!(run.media_type, MediaType::Anime);
    assert_eq!((run.added_count, run.removed_count, run.updated_count), (0, 0, 0));
    assert!(run.finished_at.is_none() && run.error.is_none() && run.snapshot_id.is_none());

    Ok(())
}

#[laravel::test]
async fn entries_are_inserted_in_chunks_and_read_back_in_order(_app: Application) -> laravel::Result<()> {
    let version = ListVersion::factory().create().await?;
    let entries: Vec<_> = (1..=1_234)
        .map(|id| NewListEntry {
            provider_media_id: id.to_string(),
            title: format!("Title {id}"),
            entry_hash: format!("{id:064}"),
            data: json!({ "score": id, "status": "completed", "notes": "n", "a": 1 }),
        })
        .collect();

    ListEntry::insert_all(&version, entries).await?;
    let stored = ListEntry::of_version(&version).await?;

    assert_eq!(stored.len(), 1_234);
    assert_eq!(stored[0].provider_media_id, "1");
    assert_eq!(stored[1_233].title, "Title 1234");
    let keys: Vec<_> = stored[0].data.as_object().unwrap().keys().collect();
    assert_eq!(keys, ["score", "status", "notes", "a"]);

    Ok(())
}
