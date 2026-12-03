use app::actions::pairing::{cancel_device, poll_device, start_device};
use app::models::{Connection, Credential, DeviceAuthorization, DeviceAuthorizationState, ProviderConfiguration};
use app::support::{ConnectionStatus, Provider};
use laravel::db;
use laravel::http::client;
use laravel::model::create;
use laravel::task;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::{Value, json};

const NOW: &str = "2026-12-02T10:00:00Z";

fn now() -> Timestamp {
    NOW.parse().unwrap()
}

fn grant() -> Value {
    json!({
        "device_code": "device-secret",
        "user_code": "ABCD1234",
        "verification_uri": "https://anica.jp/oauth2/device",
        "verification_uri_complete": "https://anica.jp/oauth2/device?user_code=ABCD1234",
        "expires_in": 600,
        "interval": 5,
    })
}

fn tokens() -> Value {
    json!({ "token_type": "Bearer", "access_token": "approved", "refresh_token": "refresh", "expires_in": 3600 })
}

fn pending_answer(error: &str) -> client::FakeResponse {
    client::response().status(400).json(json!({ "error": error }))
}

async fn session(interval: u16, next_poll_in: i64) -> laravel::Result<DeviceAuthorization> {
    let configuration = ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq("anica"))
        .first()
        .await?
        .unwrap();

    create!(DeviceAuthorization {
        provider_configuration: &configuration,
        device_code: "device-secret",
        user_code: "ABCD1234",
        verification_uri: "https://anica.jp/oauth2/device",
        expires_at: now().plus(10.minutes()),
        polling_interval: interval,
        next_poll_at: now().plus(next_poll_in.seconds()),
    })
    .await
}

async fn reload(session: &DeviceAuthorization) -> laravel::Result<DeviceAuthorization> {
    DeviceAuthorization::find_or_fail(session.id).await
}

// 8.5 Device pairing service: start

#[laravel::test]
async fn starting_stores_a_pending_session_with_the_code_encrypted(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().with("anica.jp/oauth2/device/code", grant());

    let session = start_device(Provider::Anica, None).await.unwrap();

    http.assert_sent_count(1);
    assert_eq!(session.state, DeviceAuthorizationState::Pending);
    assert_eq!(session.user_code, "ABCD1234");
    assert_eq!(session.polling_interval, 5);
    assert_eq!(session.expires_at, now().plus(10.minutes()));
    assert_eq!(session.next_poll_at, Some(now().plus(5.seconds())));
    assert_eq!(session.connection_id, None);
    assert_eq!(session.device_code.as_str(), "device-secret");

    let stored = db::query!("SELECT device_code FROM device_authorizations WHERE id = {session.id}")
        .scalar::<String>()
        .await?
        .unwrap();
    assert!(!stored.contains("device-secret"));

    Ok(())
}

#[laravel::test]
async fn starting_restores_the_anica_configuration_row(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("anica.jp/oauth2/device/code", grant());
    db::query!("UPDATE provider_configurations SET client_id = 'edited', client_secret = 'x', callback_url = 'http://x' WHERE provider = 'anica'")
        .update()
        .await?;

    start_device(Provider::Anica, None).await.unwrap();

    let row = ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq("anica"))
        .first()
        .await?
        .unwrap();
    assert_eq!(row.client_id.as_deref(), Some("1e74e468-586c-4634-af6a-5aaf2d85c825"));
    assert!(row.client_secret.is_none() && row.callback_url.is_none());

    db::query!("DELETE FROM provider_configurations WHERE provider = 'anica'")
        .delete()
        .await?;
    start_device(Provider::Anica, None).await.unwrap();
    assert_eq!(
        ProviderConfiguration::query()
            .filter(ProviderConfiguration::provider.eq("anica"))
            .count()
            .await?,
        1
    );

    Ok(())
}

#[laravel::test]
async fn a_reconnect_records_its_connection(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("anica.jp/oauth2/device/code", grant());
    let connection = create!(Connection::factory() { provider: "anica" }).await?;

    let session = start_device(Provider::Anica, Some(&connection)).await.unwrap();

    assert_eq!(session.connection_id, Some(connection.id));

    Ok(())
}

#[laravel::test]
async fn pairing_by_device_is_refused_for_other_providers_and_connections(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();

    assert_eq!(
        start_device(Provider::AniList, None).await.unwrap_err().to_string(),
        "Provider [anilist] does not pair by device authorization."
    );

    let foreign = create!(Connection::factory() { provider: "mal" }).await?;
    assert_eq!(
        start_device(Provider::Anica, Some(&foreign))
            .await
            .unwrap_err()
            .to_string(),
        "The connection belongs to a different provider."
    );
    http.assert_nothing_sent();

    Ok(())
}

// Polling

#[laravel::test]
async fn a_poll_before_the_next_poll_time_never_reaches_anica(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().prevent_stray_requests();
    let session = session(5, 3).await?;

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Pending);
    assert_eq!(progress.next_poll_at, Some(now().plus(3.seconds())));
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn the_next_poll_time_is_claimed_before_anica_is_asked(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().with("anica.jp/oauth2/token", pending_answer("authorization_pending"));
    let session = session(7, -1).await?;

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Pending);
    assert_eq!(progress.next_poll_at, Some(now().plus(7.seconds())));
    assert_eq!(reload(&session).await?.next_poll_at, Some(now().plus(7.seconds())));
    http.assert_sent_count(1);

    // Asking again straight away does nothing.
    poll_device(session.id).await.unwrap();
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn a_failed_check_keeps_the_session_pending_and_shows_the_reason(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let _http = client::fake().with("anica.jp/oauth2/token", client::response().status(500).json(json!({})));
    let session = session(5, -1).await?;

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Pending);
    assert_eq!(
        progress.message.as_deref(),
        Some("Anica could not complete the pairing check (HTTP 500).")
    );
    assert_eq!(reload(&session).await?.state, DeviceAuthorizationState::Pending);

    Ok(())
}

