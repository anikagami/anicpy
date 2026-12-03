use std::collections::HashMap;

use app::actions::pairing::{
    PastedReturn, abandon, awaiting, complete_pasted, parse_pasted_address, start_authorization,
};
use app::models::{Connection, Credential, ProviderConfiguration};
use app::support::Provider;
use laravel::http::client;
use laravel::model::create;
use laravel::prelude::*;
use laravel::session::Session;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};

const STATE: &str = "s2tAtEs2tAtEs2tAtEs2tAtEs2tAtEs2tAtEs2tA";
const OTHER_STATE: &str = "0therStat3Sta1eStat3Sta1eStat3Sta1eStat3";

const NOT_VALID: &str = "This authorization is not valid any more. Add the account again.";

// Routes standing in for the pairing screens of 12.2, which start a pairing and take a pasted address.

#[laravel::query]
struct Begin {
    connection: Option<i64>,
}

#[laravel::input]
#[validate(anyone)]
struct Paste {
    address: Option<String>,
}

async fn begin(
    Params(identifier): Params<String>,
    session: Session,
    Query(options): Query<Begin>,
) -> laravel::Result<Redirect> {
    let reconnecting = match options.connection {
        Some(id) => Connection::find(id).await?,
        None => None,
    };
    let provider = Provider::from_identifier(&identifier).unwrap();

    let started = start_authorization(&session, provider, reconnecting.as_ref())
        .await
        .map_err(|error| laravel::abort_with(422, error.to_string()))?;

    Ok(Redirect::to(started.url))
}

async fn paste(session: Session, Valid(paste): Valid<Paste>) -> laravel::Result<Json<Value>> {
    let address = paste.address.unwrap_or_default();

    Ok(Json(match complete_pasted(&session, &address).await {
        Some(outcome) => json!({ "message": outcome.message, "completed": outcome.connection.is_some() }),
        None => Value::Null,
    }))
}

async fn waiting(session: Session) -> Json<Value> {
    Json(json!(
        awaiting(&session).map(|waiting| (waiting.provider.identifier(), waiting.connection_id))
    ))
}

async fn forget(session: Session) -> &'static str {
    abandon(&session);

    "ok"
}

fn application() -> Application {
    app::testing::configure()
        .with_env("ACCOUNT", "off")
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/test/pairings/{provider}", begin);
                route.post("/test/paste", paste);
                route.get("/test/awaiting", waiting);
                route.post("/test/abandon", forget);
            });
        })
        .create()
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

fn pending(state: &str, provider: &str, connection: Option<i64>) -> Value {
    json!({ "oauth": { "pending": { state: {
        "provider": provider,
        "code_verifier": "the-verifier",
        "connection": connection,
        "started_at": laravel::now().timestamp().as_second(),
    } } } })
}

fn mal_fakes() -> client::HttpFake {
    client::fake()
        .with(
            "myanimelist.net/v1/oauth2/token",
            json!({ "token_type": "Bearer", "access_token": "mal-access", "refresh_token": "mal-refresh", "expires_in": 3600 }),
        )
        .with("api.myanimelist.net/v2/users/@me", json!({ "id": 7, "name": "demo" }))
}

fn anilist_fakes() -> client::HttpFake {
    client::fake()
        .with(
            "anilist.co/api/v2/oauth/token",
            json!({ "token_type": "Bearer", "access_token": "al-access", "expires_in": 3600 }),
        )
        .with(
            "graphql.anilist.co*",
            json!({ "data": { "Viewer": { "id": 11, "name": "alice" } } }),
        )
}

// 8.6 Start

#[laravel::test(app = application)]
async fn starting_redirects_to_the_provider_and_remembers_one_pairing(app: Application) -> laravel::Result<()> {
    save_app("mal", Some("secret")).await?;
    save_app("anilist", Some("secret")).await?;

    let first = app.post("/test/pairings/mal").await;
    let first_state = first
        .header("location")
        .unwrap()
        .split("state=")
        .nth(1)
        .unwrap()
        .split('&')
        .next()
        .unwrap()
        .to_owned();
    first.assert_redirect();

    let second = app.post("/test/pairings/anilist").with_cookies_from(&first).await;
    let location = second.header("location").unwrap().to_owned();
    assert!(location.starts_with("https://anilist.co/api/v2/oauth/authorize?"));
    let state = location
        .split("state=")
        .nth(1)
        .unwrap()
        .split('&')
        .next()
        .unwrap()
        .to_owned();

    assert_eq!(state.len(), 40);
    assert!(state.bytes().all(|byte| byte.is_ascii_alphanumeric()));
    assert_ne!(state, first_state);

    // Starting another replaces the first: only the newest state is awaited.
    second.assert_session_where("oauth.pending", |pending: HashMap<String, Value>| {
        pending.len() == 1
            && pending.get(&state).is_some_and(|entry| {
                entry["provider"] == "anilist"
                    && entry["code_verifier"]
                        .as_str()
                        .is_some_and(|verifier| verifier.len() == 64)
                    && entry["connection"].is_null()
            })
    });

    Ok(())
}

