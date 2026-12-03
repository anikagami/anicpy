use app::services::providers::ProviderCredentials;
use app::services::providers::anica_oauth::{self, PollOutcome};
use app::support::ProviderError;
use laravel::Application;
use laravel::http::client;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};

const CLIENT_ID: &str = "1e74e468-586c-4634-af6a-5aaf2d85c825";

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
    json!({
        "token_type": "Bearer",
        "access_token": "new-access",
        "refresh_token": "new-refresh",
        "expires_in": 3600,
        "scope": "account:read anicpy:status",
    })
}

fn current() -> ProviderCredentials {
    ProviderCredentials {
        token: "old-access".to_owned(),
        refresh_token: Some("old-refresh".to_owned()),
        expires_at: Some(laravel::now().timestamp().plus(60.seconds())),
        scopes: vec!["account:read".to_owned()],
        metadata: json!({ "kept": true }),
    }
}

fn message(error: ProviderError) -> String {
    error.to_string()
}

fn application_with_closed_issuer() -> Application {
    app::testing::configure()
        .with_env("ANICA_ISSUER_URL", "http://127.0.0.1:1")
        .create()
}

// 8.2 Anica device OAuth

#[laravel::test]
async fn the_device_request_posts_the_client_id_and_the_three_scopes_and_nothing_else(_app: Application) {
    let http = client::fake().with("anica.jp/oauth2/device/code", grant());

    let grant = anica_oauth::request_device_grant().await.unwrap();

    assert_eq!(grant.user_code, "ABCD1234");
    assert_eq!((grant.expires_in, grant.interval), (600, 5));
    http.assert_sent_count(1);
    http.assert_sent(|request| {
        request.data() == json!({ "client_id": CLIENT_ID, "scope": "public:read account:read anicpy:status" })
            && request.header("content-type") == Some("application/x-www-form-urlencoded")
            && request.has_header("accept", "application/json")
            && request.header("authorization").is_none()
    });
}

#[laravel::test]
async fn a_refused_device_request_shows_only_a_safe_error_code(_app: Application) {
    let _http = client::fake().with(
        "anica.jp/oauth2/device/code",
        client::response()
            .status(400)
            .json(json!({ "error": "invalid_client" })),
    );
    assert_eq!(
        message(anica_oauth::request_device_grant().await.unwrap_err()),
        "Anica refused the device authorization request (invalid_client)."
    );

    let _http = client::fake().with(
        "anica.jp/oauth2/device/code",
        client::response()
            .status(500)
            .json(json!({ "error": "<script>alert(1)</script>" })),
    );
    assert_eq!(
        message(anica_oauth::request_device_grant().await.unwrap_err()),
        "Anica refused the device authorization request (HTTP 500)."
    );
}

#[laravel::test]
async fn an_unreachable_issuer_is_reported_as_such(_app: Application) {
    let _http = client::fake().with("anica.jp/*", client::failed_connection());

    assert_eq!(
        message(anica_oauth::request_device_grant().await.unwrap_err()),
        "Anica could not be reached."
    );
}

#[laravel::test]
async fn an_incomplete_device_authorization_is_refused(_app: Application) {
    let breaks: [fn(&mut Value); 6] = [
        |grant| _ = grant.as_object_mut().unwrap().remove("device_code"),
        |grant| grant["user_code"] = json!("  "),
        |grant| grant["verification_uri"] = json!(7),
        |grant| grant["expires_in"] = json!(0),
        |grant| grant["interval"] = json!("5"),
        |grant| grant["verification_uri_complete"] = json!(""),
    ];

    for broken in breaks {
        let mut body = grant();
        broken(&mut body);
        let _http = client::fake().with("anica.jp/oauth2/device/code", body);

        assert_eq!(
            message(anica_oauth::request_device_grant().await.unwrap_err()),
            "Anica returned an incomplete device authorization."
        );
    }
}

#[laravel::test]
async fn the_complete_link_is_optional(_app: Application) {
    let mut body = grant();
    body["verification_uri_complete"] = Value::Null;
    let _http = client::fake().with("anica.jp/oauth2/device/code", body);

    let grant = anica_oauth::request_device_grant().await.unwrap();

    assert_eq!(grant.verification_uri_complete, None);
}

