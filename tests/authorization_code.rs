use app::models::ProviderConfiguration;
use app::services::providers::{OAuthClient, ProviderCredentials};
use app::support::{Provider, ProviderError};
use laravel::db;
use laravel::http::client;
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Value, json};

const STATE: &str = "s2tAtEs2tAtEs2tAtEs2tAtEs2tAtEs2tAtEs2tA";
const VERIFIER: &str = "verifierverifierverifierverifierverifierverifierverifier1234";

async fn save(provider: &str, secret: Option<&str>) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: provider,
        client_id: "client-123",
        client_secret: secret.map(str::to_owned),
        callback_url: "http://localhost:8000/oauth/callback",
    })
    .await?;

    Ok(())
}

async fn client_for(provider: Provider) -> OAuthClient {
    OAuthClient::load(provider).await.unwrap()
}

fn message(error: ProviderError) -> String {
    error.to_string()
}

fn mal_tokens() -> Value {
    json!({ "token_type": "Bearer", "access_token": "new-access", "refresh_token": "new-refresh", "expires_in": 2_678_400 })
}

fn current() -> ProviderCredentials {
    ProviderCredentials {
        token: "old-access".to_owned(),
        refresh_token: Some("old-refresh".to_owned()),
        expires_at: Some(laravel::now().timestamp().plus(60.seconds())),
        scopes: Vec::new(),
        metadata: Value::Null,
    }
}

// 8.3 "Client configured" rules

#[laravel::test]
async fn an_app_that_is_not_saved_is_not_set_up(_app: Application) {
    assert_eq!(
        message(OAuthClient::load(Provider::MyAnimeList).await.err().unwrap()),
        "The MyAnimeList app is not set up: enter its details on the Connections page."
    );
    assert_eq!(
        message(OAuthClient::load(Provider::AniList).await.err().unwrap()),
        "The AniList app is not set up: enter its details on the Connections page."
    );
}

#[laravel::test]
async fn a_blank_client_id_or_redirect_address_is_not_set_up(_app: Application) -> laravel::Result<()> {
    save("mal", None).await?;
    assert!(OAuthClient::load(Provider::MyAnimeList).await.is_ok());

    db::query!("UPDATE provider_configurations SET client_id = '  ' WHERE provider = 'mal'")
        .update()
        .await?;
    assert!(OAuthClient::load(Provider::MyAnimeList).await.is_err());

    db::query!(
        "UPDATE provider_configurations SET client_id = 'client-123', callback_url = NULL WHERE provider = 'mal'"
    )
    .update()
    .await?;
    assert!(OAuthClient::load(Provider::MyAnimeList).await.is_err());

    Ok(())
}

#[laravel::test]
async fn a_public_myanimelist_app_needs_no_secret(_app: Application) -> laravel::Result<()> {
    save("mal", None).await?;

    assert!(OAuthClient::load(Provider::MyAnimeList).await.is_ok());

    Ok(())
}

#[laravel::test]
async fn a_secret_that_cannot_be_decrypted_counts_as_missing(_app: Application) -> laravel::Result<()> {
    save("mal", Some("secret")).await?;
    save("anilist", Some("secret")).await?;
    db::query!(
        "UPDATE provider_configurations SET client_secret = 'not-a-valid-payload' WHERE provider IN ('mal', 'anilist')"
    )
    .update()
    .await?;

    // A confidential client is never silently used as a public one.
    assert!(OAuthClient::load(Provider::MyAnimeList).await.is_err());
    assert!(OAuthClient::load(Provider::AniList).await.is_err());

    Ok(())
}

#[laravel::test]
async fn anilist_is_always_confidential(_app: Application) -> laravel::Result<()> {
    save("anilist", None).await?;

    assert_eq!(
        message(OAuthClient::load(Provider::AniList).await.err().unwrap()),
        "The AniList app is not set up: enter its details on the Connections page."
    );

    Ok(())
}

// MyAnimeList

#[laravel::test]
async fn the_myanimelist_url_uses_plain_pkce_and_no_scope(_app: Application) -> laravel::Result<()> {
    save("mal", Some("secret")).await?;

    let url = client_for(Provider::MyAnimeList)
        .await
        .authorization_url(STATE, VERIFIER);

    assert!(url.starts_with("https://myanimelist.net/v1/oauth2/authorize?"));
    for part in [
        "response_type=code",
        "client_id=client-123",
        &format!("state={STATE}"),
        "redirect_uri=http%3A%2F%2Flocalhost%3A8000%2Foauth%2Fcallback",
        &format!("code_challenge={VERIFIER}"),
        "code_challenge_method=plain",
    ] {
        assert!(url.contains(part), "{part} is missing from {url}");
    }
    assert!(!url.contains("scope"));
    assert!(!url.contains('+'));

    Ok(())
}