#[laravel::test(app = application)]
async fn the_myanimelist_challenge_is_the_stored_verifier(app: Application) -> laravel::Result<()> {
    save_app("mal", None).await?;

    let response = app.post("/test/pairings/mal").await;

    let location = response.header("location").unwrap().to_owned();
    response.assert_session_where("oauth.pending", move |pending: HashMap<String, Value>| {
        let verifier = pending.values().next().unwrap()["code_verifier"]
            .as_str()
            .unwrap()
            .to_owned();

        location.contains(&format!("code_challenge={verifier}")) && location.contains("code_challenge_method=plain")
    });

    Ok(())
}

#[laravel::test(app = application)]
async fn starting_is_refused_without_an_app_for_anica_and_for_foreign_connections(
    app: Application,
) -> laravel::Result<()> {
    app.post("/test/pairings/mal")
        .await
        .assert_status(422)
        .assert_session_missing("oauth.pending");
    app.post("/test/pairings/anica").await.assert_status(422);

    save_app("anilist", Some("secret")).await?;
    let foreign = create!(Connection::factory() { provider: "mal" }).await?;
    app.post(format!("/test/pairings/anilist?connection={}", foreign.id))
        .await
        .assert_status(422)
        .assert_session_missing("oauth.pending");

    Ok(())
}

// Callback

#[laravel::test(app = application)]
async fn a_valid_return_connects_the_account_and_tells_the_page(app: Application) -> laravel::Result<()> {
    let jobs = laravel::queue::fake();
    save_app("anilist", Some("secret")).await?;
    let http = anilist_fakes();

    let response = app
        .get(format!("/oauth/anilist/callback?code=the-code&state={STATE}"))
        .with_session(pending(STATE, "anilist", None))
        .await;

    response
        .assert_redirect_to("/connections")
        .assert_session_missing("oauth.pending");
    http.assert_sent(|request| {
        request.url().contains("oauth/token") && request.json::<Value>().unwrap()["code"] == "the-code"
    });

    let connection = Connection::query().first().await?.unwrap();
    assert_eq!(
        (
            connection.provider.as_str(),
            connection.provider_user_id.as_str(),
            connection.username.as_str()
        ),
        ("anilist", "11", "alice")
    );
    assert_eq!(Credential::query().count().await?, 1);
    assert_eq!(connection.lists_chosen_at, None);
    jobs.assert_nothing_pushed();

    app.get("/connections")
        .with_cookies_from(&response)
        .await
        .assert_inertia()
        .component("Connections/Index")
        .flash("pairingNotice", "Connected the AniList account alice.")
        .first("accounts", |row| row.equals("needsListChoice", true).etc());

    Ok(())
}

#[laravel::test(app = application)]
async fn a_valid_myanimelist_return_sends_the_stored_verifier(app: Application) -> laravel::Result<()> {
    let _jobs = laravel::queue::fake();
    save_app("mal", None).await?;
    let http = mal_fakes();

    app.get(format!("/oauth/mal/callback?code=the-code&state={STATE}"))
        .with_session(pending(STATE, "mal", None))
        .await
        .assert_redirect_to("/connections");

    http.assert_sent(|request| request.data()["code_verifier"] == "the-verifier");
    assert_eq!(Connection::query().first().await?.unwrap().username, "demo");

    Ok(())
}

#[laravel::test(app = application)]
async fn a_reconnect_for_the_same_account_keeps_the_connection(app: Application) -> laravel::Result<()> {
    let _jobs = laravel::queue::fake();
    save_app("mal", None).await?;
    let _http = mal_fakes();
    let existing = create!(Connection::factory() { provider: "mal", provider_user_id: "7", username: "demo" }).await?;

    let response = app
        .get(format!("/oauth/mal/callback?code=c&state={STATE}"))
        .with_session(pending(STATE, "mal", Some(existing.id)))
        .await;

    assert_eq!(Connection::query().count().await?, 1);
    app.get("/connections")
        .with_cookies_from(&response)
        .await
        .assert_inertia()
        .flash("pairingNotice", "Reconnected the MyAnimeList account demo.");

    Ok(())
}

