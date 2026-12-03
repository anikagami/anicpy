use app::actions::connections::{connected_accounts, disconnect, require_reauthorization_for};
use app::actions::pairing::{PairingError, save_paired_connection};
use app::events::ConnectionPaired;
use app::jobs::RunBackup;
use app::listeners::schedule_next_backup;
use app::models::{
    Connection, ConnectionList, Credential, DeviceAuthorization, DeviceAuthorizationState, ProviderConfiguration,
    Setting,
};
use app::services::providers::ProviderCredentials;
use app::support::{AuthenticationType, BackupSchedule, ConnectionStatus, MediaType, Provider};
use laravel::db;
use laravel::event;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::queue;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::{Value, json};

fn anica_account(id: u64, username: &str) -> Value {
    json!({ "data": { "id": id, "username": username } })
}

fn approved() -> ProviderCredentials {
    ProviderCredentials {
        token: "approved-access".to_owned(),
        refresh_token: Some("approved-refresh".to_owned()),
        expires_at: Some(laravel::now().timestamp().plus(1.hour())),
        scopes: vec!["account:read".to_owned(), "anicpy:status".to_owned()],
        metadata: Value::Null,
    }
}

async fn pair(
    credentials: ProviderCredentials,
    reconnecting: Option<&Connection>,
) -> Result<app::actions::pairing::PairedConnection, PairingError> {
    save_paired_connection(Provider::Anica, credentials, reconnecting, None).await
}

async fn credentials_of(connection: &Connection) -> laravel::Result<Vec<Credential>> {
    Credential::query()
        .filter(Credential::connection_id.eq(connection.id))
        .get()
        .await
}

// 8.4 Pairing saver and events

#[laravel::test]
async fn a_new_account_gets_the_defaults_a_list_a_credential_and_a_first_due_time(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>()?);
    Setting::put("default_schedule", Some(json!("monthly"))).await?;
    Setting::put("default_retention_keep_last", Some(json!(5))).await?;
    Setting::put("default_retention_max_age_days", Some(json!(90))).await?;
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada"));

    let paired = pair(approved(), None).await.unwrap();

    assert!(!paired.reconnected);
    let connection = Connection::query()
        .with((Connection::credential, Connection::lists))
        .find_or_fail(paired.connection.id)
        .await?;
    assert_eq!(
        (connection.provider.as_str(), connection.provider_user_id.as_str()),
        ("anica", "42")
    );
    assert_eq!(connection.username, "ada");
    assert_eq!(connection.status, ConnectionStatus::Connected);
    assert_eq!(connection.schedule, BackupSchedule::Monthly);
    assert_eq!(
        (connection.retention_keep_last, connection.retention_max_age_days),
        (Some(5), Some(90))
    );
    assert!(connection.schedule_time.len() == 5 && connection.schedule_time.contains(':'));
    assert_eq!(connection.lists.len(), 1);
    assert_eq!(connection.lists[0].media_type, MediaType::Anime);

    let credential = connection.credential.as_ref().unwrap();
    assert_eq!(credential.authentication_type, AuthenticationType::DeviceOauth);
    assert_eq!(credential.token.as_str(), "approved-access");
    assert_eq!(
        credential.refresh_token.as_deref().map(String::as_str),
        Some("approved-refresh")
    );
    assert_eq!(credential.scopes.as_deref().map(Vec::len), Some(2));
    assert!(credential.metadata.is_none());

    // The first scheduled backup is a full interval away.
    let next = connection.next_backup_at.unwrap();
    assert!(next > "2026-12-31T00:00:00Z".parse::<Timestamp>()? && next <= "2027-01-02T00:00:00Z".parse()?);

    Ok(())
}

#[laravel::test]
async fn a_pairing_dispatches_connection_paired_once(_app: Application) -> laravel::Result<()> {
    let events = event::fake().only::<ConnectionPaired>();
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada"));

    pair(approved(), None).await.unwrap();
    events.assert_dispatched_times::<ConnectionPaired>(1);
    events
        .assert_dispatched_where::<ConnectionPaired>(|event| !event.reconnected && event.connection.username == "ada");

    pair(approved(), None).await.unwrap();
    events.assert_dispatched_times::<ConnectionPaired>(2);
    events.assert_dispatched_where::<ConnectionPaired>(|event| event.reconnected);

    Ok(())
}

