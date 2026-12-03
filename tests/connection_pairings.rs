mod support;

use std::collections::HashMap;

use app::models::{Connection, Credential, DeviceAuthorization, ProviderConfiguration};
use app::support::ConnectionStatus;
use laravel::http::client;
use laravel::model::create;
use laravel::queue;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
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

fn anica_account() -> Value {
    json!({ "data": { "id": 42, "username": "ada" } })
}

fn error(error: &str) -> client::FakeResponse {
    client::response().status(400).json(json!({ "error": error }))
}

fn start(provider: &str) -> Value {
    json!({ "provider": provider })
}

async fn save_app(provider: &str, secret: Option<&str>) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: provider,
        client_id: "client-123",
        client_secret: secret.map(str::to_owned),
        callback_url: "http://localhost:8000/oauth/callback",
    })
    .await?;

    Ok(())
}

// 12.2 Starting a pairing

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_unknown_provider_cannot_be_added(app: Application) {
    app.post("/connections/pairings")
        .json(start("netflix"))
        .follow_redirects()
        .await
        .assert_inertia()
        .component("Connections/Index")
        .flash("pairingError", "That provider cannot be added.");
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn starting_anica_shows_the_code_on_the_connections_page(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let _http = client::fake().with("anica.jp/oauth2/device/code", grant());

    let response = app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query().first().await?.unwrap();
    response.assert_redirect_to(format!("/connections?pairing={}", session.id));

    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .scope("pairing", |pairing| {
            pairing
                .equals("id", session.id)
                .equals("state", "pending")
                .equals("userCode", "ABCD1234")
                .equals("verificationUri", "https://anica.jp/oauth2/device")
                .equals(
                    "verificationUriComplete",
                    "https://anica.jp/oauth2/device?user_code=ABCD1234",
                )
                .equals("expiresAt", "2026-12-02T10:10:00Z")
                .equals("interval", 5)
                .equals("reconnecting", json!(null))
                .equals("message", json!(null))
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn anica_that_cannot_be_reached_is_reported_without_a_session(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "anica.jp/oauth2/device/code",
        client::response().status(500).json(json!({})),
    );

    app.post("/connections/pairings")
        .json(start("anica"))
        .follow_redirects()
        .await
        .assert_inertia()
        .has_flash("pairingError");

    assert_eq!(DeviceAuthorization::query().count().await?, 0);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_check_after_another_request_approved_still_names_the_account(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let _queue = queue::fake();
    let _http = client::fake()
        .with("anica.jp/oauth2/device/code", grant())
        .with("anica.jp/oauth2/token", tokens())
        .with("api.anica.jp/v1/me", anica_account());

    app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query().first().await?.unwrap();
    let url = format!("/connections?pairing={}", session.id);

    // The page's other poll asks only for the accounts, so its response never carries the pairing it approved.
    app.travel(6.seconds());
    app.get(&url).await;

    app.get(&url)
        .await
        .assert_inertia()
        .equals("pairing.state", "completed")
        .equals("pairing.message", "Connected the Anica account ada.");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_anica_flow_completes_end_to_end(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let _queue = queue::fake();
    let _http = client::fake()
        .with("anica.jp/oauth2/device/code", grant())
        .with("anica.jp/oauth2/token", tokens())
        .with("api.anica.jp/v1/me", anica_account());

    app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query().first().await?.unwrap();
    let url = format!("/connections?pairing={}", session.id);

    // Too early: the server will not ask Anica yet, and says so by staying pending.
    app.get(&url).await.assert_inertia().equals("pairing.state", "pending");

    app.travel(6.seconds());
    let page = app.get(&url).await.assert_inertia();
    page.equals("pairing.state", "completed")
        .equals("pairing.message", "Connected the Anica account ada.")
        .equals("pairing.userCode", json!(null));

    let connection = Connection::query().first().await?.unwrap();
    assert_eq!(
        (connection.provider.as_str(), connection.username.as_str()),
        ("anica", "ada")
    );
    assert!(
        Credential::query()
            .filter(Credential::connection_id.eq(connection.id))
            .first()
            .await?
            .is_some()
    );

    app.get("/connections").await.assert_inertia().has_count("accounts", 1);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn denial_expiry_and_a_different_account_each_end_with_their_message(app: Application) -> laravel::Result<()> {
    app.travel_to(now());

    let _http = client::fake()
        .with("anica.jp/oauth2/device/code", grant())
        .with("anica.jp/oauth2/token", error("access_denied"));
    app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query().first().await?.unwrap();
    app.travel(6.seconds());
    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .equals("pairing.state", "denied")
        .equals(
            "pairing.message",
            "The connection was denied in Anica. Add the account again.",
        );

    // The code ran out before anyone approved it.
    let _http = client::fake().with("anica.jp/oauth2/device/code", grant());
    app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query()
        .latest(DeviceAuthorization::id)
        .first()
        .await?
        .unwrap();
    app.travel(11.minutes());
    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .equals("pairing.state", "expired")
        .equals(
            "pairing.message",
            "The code expired before it was approved. Add the account again.",
        );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn reconnecting_names_the_account_and_refuses_a_different_one(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = support::anica_connection().await?;
    let _http = client::fake()
        .with("anica.jp/oauth2/device/code", grant())
        .with("anica.jp/oauth2/token", tokens())
        .with(
            "api.anica.jp/v1/me",
            json!({ "data": { "id": 99, "username": "someone-else" } }),
        );

    app.post("/connections/pairings")
        .json(json!({ "provider": "anica", "connection": connection.uuid.to_string() }))
        .await;
    let session = DeviceAuthorization::query().first().await?.unwrap();
    assert_eq!(session.connection_id, Some(connection.id));

    app.travel(6.seconds());
    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .equals("pairing.state", "failed")
        .equals("pairing.reconnecting", "ada")
        .satisfies("pairing.message", |message: String| {
            message.contains("different account") && message.ends_with("Reconnect the account again.")
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn cancelling_discards_a_waiting_code(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("anica.jp/oauth2/device/code", grant());
    app.post("/connections/pairings").json(start("anica")).await;
    let session = DeviceAuthorization::query().first().await?.unwrap();

    app.delete(format!("/connections/pairings/{}", session.id))
        .await
        .assert_redirect_to("/connections");

    assert!(DeviceAuthorization::find(session.id).await?.is_none());
    app.get(format!("/connections?pairing={}", session.id))
        .await
        .assert_inertia()
        .equals("pairing.state", "expired")
        .equals("pairing.message", "The pairing session no longer exists.");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn reconnecting_a_vanished_connection_is_reported(app: Application) {
    app.post("/connections/pairings")
        .json(json!({ "provider": "anica", "connection": "0197a2c4-0000-7000-8000-000000000000" }))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("pairingError", "That connection no longer exists.");
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_provider_without_a_saved_app_goes_to_its_setup_page(app: Application) -> laravel::Result<()> {
    app.post("/connections/pairings")
        .json(start("myanimelist"))
        .await
        .assert_redirect_to("/connections/myanimelist");
    app.post("/connections/pairings")
        .json(start("anilist"))
        .await
        .assert_redirect_to("/connections/anilist");

    // AniList also needs a secret before it counts as saved.
    save_app("anilist", None).await?;
    app.post("/connections/pairings")
        .json(start("anilist"))
        .await
        .assert_redirect_to("/connections/anilist");

    let connection = create!(Connection::factory() { provider: "mal", username: "zed" }).await?;
    app.post("/connections/pairings")
        .json(json!({ "provider": "myanimelist", "connection": connection.uuid.to_string() }))
        .await
        .assert_redirect_to(format!("/connections/myanimelist?connection={}", connection.uuid));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_provider_with_a_saved_app_sends_the_browser_to_the_provider(app: Application) -> laravel::Result<()> {
    save_app("mal", None).await?;

    let response = app.post("/connections/pairings").json(start("myanimelist")).await;

    let location = response
        .header("x-inertia-location")
        .or_else(|| response.header("location"))
        .unwrap()
        .to_owned();
    assert!(
        location.starts_with("https://myanimelist.net/v1/oauth2/authorize?"),
        "{location}"
    );
    response.assert_session_where("oauth.pending", |pending: HashMap<String, Value>| pending.len() == 1);

    Ok(())
}

// 12.2 The paste-address form

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_started_authorization_is_awaited_and_can_be_abandoned(app: Application) -> laravel::Result<()> {
    save_app("mal", None).await?;
    let started = app.post("/connections/pairings").json(start("myanimelist")).await;

    app.get("/connections")
        .with_cookies_from(&started)
        .await
        .assert_inertia()
        .equals(
            "awaiting",
            json!({ "provider": "myanimelist", "providerName": "MyAnimeList", "reconnecting": null }),
        );

    app.delete("/connections/pending-pairing")
        .with_cookies_from(&started)
        .await
        .assert_redirect_to("/connections");
    let after = app
        .delete("/connections/pending-pairing")
        .with_cookies_from(&started)
        .await;

    app.get("/connections")
        .with_cookies_from(&after)
        .await
        .assert_inertia()
        .equals("awaiting", json!(null));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_unusable_paste_is_refused_so_it_can_be_pasted_again(app: Application) -> laravel::Result<()> {
    save_app("mal", None).await?;
    let started = app.post("/connections/pairings").json(start("myanimelist")).await;

    app.post("/connections/pending-pairing")
        .with_cookies_from(&started)
        .json(json!({ "address": "https://myanimelist.net/v1/oauth2/authorize?state=abc" }))
        .await
        .assert_invalid_messages(&[(
            "address",
            "That is not the address the provider sent you back to. After approving, copy the whole address from the browser and paste it again.",
        )]);
    app.post("/connections/pending-pairing")
        .json(json!({ "address": "" }))
        .await
        .assert_invalid(&["address"]);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_pasted_address_with_an_unknown_state_ends_as_not_valid(app: Application) {
    app.post("/connections/pending-pairing")
        .json(json!({ "address": "http://localhost/oauth/mal/callback?code=abc&state=nope" }))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "pairingError",
            "This authorization is not valid any more. Add the account again.",
        );
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_pasted_address_finishes_the_pairing(app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    let _http = client::fake()
        .with(
            "myanimelist.net/v1/oauth2/token",
            json!({ "token_type": "Bearer", "access_token": "mal-access", "refresh_token": "mal-refresh", "expires_in": 3600 }),
        )
        .with("api.myanimelist.net/v2/users/@me", json!({ "id": 7, "name": "demo" }));
    save_app("mal", None).await?;

    let started = app.post("/connections/pairings").json(start("myanimelist")).await;
    let location = started
        .header("x-inertia-location")
        .or_else(|| started.header("location"))
        .unwrap()
        .to_owned();
    let state = location
        .split("state=")
        .nth(1)
        .unwrap()
        .split('&')
        .next()
        .unwrap()
        .to_owned();

    app.post("/connections/pending-pairing")
        .with_cookies_from(&started)
        .json(json!({ "address": format!("http://localhost:8000/oauth/mal/callback?code=the-code&state={state}") }))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("pairingNotice", "Connected the MyAnimeList account demo.")
        .equals("accounts.0.username", "demo")
        .equals("accounts.0.status", "connected");

    let connection = Connection::query().first().await?.unwrap();
    assert_eq!(connection.status, ConnectionStatus::Connected);

    Ok(())
}