#[laravel::test]
async fn a_space_is_encoded_as_percent_twenty(_app: Application) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: "mal",
        client_id: "client 123",
        callback_url: "http://localhost/callback",
        ..
    })
    .await?;

    let url = client_for(Provider::MyAnimeList)
        .await
        .authorization_url(STATE, VERIFIER);

    assert!(url.contains("client_id=client%20123"));

    Ok(())
}

#[laravel::test]
async fn the_myanimelist_exchange_sends_the_verifier_and_the_secret(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>().unwrap());
    save("mal", Some("the-secret")).await?;
    let http = client::fake().with("myanimelist.net/v1/oauth2/token", mal_tokens());

    let credentials = client_for(Provider::MyAnimeList)
        .await
        .exchange_code("the-code", VERIFIER)
        .await
        .unwrap();

    http.assert_sent_count(1);
    http.assert_sent(|request| {
        request.data()
            == json!({
                "client_id": "client-123",
                "grant_type": "authorization_code",
                "code": "the-code",
                "code_verifier": VERIFIER,
                "redirect_uri": "http://localhost:8000/oauth/callback",
                "client_secret": "the-secret",
            })
            && request.header("content-type") == Some("application/x-www-form-urlencoded")
    });
    assert_eq!(credentials.token, "new-access");
    assert_eq!(credentials.refresh_token.as_deref(), Some("new-refresh"));
    assert_eq!(credentials.expires_at, Some("2027-01-02T10:00:00Z".parse().unwrap()));
    assert!(credentials.scopes.is_empty());

    Ok(())
}

#[laravel::test]
async fn a_public_app_sends_no_client_secret_at_all(_app: Application) -> laravel::Result<()> {
    save("mal", None).await?;
    let http = client::fake().with("myanimelist.net/v1/oauth2/token", mal_tokens());

    client_for(Provider::MyAnimeList)
        .await
        .exchange_code("the-code", VERIFIER)
        .await
        .unwrap();

    http.assert_sent(|request| {
        request
            .data()
            .as_object()
            .is_some_and(|fields| !fields.contains_key("client_secret"))
    });

    Ok(())
}

#[laravel::test]
async fn a_failed_exchange_is_explained_with_a_safe_code(_app: Application) -> laravel::Result<()> {
    save("mal", None).await?;
    let client = client_for(Provider::MyAnimeList).await;

    let cases = [
        (
            client::response().status(400).json(json!({ "error": "invalid_grant" })),
            "refused the authorization code (invalid_grant).",
        ),
        (
            client::response().status(500).json(json!({ "error": "<b>x</b>" })),
            "refused the authorization code (HTTP 500).",
        ),
    ];

    for (response, expected) in cases {
        let _http = client::fake().with("myanimelist.net/*", response);

        assert_eq!(
            message(client.exchange_code("c", VERIFIER).await.unwrap_err()),
            format!("MyAnimeList {expected}")
        );
    }

    let _http = client::fake().with("myanimelist.net/*", client::failed_connection());
    assert_eq!(
        message(client.exchange_code("c", VERIFIER).await.unwrap_err()),
        "MyAnimeList could not be reached."
    );

    let mut incomplete = mal_tokens();
    incomplete["refresh_token"] = Value::Null;
    let _http = client::fake().with("myanimelist.net/*", incomplete);
    assert_eq!(
        message(client.exchange_code("c", VERIFIER).await.unwrap_err()),
        "MyAnimeList returned an incomplete token response."
    );

    Ok(())
}

#[laravel::test]
async fn myanimelist_renews_a_week_early_and_rotates_the_refresh_token(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>().unwrap());
    save("mal", Some("the-secret")).await?;
    let http = client::fake().with("myanimelist.net/v1/oauth2/token", mal_tokens());

    let renewed = Provider::MyAnimeList.renew(&current()).await.unwrap();

    http.assert_sent(|request| {
        request.data()
            == json!({
                "client_id": "client-123",
                "client_secret": "the-secret",
                "grant_type": "refresh_token",
                "refresh_token": "old-refresh",
            })
    });
    assert_eq!(renewed.refresh_token.as_deref(), Some("new-refresh"));
    assert_eq!(Provider::MyAnimeList.renew_before_expiry().as_secs(), 604_800);

    Ok(())
}