#[laravel::test(app = application)]
async fn the_wrong_account_for_a_reconnect_saves_nothing(app: Application) -> laravel::Result<()> {
    save_app("mal", None).await?;
    let _http = mal_fakes();
    let existing =
        create!(Connection::factory() { provider: "mal", provider_user_id: "99", username: "someone" }).await?;

    let response = app
        .get(format!("/oauth/mal/callback?code=c&state={STATE}"))
        .with_session(pending(STATE, "mal", Some(existing.id)))
        .await;

    app.get("/connections").with_cookies_from(&response).await.assert_inertia().flash(
        "pairingError",
        "The approval was for a different account (demo) than the one being reconnected (someone). Reconnect the account again.",
    );
    assert_eq!(Credential::query().count().await?, 0);

    Ok(())
}

#[laravel::test(app = application)]
async fn a_state_that_was_already_used_makes_no_request(app: Application) -> laravel::Result<()> {
    let _jobs = laravel::queue::fake();
    save_app("anilist", Some("secret")).await?;
    let http = anilist_fakes();
    let uri = format!("/oauth/anilist/callback?code=c&state={STATE}");

    let first = app.get(&uri).with_session(pending(STATE, "anilist", None)).await;
    http.assert_sent_count(2);

    let second = app.get(&uri).with_cookies_from(&first).await;
    http.assert_sent_count(2);

    app.get("/connections")
        .with_cookies_from(&second)
        .await
        .assert_inertia()
        .flash("pairingError", NOT_VALID);
    assert_eq!(Connection::query().count().await?, 1);

    Ok(())
}

#[laravel::test(app = application)]
async fn a_foreign_or_malformed_state_makes_no_request(app: Application) -> laravel::Result<()> {
    save_app("anilist", Some("secret")).await?;
    let http = anilist_fakes().prevent_stray_requests();

    for state in [OTHER_STATE, "short", ""] {
        let response = app
            .get(format!("/oauth/anilist/callback?code=c&state={state}"))
            .with_session(pending(STATE, "anilist", None))
            .await;

        // A state of the wrong shape or one never issued leaves the awaited pairing alone.
        response.assert_session_present("oauth.pending");
        app.get("/connections")
            .with_cookies_from(&response)
            .await
            .assert_inertia()
            .flash("pairingError", NOT_VALID);
    }

    app.get("/oauth/anilist/callback?code=c")
        .await
        .assert_redirect_to("/connections");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test(app = application)]
async fn a_state_issued_for_another_provider_is_consumed_without_contacting_anyone(
    app: Application,
) -> laravel::Result<()> {
    save_app("anilist", Some("secret")).await?;
    let http = client::fake().prevent_stray_requests();

    let response = app
        .get(format!("/oauth/anilist/callback?code=c&state={STATE}"))
        .with_session(pending(STATE, "mal", None))
        .await;

    response.assert_session_missing("oauth.pending");
    app.get("/connections")
        .with_cookies_from(&response)
        .await
        .assert_inertia()
        .flash("pairingError", NOT_VALID);
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test(app = application)]
async fn a_provider_error_is_explained_with_a_safe_code(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();

    let cases = [
        (
            "error=access_denied",
            "The connection was denied in AniList. Add the account again.",
        ),
        (
            "error=server_error",
            "AniList refused the connection (server_error). Add the account again.",
        ),
        (
            "error=%3Cscript%3E",
            "AniList refused the connection (unknown_error). Add the account again.",
        ),
        (
            "code=",
            "AniList did not send an authorization code. Add the account again.",
        ),
    ];

    for (query, message) in cases {
        let response = app
            .get(format!("/oauth/anilist/callback?{query}&state={STATE}"))
            .with_session(pending(STATE, "anilist", None))
            .await;

        app.get("/connections")
            .with_cookies_from(&response)
            .await
            .assert_inertia()
            .flash("pairingError", message);
    }

    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test(app = application)]
async fn a_refused_code_is_reported_with_the_retry_hint(app: Application) -> laravel::Result<()> {
    save_app("anilist", Some("secret")).await?;
    let _http = client::fake().with(
        "anilist.co/api/v2/oauth/token",
        client::response()
            .status(400)
            .json(json!({ "error": "invalid_request" })),
    );

    let response = app
        .get(format!("/oauth/anilist/callback?code=c&state={STATE}"))
        .with_session(pending(STATE, "anilist", None))
        .await;

    app.get("/connections")
        .with_cookies_from(&response)
        .await
        .assert_inertia()
        .flash(
            "pairingError",
            "AniList refused the authorization code (invalid_request). Add the account again.",
        );

    Ok(())
}