#[laravel::test]
async fn slow_down_permanently_raises_the_interval_by_five_seconds(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let _http = client::fake().with("anica.jp/oauth2/token", pending_answer("slow_down"));
    let session = session(5, -1).await?;

    let progress = poll_device(session.id).await.unwrap();

    let stored = reload(&session).await?;
    assert_eq!(stored.polling_interval, 10);
    assert_eq!(stored.next_poll_at, Some(now().plus(10.seconds())));
    assert_eq!(progress.next_poll_at, stored.next_poll_at);

    Ok(())
}

#[laravel::test]
async fn denial_and_provider_expiry_end_the_session(app: Application) -> laravel::Result<()> {
    app.travel_to(now());

    for (error, state) in [
        ("access_denied", DeviceAuthorizationState::Denied),
        ("expired_token", DeviceAuthorizationState::Expired),
        ("invalid_grant", DeviceAuthorizationState::Expired),
    ] {
        let _http = client::fake().with("anica.jp/oauth2/token", pending_answer(error));
        let session = session(5, -1).await?;

        assert_eq!(poll_device(session.id).await.unwrap().state, state);
        assert_eq!(reload(&session).await?.state, state);
    }

    Ok(())
}

#[laravel::test]
async fn a_session_past_its_expiry_expires_without_any_request(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().prevent_stray_requests();
    let session = session(5, -1).await?;
    app.travel(11.minutes());

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Expired);
    assert_eq!(reload(&session).await?.state, DeviceAuthorizationState::Expired);
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn a_session_that_is_gone_reports_itself_expired(_app: Application) {
    let http = client::fake().prevent_stray_requests();

    let progress = poll_device(404).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Expired);
    assert_eq!(
        progress.message.as_deref(),
        Some("The pairing session no longer exists.")
    );
    http.assert_nothing_sent();
}

#[laravel::test]
async fn a_finished_session_is_returned_as_it_is(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().prevent_stray_requests();
    let mut session = session(5, -1).await?;
    laravel::model::update!(session {
        state: DeviceAuthorizationState::Denied
    })
    .await?;

    assert_eq!(
        poll_device(session.id).await.unwrap().state,
        DeviceAuthorizationState::Denied
    );
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn approval_saves_the_account_and_completes_the_session(app: Application) -> laravel::Result<()> {
    let _jobs = laravel::queue::fake();
    app.travel_to(now());
    let _http = client::fake()
        .with("anica.jp/oauth2/token", tokens())
        .with("api.anica.jp/v1/me", json!({ "data": { "id": 42, "username": "ada" } }));
    let session = session(5, -1).await?;

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Completed);
    assert!(!progress.reconnected);
    let connection = progress.connection.unwrap();
    assert_eq!(
        (connection.provider.as_str(), connection.username.as_str()),
        ("anica", "ada")
    );
    assert_eq!(
        Credential::query()
            .filter(Credential::connection_id.eq(connection.id))
            .count()
            .await?,
        1
    );
    assert_eq!(reload(&session).await?.state, DeviceAuthorizationState::Completed);

    Ok(())
}

#[laravel::test]
async fn approving_the_wrong_account_for_a_reconnect_saves_nothing_and_fails_the_session(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let _http = client::fake().with("anica.jp/oauth2/token", tokens()).with(
        "api.anica.jp/v1/me",
        json!({ "data": { "id": 99, "username": "mallory" } }),
    );
    let connection =
        create!(Connection::factory() { provider: "anica", provider_user_id: "42", username: "ada" }).await?;
    let mut session = session(5, -1).await?;
    laravel::model::update!(session {
        connection_id: connection.id
    })
    .await?;

    let progress = poll_device(session.id).await.unwrap();

    assert_eq!(progress.state, DeviceAuthorizationState::Failed);
    assert_eq!(
        progress.message.as_deref(),
        Some("The approval was for a different account (mallory) than the one being reconnected (ada).")
    );
    assert_eq!(reload(&session).await?.state, DeviceAuthorizationState::Failed);
    assert_eq!(Connection::query().count().await?, 1);
    assert_eq!(Credential::query().count().await?, 0);
    assert_eq!(
        Connection::find_or_fail(connection.id).await?.status,
        ConnectionStatus::Connected
    );

    Ok(())
}

#[laravel::test]
async fn two_tabs_polling_at_once_cause_one_request_to_anica(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let http = client::fake().with("anica.jp/oauth2/token", pending_answer("authorization_pending"));
    let session = session(5, -1).await?;

    let (first, second) = task::join!(poll_device(session.id), poll_device(session.id));

    assert_eq!(first.unwrap().state, DeviceAuthorizationState::Pending);
    assert_eq!(second.unwrap().state, DeviceAuthorizationState::Pending);
    http.assert_sent_count(1);

    Ok(())
}

// Cancel

#[laravel::test]
async fn only_a_pending_session_can_be_cancelled(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let waiting = session(5, 5).await?;
    let mut finished = session(5, 5).await?;
    laravel::model::update!(finished {
        state: DeviceAuthorizationState::Completed
    })
    .await?;

    cancel_device(waiting.id).await?;
    cancel_device(finished.id).await?;

    assert!(DeviceAuthorization::find(waiting.id).await?.is_none());
    assert!(DeviceAuthorization::find(finished.id).await?.is_some());

    Ok(())
}
