use app::actions::credentials::usable_credentials;
use app::models::{Connection, Credential, ProviderConfiguration};
use app::services::providers::ProviderCredentials;
use app::support::{ConnectionStatus, ProviderError};
use laravel::db;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::task;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde_json::json;

const TOKEN_URL: &str = "anica.jp/oauth2/token";

fn from_now(seconds: i64) -> Option<Timestamp> {
    Some(laravel::now().timestamp().plus(seconds.seconds()))
}

async fn connected(provider: &str, expires_at: Option<Timestamp>) -> laravel::Result<Connection> {
    let connection = create!(Connection::factory() { provider: provider }).await?;

    create!(Credential::factory() {
        connection: &connection,
        token: "old-access",
        refresh_token: "old-refresh",
        expires_at: expires_at,
        scopes: laravel::db::Json(vec!["account:read".to_owned()]),
    })
    .await?;

    Ok(connection)
}

fn tokens() -> serde_json::Value {
    json!({ "token_type": "Bearer", "access_token": "new-access", "refresh_token": "new-refresh", "expires_in": 3600, "scope": "account:read anicpy:status" })
}

async fn stored(connection: &Connection) -> laravel::Result<(Connection, Credential)> {
    let credential = Credential::query()
        .filter(Credential::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();

    Ok((Connection::find_or_fail(connection.id).await?, credential))
}

async fn supply(connection: &Connection) -> Result<ProviderCredentials, ProviderError> {
    usable_credentials(connection.id).await
}

fn message(result: Result<ProviderCredentials, ProviderError>) -> String {
    result.unwrap_err().to_string()
}

// 8.1 Credential supplier

#[laravel::test]
async fn credentials_that_do_not_expire_soon_are_supplied_without_a_request(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let connection = connected("anica", from_now(3600)).await?;

    let credentials = supply(&connection).await.unwrap();

    assert_eq!(credentials.token, "old-access");
    assert_eq!(credentials.refresh_token.as_deref(), Some("old-refresh"));
    assert_eq!(credentials.scopes, ["account:read"]);
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn credentials_without_an_expiry_never_renew(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let connection = connected("mal", None).await?;

    assert_eq!(supply(&connection).await.unwrap().token, "old-access");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn an_account_that_cannot_be_used_says_why(_app: Application) -> laravel::Result<()> {
    assert_eq!(message(usable_credentials(404).await), "This account is disconnected.");

    let mut connection = connected("anica", from_now(3600)).await?;

    update!(connection {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    assert_eq!(message(supply(&connection).await), "This account is disconnected.");

    update!(connection {
        status: ConnectionStatus::ReauthorizationRequired
    })
    .await?;
    assert_eq!(
        message(supply(&connection).await),
        "This account must be authorized again before it can be used."
    );

    let bare = Connection::factory().create().await?;
    assert_eq!(message(supply(&bare).await), "This account has no stored credentials.");

    Ok(())
}

#[laravel::test]
async fn every_refusal_asks_for_reauthorization(_app: Application) -> laravel::Result<()> {
    let bare = Connection::factory().create().await?;

    assert!(supply(&bare).await.unwrap_err().requires_reauthorization());

    Ok(())
}

#[laravel::test]
async fn a_changed_application_key_makes_the_stored_credentials_unreadable(_app: Application) -> laravel::Result<()> {
    let connection = connected("anica", from_now(3600)).await?;
    db::query!("UPDATE credentials SET token = 'encrypted-with-another-key' WHERE connection_id = {connection.id}")
        .update()
        .await?;

    let error = supply(&connection).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "The stored credentials of this account can no longer be read, which happens when the application key changes. Authorize the account again."
    );

    Ok(())
}

#[laravel::test]
async fn anica_credentials_renew_within_five_minutes_of_expiry_and_are_saved(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(TOKEN_URL, tokens());
    let connection = connected("anica", from_now(240)).await?;

    let credentials = supply(&connection).await.unwrap();

    assert_eq!(credentials.token, "new-access");
    http.assert_sent_count(1);

    let (_, credential) = stored(&connection).await?;
    assert_eq!(credential.token.as_str(), "new-access");
    assert_eq!(
        credential.refresh_token.as_deref().map(String::as_str),
        Some("new-refresh")
    );
    assert!(credential.expires_at.unwrap() > laravel::now().timestamp().plus(50.minutes()));
    assert_eq!(
        credential.scopes.as_deref().map(Vec::as_slice),
        Some(["account:read".to_owned(), "anicpy:status".to_owned()].as_slice())
    );

    Ok(())
}

#[laravel::test]
async fn anica_does_not_renew_earlier_than_five_minutes(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let connection = connected("anica", from_now(6 * 60)).await?;

    assert_eq!(supply(&connection).await.unwrap().token, "old-access");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn myanimelist_renews_a_week_early(_app: Application) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: "mal",
        client_id: "client",
        callback_url: "http://localhost/cb",
        ..
    })
    .await?;
    let http = client::fake().with("myanimelist.net/v1/oauth2/token", tokens());

    let in_a_week_less_a_day = connected("mal", from_now(6 * 24 * 3600)).await?;
    assert_eq!(supply(&in_a_week_less_a_day).await.unwrap().token, "new-access");
    http.assert_sent_count(1);

    let in_eight_days = connected("mal", from_now(8 * 24 * 3600)).await?;
    assert_eq!(supply(&in_eight_days).await.unwrap().token, "old-access");
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn two_callers_needing_renewal_cause_one_provider_request(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(TOKEN_URL, tokens());
    let connection = connected("anica", from_now(60)).await?;

    let (first, second) = task::join!(supply(&connection), supply(&connection));

    assert_eq!(first.unwrap().token, "new-access");
    assert_eq!(second.unwrap().token, "new-access");
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn an_early_renewal_that_fails_lets_the_backup_use_the_current_token(_app: Application) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: "mal",
        client_id: "client",
        callback_url: "http://localhost/cb",
        ..
    })
    .await?;
    let _http = client::fake().with("myanimelist.net/*", 500);
    let connection = connected("mal", from_now(3 * 24 * 3600)).await?;

    let credentials = supply(&connection).await.unwrap();

    assert_eq!(credentials.token, "old-access");

    let (connection, credential) = stored(&connection).await?;
    assert_eq!(connection.status, ConnectionStatus::Connected);
    assert_eq!(
        credential.refresh_token.as_deref().map(String::as_str),
        Some("old-refresh")
    );

    Ok(())
}

#[laravel::test]
async fn a_renewal_that_fails_when_the_token_is_about_to_lapse_fails_the_run(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(TOKEN_URL, 500);
    let connection = connected("anica", from_now(120)).await?;

    let error = supply(&connection).await.unwrap_err();

    assert!(!error.requires_reauthorization());
    assert_eq!(error.to_string(), "Anica could not renew the credentials (HTTP 500).");
    assert_eq!(stored(&connection).await?.0.status, ConnectionStatus::Connected);

    Ok(())
}

#[laravel::test]
async fn a_rejected_refresh_token_is_never_presented_again(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        TOKEN_URL,
        client::response().status(400).json(json!({ "error": "invalid_grant" })),
    );
    let connection = connected("anica", from_now(60)).await?;

    let error = supply(&connection).await.unwrap_err();

    assert!(error.requires_reauthorization());
    let (flagged, credential) = stored(&connection).await?;
    assert_eq!(flagged.status, ConnectionStatus::ReauthorizationRequired);
    assert!(credential.refresh_token.is_none());
    http.assert_sent_count(1);

    // Later jobs fail before any request is made.
    assert_eq!(
        message(supply(&connection).await),
        "This account must be authorized again before it can be used."
    );
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn an_interrupted_renewal_is_flagged_and_not_repeated(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with("anica.jp/*", client::failed_connection());
    let connection = connected("anica", from_now(60)).await?;

    assert!(supply(&connection).await.unwrap_err().requires_reauthorization());
    assert_eq!(
        stored(&connection).await?.0.status,
        ConnectionStatus::ReauthorizationRequired
    );

    let _ = supply(&connection).await;
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn anilist_credentials_that_expire_cannot_be_renewed(_app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let lapsing = connected("anilist", from_now(200)).await?;

    let error = supply(&lapsing).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "The credentials of this account have expired and cannot be renewed."
    );
    let (flagged, credential) = stored(&lapsing).await?;
    assert_eq!(flagged.status, ConnectionStatus::ReauthorizationRequired);
    assert!(credential.refresh_token.is_none());

    // A week left is fine: AniList has no early renewal.
    let healthy = connected("anilist", from_now(7 * 24 * 3600)).await?;
    assert_eq!(supply(&healthy).await.unwrap().token, "old-access");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn expiring_credentials_without_a_refresh_token_are_flagged(_app: Application) -> laravel::Result<()> {
    let connection = connected("anica", from_now(60)).await?;
    update!(Credential::query().filter(Credential::connection_id.eq(connection.id)) { refresh_token: None::<String> })
        .await?;

    let error = supply(&connection).await.unwrap_err();

    assert_eq!(
        error.to_string(),
        "The credentials of this account have expired and cannot be renewed."
    );
    assert_eq!(
        stored(&connection).await?.0.status,
        ConnectionStatus::ReauthorizationRequired
    );

    Ok(())
}

#[laravel::test]
async fn renewed_credentials_that_cannot_be_saved_flag_the_account(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(TOKEN_URL, tokens());
    let connection = connected("anica", from_now(60)).await?;
    db::query!(
        "CREATE TRIGGER refuse_new_tokens BEFORE UPDATE OF token ON credentials BEGIN SELECT RAISE(ABORT, 'refused'); END"
    )
    .statement()
    .await?;

    let error = supply(&connection).await.unwrap_err();

    assert!(error.requires_reauthorization());
    assert_eq!(
        error.to_string(),
        "The renewed credentials could not be saved, so the previous ones can no longer be used. Authorize the account again."
    );
    let (flagged, credential) = stored(&connection).await?;
    assert_eq!(flagged.status, ConnectionStatus::ReauthorizationRequired);
    assert!(credential.refresh_token.is_none());

    Ok(())
}