#[laravel::test(app = application)]
async fn a_connection_that_was_removed_meanwhile_is_reported(app: Application) -> laravel::Result<()> {
    let response = app
        .get(format!("/oauth/anilist/callback?code=c&state={STATE}"))
        .with_session(pending(STATE, "anilist", Some(12345)))
        .await;

    app.get("/connections")
        .with_cookies_from(&response)
        .await
        .assert_inertia()
        .flash("pairingError", "That connection no longer exists.");

    Ok(())
}

#[laravel::test(app = application)]
async fn only_the_two_code_providers_have_a_callback(app: Application) {
    app.get("/oauth/anica/callback?code=c&state=s").await.assert_not_found();
    app.get("/oauth/kitsu/callback?code=c&state=s").await.assert_not_found();
}

// Pasted address

fn pasted(text: &str) -> Option<PastedReturn> {
    parse_pasted_address(text)
}

#[test]
fn only_the_query_of_a_pasted_address_is_read() {
    let returned = pasted(&format!(
        "http://elsewhere:9999/anything?code=abc%20d&state={STATE}#fragment"
    ))
    .unwrap();

    assert_eq!(returned.state, STATE);
    assert_eq!(returned.code.as_deref(), Some("abc d"));
    assert_eq!(returned.error, None);

    let denied = pasted(&format!("localhost/?error=access_denied&state={STATE}")).unwrap();
    assert_eq!(denied.error.as_deref(), Some("access_denied"));
}

#[test]
fn text_that_is_not_a_return_is_not_one() {
    for text in [
        "".to_owned(),
        "no question mark".to_owned(),
        format!("https://myanimelist.net/v1/oauth2/authorize?response_type=code&client_id=x&state={STATE}"),
        "http://localhost/cb?code=abc".to_owned(),
        "http://localhost/cb?code=&state=".to_owned(),
        format!("http://localhost/cb?code=abc&state={STATE}&state={OTHER_STATE}"),
        format!("http://localhost/cb?code=a&code=b&state={STATE}"),
        format!("http://localhost/cb?code=%ZZ&state={STATE}"),
    ] {
        assert_eq!(pasted(&text), None, "{text}");
    }
}

#[laravel::test(app = application)]
async fn a_pasted_address_completes_the_pairing_it_belongs_to(app: Application) -> laravel::Result<()> {
    let _jobs = laravel::queue::fake();
    save_app("mal", None).await?;
    let http = mal_fakes();
    let address = format!("http://other-host/whatever?code=the-code&state={STATE}");

    let response = app
        .post("/test/paste")
        .form([("address", address.as_str())])
        .with_session(pending(STATE, "mal", None))
        .await;

    response
        .assert_ok()
        .assert_json(json!({ "message": "Connected the MyAnimeList account demo.", "completed": true }));
    http.assert_sent(|request| {
        request.url().contains("oauth2/token")
            && request.data()["redirect_uri"] == "http://localhost:8000/oauth/callback"
    });

    Ok(())
}

#[laravel::test(app = application)]
async fn pasting_something_else_touches_nothing(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let provider_page = format!("https://anilist.co/api/v2/oauth/authorize?client_id=1&state={STATE}");

    let response = app
        .post("/test/paste")
        .form([("address", provider_page.as_str())])
        .with_session(pending(STATE, "anilist", None))
        .await;

    response
        .assert_ok()
        .assert_json(Value::Null)
        .assert_session_present("oauth.pending");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test(app = application)]
async fn a_pasted_state_nobody_issued_is_refused(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let address = format!("http://localhost/cb?code=c&state={OTHER_STATE}");

    app.post("/test/paste")
        .form([("address", address.as_str())])
        .with_session(pending(STATE, "anilist", None))
        .await
        .assert_json(json!({ "message": NOT_VALID, "completed": false }));
    http.assert_nothing_sent();

    Ok(())
}

// Awaiting and abandoning

#[laravel::test(app = application)]
async fn a_pairing_is_awaited_for_fifteen_minutes_or_until_abandoned(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>()?);
    let session = pending(STATE, "mal", Some(5));

    app.get("/test/awaiting").await.assert_json(Value::Null);
    app.get("/test/awaiting")
        .with_session(session.clone())
        .await
        .assert_json(json!(["mal", 5]));

    app.travel(14.minutes());
    app.get("/test/awaiting")
        .with_session(session.clone())
        .await
        .assert_json(json!(["mal", 5]));

    app.travel(2.minutes());
    app.get("/test/awaiting")
        .with_session(session.clone())
        .await
        .assert_json(Value::Null);

    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>()?);
    let response = app.post("/test/abandon").with_session(session).await;
    response.assert_session_missing("oauth.pending");

    Ok(())
}