#[laravel::test]
async fn a_link_that_is_not_a_web_address_is_refused(_app: Application) {
    for field in ["verification_uri", "verification_uri_complete"] {
        let mut body = grant();
        body[field] = json!("javascript:alert(1)");
        let _http = client::fake().with("anica.jp/oauth2/device/code", body);

        assert_eq!(
            message(anica_oauth::request_device_grant().await.unwrap_err()),
            "The provider returned a verification link that is not a web address."
        );
    }

    let mut body = grant();
    body["verification_uri"] = json!("HTTPS://anica.jp/oauth2/device");
    let _http = client::fake().with("anica.jp/oauth2/device/code", body);
    assert!(anica_oauth::request_device_grant().await.is_ok());
}

#[laravel::test]
async fn a_poll_posts_the_device_code_grant_without_any_secret(_app: Application) {
    let http = client::fake().with(
        "anica.jp/oauth2/token",
        client::response()
            .status(400)
            .json(json!({ "error": "authorization_pending" })),
    );

    assert_eq!(
        anica_oauth::poll_device_code("device-secret").await.unwrap(),
        PollOutcome::Pending
    );

    http.assert_sent(|request| {
        request.data()
            == json!({
                "grant_type": "urn:ietf:params:oauth:grant-type:device_code",
                "client_id": CLIENT_ID,
                "device_code": "device-secret",
            })
    });
}

#[laravel::test]
async fn every_poll_outcome_is_read_from_a_400_or_a_401(_app: Application) {
    let outcomes = [
        ("authorization_pending", PollOutcome::Pending),
        ("slow_down", PollOutcome::SlowDown),
        ("access_denied", PollOutcome::Denied),
        ("expired_token", PollOutcome::Expired),
        ("invalid_grant", PollOutcome::Expired),
    ];

    for status in [400, 401] {
        for (code, expected) in &outcomes {
            let _http = client::fake().with(
                "anica.jp/oauth2/token",
                client::response().status(status).json(json!({ "error": code })),
            );

            assert_eq!(&anica_oauth::poll_device_code("code").await.unwrap(), expected);
        }
    }
}

#[laravel::test]
async fn an_unknown_poll_answer_is_an_error_that_leaves_the_session_alone(_app: Application) {
    let cases = [
        (
            client::response().status(400).json(json!({ "error": "server_error" })),
            "server_error",
        ),
        (client::response().status(500).json(json!({})), "HTTP 500"),
        (
            client::response().status(400).json(json!({ "error": "Bad Code!" })),
            "HTTP 400",
        ),
        (
            client::response()
                .status(403)
                .json(json!({ "error": "authorization_pending" })),
            "authorization_pending",
        ),
    ];

    for (response, label) in cases {
        let _http = client::fake().with("anica.jp/oauth2/token", response);

        assert_eq!(
            message(anica_oauth::poll_device_code("code").await.unwrap_err()),
            format!("Anica could not complete the pairing check ({label}).")
        );
    }
}

#[laravel::test]
async fn an_approval_becomes_credentials_with_the_granted_scopes(app: Application) {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>().unwrap());
    let _http = client::fake().with("anica.jp/oauth2/token", tokens());

    let PollOutcome::Approved(credentials) = anica_oauth::poll_device_code("code").await.unwrap() else {
        panic!("approved");
    };

    assert_eq!(credentials.token, "new-access");
    assert_eq!(credentials.refresh_token.as_deref(), Some("new-refresh"));
    assert_eq!(credentials.expires_at, Some("2026-12-02T11:00:00Z".parse().unwrap()));
    assert_eq!(credentials.scopes, ["account:read", "anicpy:status"]);
    assert_eq!(credentials.metadata, Value::Null);
}

#[laravel::test]
async fn an_approval_without_a_scope_gets_the_requested_set(_app: Application) {
    let mut body = tokens();
    body.as_object_mut().unwrap().remove("scope");
    let _http = client::fake().with("anica.jp/oauth2/token", body);

    let PollOutcome::Approved(credentials) = anica_oauth::poll_device_code("code").await.unwrap() else {
        panic!("approved");
    };

    assert_eq!(credentials.scopes, ["public:read", "account:read", "anicpy:status"]);
}