#[laravel::test]
async fn adding_a_connected_account_again_is_a_reconnect_that_keeps_its_history(
    app: Application,
) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada-renamed"));
    let mut existing = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "42",
        username: "ada",
        schedule: BackupSchedule::EveryTwoWeeks,
        schedule_time: "21:15",
        retention_keep_last: 9,
    })
    .await?;
    create!(Credential::factory() { connection: &existing, token: "old-access" }).await?;
    update!(existing {
        status: ConnectionStatus::ReauthorizationRequired
    })
    .await?;

    let paired = pair(approved(), None).await.unwrap();

    assert!(paired.reconnected);
    assert_eq!(paired.connection.id, existing.id);
    assert_eq!(Connection::query().count().await?, 1);

    let (connection, credentials) = (
        Connection::find_or_fail(existing.id).await?,
        credentials_of(&existing).await?,
    );
    assert_eq!(connection.status, ConnectionStatus::Connected);
    assert_eq!(connection.username, "ada-renamed");
    assert_eq!(
        (connection.schedule, connection.schedule_time.as_str()),
        (BackupSchedule::EveryTwoWeeks, "21:15")
    );
    assert_eq!(connection.retention_keep_last, Some(9));
    assert_eq!(
        ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(existing.id))
            .count()
            .await?,
        1
    );
    assert_eq!(credentials.len(), 1);
    assert_eq!(credentials[0].token.as_str(), "approved-access");
    app.travel_back();

    Ok(())
}

#[laravel::test]
async fn a_manual_schedule_stays_unscheduled_after_a_reconnect(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada"));
    let existing = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "42",
        schedule: BackupSchedule::Manual,
    })
    .await?;

    pair(approved(), None).await.unwrap();

    assert_eq!(Connection::find_or_fail(existing.id).await?.next_backup_at, None);

    Ok(())
}

#[laravel::test]
async fn the_wrong_account_is_never_attached_to_a_reconnection(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(99, "mallory"));
    let existing = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "42",
        username: "ada",
    })
    .await?;
    create!(Credential::factory() { connection: &existing, token: "old-access" }).await?;

    let error = pair(approved(), Some(&existing)).await.unwrap_err();

    assert_eq!(
        error.to_string(),
        "The approval was for a different account (mallory) than the one being reconnected (ada)."
    );
    assert_eq!(Connection::query().count().await?, 1);
    assert_eq!(credentials_of(&existing).await?[0].token.as_str(), "old-access");

    Ok(())
}

