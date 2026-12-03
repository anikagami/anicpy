mod support;

use app::models::{Connection, Credential, DeviceAuthorization, ProviderConfiguration, User};
use laravel::http::client;
use laravel::model::create;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::{Dates, ToSpan};
use serde_json::json;

const PASSWORD: &str = "Passw0rdOK";
const ACCESS_TOKEN: &str = "tok-access-7f3a91";
const REFRESH_TOKEN: &str = "tok-refresh-2b8c44";
const CLIENT_SECRET: &str = "cs-client-secret-55d1";
const DEVICE_CODE: &str = "dc-device-code-9e02";

async fn administrator() -> laravel::Result<User> {
    create!(User::factory() { name: "Ada", email: "ada@example.com", password: PASSWORD }).await
}

fn set_cookies(response: &TestResponse) -> Vec<String> {
    response
        .headers()
        .get_all("set-cookie")
        .iter()
        .map(|value| value.to_str().unwrap().to_owned())
        .collect()
}

fn cookie<'a>(cookies: &'a [String], name: &str) -> &'a str {
    cookies
        .iter()
        .find(|cookie| cookie.starts_with(&format!("{name}=")))
        .unwrap_or_else(|| panic!("no `{name}` cookie in {cookies:?}"))
}

fn behind_https() -> Application {
    app::testing::configure()
        .with_env("APP_URL", "https://backups.example.com")
        .create()
}

// 2.2 Session, cookies and CSRF

#[laravel::test]
async fn the_session_cookie_is_http_only_lax_and_lives_for_two_hours(app: Application) {
    let cookies = set_cookies(&app.get("/login").await);

    let session = cookie(&cookies, "anicpy_session");
    assert!(session.contains("HttpOnly"), "{session}");
    assert!(session.contains("SameSite=Lax"), "{session}");
    assert!(session.contains("Path=/"), "{session}");
    assert!(session.contains("Max-Age=7200"), "{session}");
    assert!(!session.contains("Secure"), "{session}");

    let xsrf = cookie(&cookies, "XSRF-TOKEN");
    assert!(
        !xsrf.contains("HttpOnly"),
        "the script-readable CSRF cookie is by design: {xsrf}"
    );
}

#[laravel::test(app = behind_https)]
async fn an_https_app_url_makes_the_cookies_secure(app: Application) {
    let cookies = set_cookies(&app.get("/login").await);

    assert!(cookie(&cookies, "anicpy_session").contains("Secure"));
    assert!(cookie(&cookies, "XSRF-TOKEN").contains("Secure"));
}