#[laravel::test]
async fn a_token_response_must_meet_the_contract(_app: Application) {
    let breaks: [fn(&mut Value); 6] = [
        |body| body["token_type"] = json!("mac"),
        |body| body["access_token"] = json!(" "),
        |body| body["refresh_token"] = json!(null),
        |body| body["expires_in"] = json!(0),
        |body| body["expires_in"] = json!("3600"),
        |body| _ = body.as_object_mut().unwrap().remove("token_type"),
    ];

    for broken in breaks {
        let mut body = tokens();
        broken(&mut body);
        let _http = client::fake().with("anica.jp/oauth2/token", body);

        assert_eq!(
            message(anica_oauth::poll_device_code("code").await.unwrap_err()),
            "Anica returned an incomplete token response."
        );
    }

    let mut body = tokens();
    body["token_type"] = json!("BEARER");
    let _http = client::fake().with("anica.jp/oauth2/token", body);
    assert!(matches!(
        anica_oauth::poll_device_code("code").await,
        Ok(PollOutcome::Approved(_))
    ));
}

// Renewal (credential lifecycle, Anica §8)

#[laravel::test]
async fn a_refresh_posts_the_refresh_token_and_keeps_the_metadata(app: Application) {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>().unwrap());
    let http = client::fake().with("anica.jp/oauth2/token", tokens());

    let renewed = anica_oauth::refresh(&current()).await.unwrap();

    http.assert_sent_count(1);
    http.assert_sent(|request| {
        request.data()
            == json!({ "grant_type": "refresh_token", "client_id": CLIENT_ID, "refresh_token": "old-refresh" })
    });
    assert_eq!(renewed.refresh_token.as_deref(), Some("new-refresh"));
    assert_eq!(renewed.expires_at, Some("2026-12-02T11:00:00Z".parse().unwrap()));
    assert_eq!(renewed.metadata, json!({ "kept": true }));
}

#[laravel::test]
async fn a_refresh_without_a_scope_keeps_the_stored_scopes(_app: Application) {
    let mut body = tokens();
    body.as_object_mut().unwrap().remove("scope");
    let _http = client::fake().with("anica.jp/oauth2/token", body);

    assert_eq!(anica_oauth::refresh(&current()).await.unwrap().scopes, ["account:read"]);

    let mut stored = current();
    stored.scopes.clear();
    assert_eq!(anica_oauth::refresh(&stored).await.unwrap().scopes, ["account:read"]);
}

#[laravel::test]
async fn a_rejected_refresh_token_requires_reauthorization(_app: Application) {
    for status in [400, 401] {
        let _http = client::fake().with(
            "anica.jp/oauth2/token",
            client::response()
                .status(status)
                .json(json!({ "error": "invalid_grant" })),
        );

        let error = anica_oauth::refresh(&current()).await.unwrap_err();

        assert!(error.requires_reauthorization());
        assert_eq!(
            error.to_string(),
            "Anica rejected the refresh token. Authorize the account again."
        );
    }
}

#[laravel::test]
async fn a_renewal_with_an_unknown_outcome_requires_reauthorization(_app: Application) {
    // A faked failure carries no sign that the connection was never made, so it counts as interrupted.
    let _http = client::fake().with("anica.jp/*", client::failed_connection());

    let error = anica_oauth::refresh(&current()).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert!(
        error
            .to_string()
            .starts_with("The renewal of the credentials was interrupted")
    );
}

#[laravel::test]
async fn an_unreadable_renewal_answer_requires_reauthorization(_app: Application) {
    let mut body = tokens();
    body["refresh_token"] = json!("");
    let _http = client::fake().with("anica.jp/oauth2/token", body);

    let error = anica_oauth::refresh(&current()).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert!(
        error
            .to_string()
            .starts_with("Anica answered the renewal in a way that could not be read")
    );
}

#[laravel::test]
async fn another_failed_renewal_leaves_the_credentials_untouched(_app: Application) {
    for (response, label) in [
        (client::response().status(500).json(json!({})), "HTTP 500"),
        (
            client::response()
                .status(400)
                .json(json!({ "error": "invalid_request" })),
            "invalid_request",
        ),
    ] {
        let _http = client::fake().with("anica.jp/oauth2/token", response);

        let error = anica_oauth::refresh(&current()).await.unwrap_err();

        assert!(!error.requires_reauthorization());
        assert_eq!(
            error.to_string(),
            format!("Anica could not renew the credentials ({label}).")
        );
    }
}

#[laravel::test(app = application_with_closed_issuer)]
async fn a_renewal_that_never_connected_is_plainly_unreachable(_app: Application) {
    let error = anica_oauth::refresh(&current()).await.unwrap_err();

    assert!(!error.requires_reauthorization());
    assert_eq!(error.to_string(), "Anica could not be reached.");
}