#[laravel::test]
async fn an_approval_that_cannot_identify_its_account_saves_nothing(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me", 401);

    let error = pair(approved(), None).await.unwrap_err();

    assert_eq!(
        error.to_string(),
        "The approval could not be completed: Anica rejected the access token."
    );
    assert_eq!(Connection::query().count().await?, 0);
    assert_eq!(Credential::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn the_credentials_are_replaced_without_reading_the_old_ones(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada"));
    let existing = create!(Connection::factory() { provider: "anica", provider_user_id: "42" }).await?;
    create!(Credential::factory() { connection: &existing }).await?;
    db::query!("UPDATE credentials SET token = 'encrypted-with-another-key'")
        .update()
        .await?;

    pair(approved(), None).await.unwrap();

    assert_eq!(credentials_of(&existing).await?[0].token.as_str(), "approved-access");

    Ok(())
}

#[laravel::test]
async fn the_listener_schedules_a_full_interval_from_now(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>()?);
    let connection =
        create!(Connection::factory() { schedule: BackupSchedule::Weekly, schedule_time: "03:00" }).await?;

    app.listener(
        schedule_next_backup,
        ConnectionPaired {
            connection: connection.clone(),
            reconnected: false,
        },
    )
    .await?;

    let next = Connection::find_or_fail(connection.id).await?.next_backup_at;
    assert_eq!(next, Some("2026-12-09T03:00:00Z".parse::<Timestamp>()?));

    Ok(())
}

// 8.7 Reauthorization and disconnect

#[laravel::test]
async fn changing_a_provider_app_flags_only_its_connected_accounts(_app: Application) -> laravel::Result<()> {
    let first = create!(Connection::factory() { provider: "mal", username: "b-second" }).await?;
    let second = create!(Connection::factory() { provider: "mal", username: "a-first" }).await?;
    let disconnected =
        create!(Connection::factory() { provider: "mal", status: ConnectionStatus::Disconnected }).await?;
    let flagged =
        create!(Connection::factory() { provider: "mal", status: ConnectionStatus::ReauthorizationRequired }).await?;
    let other_provider = create!(Connection::factory() { provider: "anilist" }).await?;

    for connection in [&first, &second, &flagged, &other_provider] {
        create!(Credential::factory() { connection: connection, refresh_token: "refresh" }).await?;
    }

    let names: Vec<_> = connected_accounts("mal")
        .await?
        .into_iter()
        .map(|connection| connection.username)
        .collect();
    assert_eq!(names, ["a-first", "b-second"]);

    assert_eq!(require_reauthorization_for("mal").await?, 2);

    for connection in [&first, &second] {
        assert_eq!(
            Connection::find_or_fail(connection.id).await?.status,
            ConnectionStatus::ReauthorizationRequired
        );
        assert!(credentials_of(connection).await?[0].refresh_token.is_none());
    }
    assert_eq!(
        Connection::find_or_fail(disconnected.id).await?.status,
        ConnectionStatus::Disconnected
    );
    assert_eq!(
        Connection::find_or_fail(flagged.id).await?.status,
        ConnectionStatus::ReauthorizationRequired
    );
    assert!(credentials_of(&flagged).await?[0].refresh_token.is_some());
    assert_eq!(
        Connection::find_or_fail(other_provider.id).await?.status,
        ConnectionStatus::Connected
    );
    assert!(credentials_of(&other_provider).await?[0].refresh_token.is_some());

    assert_eq!(require_reauthorization_for("mal").await?, 0);

    Ok(())
}

#[laravel::test]
async fn disconnecting_removes_the_credential_and_pending_pairings_but_keeps_the_history(
    _app: Application,
) -> laravel::Result<()> {
    let connection =
        create!(Connection::factory() { next_backup_at: laravel::now().timestamp().plus(3.days()) }).await?;
    create!(Credential::factory() { connection: &connection }).await?;
    let configuration = ProviderConfiguration::factory().create().await?;

    let pending = create!(DeviceAuthorization::factory() { provider_configuration: &configuration, connection_id: connection.id }).await?;
    let completed = create!(DeviceAuthorization::factory() {
        provider_configuration: &configuration,
        connection_id: connection.id,
        state: DeviceAuthorizationState::Completed,
    })
    .await?;

    disconnect(connection.id).await?;

    let connection = Connection::find_or_fail(connection.id).await?;
    assert_eq!(connection.status, ConnectionStatus::Disconnected);
    assert_eq!(connection.next_backup_at, None);
    assert!(credentials_of(&connection).await?.is_empty());
    assert!(DeviceAuthorization::find(pending.id).await?.is_none());
    assert!(DeviceAuthorization::find(completed.id).await?.is_some());
    assert_eq!(
        ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(connection.id))
            .count()
            .await?,
        1
    );

    // Idempotent.
    disconnect(connection.id).await?;
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.status,
        ConnectionStatus::Disconnected
    );

    Ok(())
}

#[laravel::test]
async fn a_pairing_queues_an_unlimited_backup_of_every_enabled_list(_app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let _http = client::fake().with("api.anica.jp/v1/me", anica_account(42, "ada"));

    let paired = pair(approved(), None).await.unwrap();
    create!(ConnectionList {
        connection: &paired.connection,
        media_type: MediaType::Manga
    })
    .await?;
    jobs.assert_pushed_times::<RunBackup>(1);
    jobs.assert_pushed_where::<RunBackup>(|job| {
        job.connection.id == paired.connection.id
            && job.trigger == app::support::Trigger::Manual
            && !job.limited
            && job.media_type == MediaType::Anime
    });

    // A reconnect is backed up straight away too, even right after a sync.
    update!(ConnectionList::query().filter(ConnectionList::connection_id.eq(paired.connection.id)) {
        last_synced_at: laravel::now().timestamp(),
    })
    .await?;
    let reconnected = pair(approved(), None).await.unwrap();
    assert!(reconnected.reconnected);
    jobs.assert_pushed_times::<RunBackup>(1 + 2);

    Ok(())
}