#[laravel::test]
async fn logging_in_starts_a_new_session_and_logging_out_ends_it(app: Application) -> laravel::Result<()> {
    administrator().await?;
    let guest = app.get("/login").await;
    let before = cookie(&set_cookies(&guest), "anicpy_session").to_owned();

    let signed_in = app
        .post("/login")
        .with_cookies_from(&guest)
        .form([("email", "ada@example.com"), ("password", PASSWORD)])
        .await;
    let after = cookie(&set_cookies(&signed_in), "anicpy_session").to_owned();
    assert_ne!(before.split(';').next(), after.split(';').next());

    app.get("/dashboard").with_cookies_from(&signed_in).await.assert_ok();

    let signed_out = app.post("/logout").with_cookies_from(&signed_in).await;
    signed_out.assert_redirect_to("/");
    app.get("/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_redirect_to("/login");

    Ok(())
}

#[laravel::test]
async fn every_state_changing_route_rejects_a_cross_site_request_without_the_token(
    app: Application,
) -> laravel::Result<()> {
    let user = administrator().await?;
    let connection = support::anica_connection().await?;

    for (method, path) in [
        ("POST", format!("/connections/{}/backups", connection.uuid)),
        ("POST", format!("/connections/{}/disconnection", connection.uuid)),
        ("PATCH", format!("/connections/{}", connection.uuid)),
        ("DELETE", format!("/connections/{}", connection.uuid)),
        ("PUT", "/settings/password".to_owned()),
        ("DELETE", "/settings/data".to_owned()),
        ("DELETE", "/settings/profile".to_owned()),
        ("POST", "/logout".to_owned()),
    ] {
        let request = match method {
            "POST" => app.post(&path),
            "PATCH" => app.patch(&path),
            "PUT" => app.put(&path),
            _ => app.delete(&path),
        };

        request
            .acting_as(&user)
            .header("sec-fetch-site", "cross-site")
            .json(json!({}))
            .await
            .assert_status(419);
    }

    assert!(Connection::find(connection.id).await?.is_some());

    Ok(())
}

// 2.9 Trusted proxies, and the headers every response carries

#[laravel::test]
async fn forwarded_headers_are_ignored_unless_proxies_are_trusted(app: Application) {
    let redirect = app
        .get("/dashboard")
        .header("x-forwarded-host", "evil.example")
        .header("x-forwarded-proto", "https")
        .await;

    redirect.assert_redirect();
    let location = redirect.header("location").unwrap_or_default().to_owned();
    assert!(
        !location.contains("evil.example") && location.starts_with("http://"),
        "{location}"
    );
}

#[laravel::test]
async fn every_response_forbids_framing_and_sniffing(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;

    for response in [
        app.get("/login").await,
        app.get("/dashboard").acting_as(&user).await,
        app.get("/no-such-page").await,
    ] {
        assert_eq!(response.header("x-frame-options"), Some("SAMEORIGIN"));
        assert_eq!(response.header("x-content-type-options"), Some("nosniff"));
    }

    Ok(())
}

// 2.3 / 2.4 Secrets stay out of every page

#[laravel::test]
async fn no_page_carries_a_token_a_client_secret_or_a_device_code(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let connection = create!(Connection::factory() { provider: "anica", username: "ada" }).await?;
    create!(Credential::factory() {
        connection: &connection,
        token: ACCESS_TOKEN,
        refresh_token: REFRESH_TOKEN,
        expires_at: laravel::now().timestamp().plus(60.days()),
    })
    .await?;
    create!(ProviderConfiguration {
        provider: "mal",
        client_id: "client-123",
        client_secret: CLIENT_SECRET,
        callback_url: "http://localhost:8000/oauth/callback",
    })
    .await?;
    let session = create!(DeviceAuthorization::factory() { device_code: DEVICE_CODE }).await?;

    let uuid = connection.uuid;
    for path in [
        "/dashboard".to_owned(),
        "/connections".to_owned(),
        format!("/connections?pairing={}", session.id),
        "/connections/myanimelist".to_owned(),
        "/connections/anilist".to_owned(),
        format!("/anime-list?connection={uuid}"),
        format!("/snapshots?connection={uuid}"),
        format!("/sync-history?connection={uuid}"),
        "/settings/profile".to_owned(),
        "/settings/backups".to_owned(),
        "/settings/logs".to_owned(),
    ] {
        let page = app.get(&path).acting_as(&user).await;
        page.assert_ok();
        let text = page.text();

        for secret in [ACCESS_TOKEN, REFRESH_TOKEN, CLIENT_SECRET, DEVICE_CODE] {
            assert!(!text.contains(secret), "`{secret}` reached the browser on {path}");
        }
    }

    Ok(())
}

#[laravel::test]
async fn a_failed_provider_call_shows_fixed_text_and_not_what_the_provider_said(
    _app: Application,
) -> laravel::Result<()> {
    let _http = client::fake().with(
        "api.anica.jp/*",
        client::response()
            .status(500)
            .json(json!({ "error": "database password is hunter2" })),
    );
    let connection = support::anica_connection().await?;

    app::actions::backups::run_backup(
        &connection,
        app::support::Trigger::Manual,
        app::support::MediaType::Anime,
    )
    .await
    .ok();

    let run = app::models::BackupRun::query().first().await?.unwrap();
    let error = run.error.unwrap_or_default();
    assert_eq!(error, "Anica responded with HTTP 500.");

    Ok(())
}

#[laravel::test]
async fn crawlers_are_told_to_stay_away(app: Application) {
    app.get("/robots.txt").await.assert_ok().assert_see("Disallow: /");
}