#[laravel::test]
async fn a_myanimelist_renewal_is_classified_by_what_it_proves(_app: Application) -> laravel::Result<()> {
    save("mal", None).await?;

    let _http = client::fake().with(
        "myanimelist.net/*",
        client::response().status(400).json(json!({ "error": "invalid_grant" })),
    );
    let error = Provider::MyAnimeList.renew(&current()).await.unwrap_err();
    assert!(error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "MyAnimeList rejected the refresh token. Authorize the account again."
    );

    let _http = client::fake().with("myanimelist.net/*", client::failed_connection());
    let error = Provider::MyAnimeList.renew(&current()).await.unwrap_err();
    assert!(error.requires_reauthorization());
    assert!(
        error
            .to_string()
            .starts_with("The renewal of the credentials was interrupted")
    );

    let mut unreadable = mal_tokens();
    unreadable["expires_in"] = json!(0);
    let _http = client::fake().with("myanimelist.net/*", unreadable);
    let error = Provider::MyAnimeList.renew(&current()).await.unwrap_err();
    assert!(error.requires_reauthorization());
    assert!(
        error
            .to_string()
            .starts_with("MyAnimeList answered the renewal in a way that could not be read")
    );

    let _http = client::fake().with(
        "myanimelist.net/*",
        client::response()
            .status(401)
            .json(json!({ "error": "invalid_client" })),
    );
    let error = Provider::MyAnimeList.renew(&current()).await.unwrap_err();
    assert!(!error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "MyAnimeList could not renew the credentials (invalid_client)."
    );

    Ok(())
}

// AniList

#[laravel::test]
async fn the_anilist_url_has_no_pkce_and_no_scope(_app: Application) -> laravel::Result<()> {
    save("anilist", Some("secret")).await?;

    let url = client_for(Provider::AniList).await.authorization_url(STATE, VERIFIER);

    assert!(url.starts_with("https://anilist.co/api/v2/oauth/authorize?"));
    for part in ["client_id=client-123", "response_type=code", &format!("state={STATE}")] {
        assert!(url.contains(part), "{part} is missing from {url}");
    }
    for absent in ["code_challenge", "code_verifier", "scope", VERIFIER] {
        assert!(!url.contains(absent), "{absent} must not be in {url}");
    }

    Ok(())
}

#[laravel::test]
async fn the_anilist_exchange_is_json_and_ignores_a_refresh_token(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-02T10:00:00Z".parse::<Timestamp>().unwrap());
    save("anilist", Some("the-secret")).await?;
    let http = client::fake().with(
        "anilist.co/api/v2/oauth/token",
        json!({ "token_type": "bearer", "access_token": "al-access", "refresh_token": "ignored", "expires_in": 31_536_000 }),
    );

    let credentials = client_for(Provider::AniList)
        .await
        .exchange_code("the-code", VERIFIER)
        .await
        .unwrap();

    http.assert_sent(|request| {
        request.header("content-type") == Some("application/json")
            && request.json::<Value>().unwrap()
                == json!({
                    "grant_type": "authorization_code",
                    "client_id": "client-123",
                    "client_secret": "the-secret",
                    "redirect_uri": "http://localhost:8000/oauth/callback",
                    "code": "the-code",
                })
    });
    assert_eq!(credentials.token, "al-access");
    assert_eq!(credentials.refresh_token, None);
    assert_eq!(credentials.expires_at, Some("2027-12-02T10:00:00Z".parse().unwrap()));
    assert!(credentials.scopes.is_empty());

    Ok(())
}

#[laravel::test]
async fn an_anilist_token_response_needs_no_refresh_token_but_must_be_complete(
    _app: Application,
) -> laravel::Result<()> {
    save("anilist", Some("secret")).await?;
    let client = client_for(Provider::AniList).await;

    let _http = client::fake().with(
        "anilist.co/*",
        json!({ "token_type": "Bearer", "access_token": "", "expires_in": 10 }),
    );
    assert_eq!(
        message(client.exchange_code("c", VERIFIER).await.unwrap_err()),
        "AniList returned an incomplete token response."
    );

    let _http = client::fake().with(
        "anilist.co/*",
        client::response()
            .status(400)
            .json(json!({ "error": "invalid_request" })),
    );
    assert_eq!(
        message(client.exchange_code("c", VERIFIER).await.unwrap_err()),
        "AniList refused the authorization code (invalid_request)."
    );

    Ok(())
}

#[laravel::test]
async fn anilist_cannot_renew(_app: Application) {
    let error = Provider::AniList.renew(&current()).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "The credentials of this account have expired and cannot be renewed."
    );
}
