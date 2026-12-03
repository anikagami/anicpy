mod support;

use app::models::{Connection, Credential, ProviderConfiguration};
use app::support::ConnectionStatus;
use laravel::db;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

const SECRET: &str = "super-secret-value";

fn toast(message: &str) -> Value {
    json!({ "kind": "success", "message": message })
}

fn web(client_id: &str, secret: &str) -> Value {
    json!({
        "app_type": "web",
        "client_id": client_id,
        "client_secret": secret,
        "callback_url": "http://localhost:8000/oauth/mal/callback",
    })
}

fn other(client_id: &str) -> Value {
    json!({ "app_type": "other", "client_id": client_id, "callback_url": "http://localhost:8000/oauth/mal/callback" })
}

async fn connected_mal(username: &str, user_id: &str) -> laravel::Result<Connection> {
    let connection =
        create!(Connection::factory() { provider: "mal", provider_user_id: user_id, username: username }).await?;
    create!(Credential::factory() { connection: &connection, refresh_token: "refresh" }).await?;

    Ok(connection)
}

async fn stored(provider: &str) -> laravel::Result<Option<ProviderConfiguration>> {
    ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq(provider))
        .first()
        .await
}

async fn status(connection: &Connection) -> laravel::Result<ConnectionStatus> {
    Ok(Connection::find_or_fail(connection.id).await?.status)
}

// 12.5 MyAnimeList setup

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_unsaved_app_shows_defaults_built_from_the_address_of_the_page(app: Application) {
    app.get("/connections/myanimelist")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Connections/MyAnimeList")
        .equals("saved", false)
        .equals("clientId", json!(null))
        .equals("hasSecret", false)
        .equals("appType", "other")
        .equals("callbackUrl", "http://localhost:8000/oauth/mal/callback")
        .equals("defaultCallbackUrl", "http://localhost:8000/oauth/mal/callback")
        .equals("homepageUrl", "http://localhost:8000/")
        .has_count("affected", 0)
        .equals("reconnecting", json!(null));
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn saving_a_web_app_stores_it_encrypted_and_the_secret_never_comes_back(app: Application) -> laravel::Result<()> {
    app.put("/connections/myanimelist")
        .json(web("client-1", SECRET))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("Saved the MyAnimeList app."));

    let saved = stored("mal").await?.unwrap();
    assert_eq!(saved.client_id.as_deref(), Some("client-1"));
    assert_eq!(saved.client_secret.as_ref().map(|secret| secret.as_str()), Some(SECRET));
    let raw = db::query!("SELECT client_secret FROM provider_configurations WHERE provider = 'mal'")
        .scalar::<String>()
        .await?
        .unwrap();
    assert!(!raw.contains(SECRET));

    let page = app.get("/connections/myanimelist").await;
    page.assert_inertia()
        .equals("saved", true)
        .equals("clientId", "client-1")
        .equals("hasSecret", true)
        .equals("appType", "web");
    assert!(!page.text().contains(SECRET), "the secret reached the browser");

    // The sidebar follows the saved state.
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.myanimelist", true);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn changing_only_the_secret_or_the_redirect_url_flags_nobody(app: Application) -> laravel::Result<()> {
    let account = connected_mal("zed", "1").await?;
    app.put("/connections/myanimelist")
        .json(web("client-1", SECRET))
        .await
        .assert_redirect();

    app.put("/connections/myanimelist")
        .json(web("client-1", "another-secret"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("Saved the MyAnimeList app."));
    let mut moved = web("client-1", "");
    moved["callback_url"] = json!("https://example.org/oauth/mal/callback");
    app.put("/connections/myanimelist").json(moved).await.assert_redirect();

    assert_eq!(status(&account).await?, ConnectionStatus::Connected);
    let saved = stored("mal").await?.unwrap();
    assert_eq!(
        saved.client_secret.as_ref().map(|secret| secret.as_str()),
        Some("another-secret")
    );
    assert_eq!(
        saved.callback_url.as_deref(),
        Some("https://example.org/oauth/mal/callback")
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_blank_secret_keeps_the_saved_one_and_a_first_web_save_needs_one(app: Application) -> laravel::Result<()> {
    app.put("/connections/myanimelist")
        .json(web("client-1", ""))
        .await
        .assert_invalid_messages(&[("client_secret", "The client secret field is required.")]);
    assert!(stored("mal").await?.is_none());

    app.put("/connections/myanimelist")
        .json(web("client-1", SECRET))
        .await
        .assert_redirect();
    app.put("/connections/myanimelist")
        .json(web("client-1", ""))
        .await
        .assert_redirect();

    let saved = stored("mal").await?.unwrap();
    assert_eq!(saved.client_secret.as_ref().map(|secret| secret.as_str()), Some(SECRET));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn choosing_other_removes_a_saved_secret(app: Application) -> laravel::Result<()> {
    app.put("/connections/myanimelist")
        .json(web("client-1", SECRET))
        .await
        .assert_redirect();
    app.put("/connections/myanimelist")
        .json(other("client-1"))
        .await
        .assert_redirect();

    let saved = stored("mal").await?.unwrap();
    assert!(saved.client_secret.is_none());
    app.get("/connections/myanimelist")
        .await
        .assert_inertia()
        .equals("hasSecret", false)
        .equals("appType", "other")
        .equals("saved", true);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn replacing_the_client_id_flags_every_connected_account_and_says_how_many(
    app: Application,
) -> laravel::Result<()> {
    let first = connected_mal("one", "1").await?;
    let second = connected_mal("two", "2").await?;
    let mut off = connected_mal("three", "3").await?;
    update!(off {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    app.put("/connections/myanimelist")
        .json(other("client-1"))
        .await
        .assert_redirect();

    app.get("/connections/myanimelist")
        .await
        .assert_inertia()
        .has_count("affected", 2)
        .equals("affected.0.username", "one");

    app.put("/connections/myanimelist")
        .json(other("client-2"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast("Saved the MyAnimeList app. 2 accounts have to be reconnected."),
        );

    assert_eq!(status(&first).await?, ConnectionStatus::ReauthorizationRequired);
    assert_eq!(status(&second).await?, ConnectionStatus::ReauthorizationRequired);
    assert_eq!(status(&off).await?, ConnectionStatus::Disconnected);
    let credential = Credential::query()
        .filter(Credential::connection_id.eq(first.id))
        .first()
        .await?
        .unwrap();
    assert!(credential.refresh_token.is_none());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn resetting_deletes_the_app_and_flags_connected_accounts(app: Application) -> laravel::Result<()> {
    let account = connected_mal("zed", "1").await?;
    app.put("/connections/myanimelist")
        .json(web("client-1", SECRET))
        .await
        .assert_redirect();

    app.delete("/connections/myanimelist")
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast("Reset the MyAnimeList app. 1 account has to be reconnected."),
        );

    assert!(stored("mal").await?.is_none());
    assert_eq!(status(&account).await?, ConnectionStatus::ReauthorizationRequired);
    app.get("/connections/myanimelist")
        .await
        .assert_inertia()
        .equals("saved", false)
        .equals("hasSecret", false);
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.myanimelist", false);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_form_is_validated(app: Application) {
    for (field, value) in [
        ("client_id", json!("")),
        ("client_id", json!("x".repeat(256))),
        ("client_secret", json!("x".repeat(513))),
        ("callback_url", json!("")),
        ("callback_url", json!("ftp://example.org/callback")),
        ("callback_url", json!("not a url")),
        ("app_type", json!("hybrid")),
    ] {
        let mut body = web("client-1", SECRET);
        body[field] = value;

        app.put("/connections/myanimelist")
            .json(body)
            .await
            .assert_invalid(&[field]);
    }

    app.put("/connections/myanimelist")
        .json(json!({ "client_id": "c", "callback_url": "http://localhost/cb" }))
        .await
        .assert_invalid(&["app_type"]);
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_page_can_be_opened_to_reconnect_one_account(app: Application) -> laravel::Result<()> {
    let account = connected_mal("zed", "1").await?;
    let anica = create!(Connection::factory() { provider: "anica", username: "ada" }).await?;

    app.get(format!("/connections/myanimelist?connection={}", account.uuid))
        .await
        .assert_inertia()
        .equals(
            "reconnecting",
            json!({ "id": account.uuid.to_string(), "username": "zed" }),
        );

    for id in [
        anica.uuid.to_string(),
        "0197a2c4-0000-7000-8000-000000000000".to_owned(),
        "nope".to_owned(),
    ] {
        app.get(format!("/connections/myanimelist?connection={id}"))
            .await
            .assert_inertia()
            .equals("reconnecting", json!(null));
    }

    Ok(())
}

#[laravel::test]
async fn the_setup_pages_need_a_signed_in_administrator(app: Application) {
    app.get("/connections/myanimelist").await.assert_redirect_to("/login");
    app.put("/connections/anilist")
        .json(web("c", "s"))
        .await
        .assert_unauthorized();
}

// 12.6 AniList setup

fn anilist(client_id: &str, secret: &str) -> Value {
    json!({
        "client_id": client_id,
        "client_secret": secret,
        "callback_url": "http://localhost:8000/oauth/anilist/callback",
    })
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn anilist_needs_a_secret_on_the_first_save_and_keeps_it_afterwards(app: Application) -> laravel::Result<()> {
    app.get("/connections/anilist")
        .await
        .assert_inertia()
        .component("Connections/AniList")
        .equals("defaultCallbackUrl", "http://localhost:8000/oauth/anilist/callback");

    app.put("/connections/anilist")
        .json(anilist("client-1", ""))
        .await
        .assert_invalid_messages(&[("client_secret", "The client secret field is required.")]);

    app.put("/connections/anilist")
        .json(anilist("client-1", SECRET))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("Saved the AniList client."))
        .equals("providerApps.anilist", true);

    app.put("/connections/anilist")
        .json(anilist("client-1", ""))
        .await
        .assert_redirect();
    assert_eq!(
        stored("anilist")
            .await?
            .unwrap()
            .client_secret
            .as_ref()
            .map(|secret| secret.as_str()),
        Some(SECRET)
    );

    let page = app.get("/connections/anilist").await;
    page.assert_inertia().equals("saved", true).equals("hasSecret", true);
    assert!(!page.text().contains(SECRET), "the secret reached the browser");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn anilist_flags_accounts_only_when_the_client_id_is_replaced_or_reset(app: Application) -> laravel::Result<()> {
    let account = create!(Connection::factory() { provider: "anilist", username: "mika" }).await?;
    create!(Credential::factory() { connection: &account }).await?;
    let mal = connected_mal("zed", "1").await?;
    app.put("/connections/anilist")
        .json(anilist("client-1", SECRET))
        .await
        .assert_redirect();

    app.put("/connections/anilist")
        .json(anilist("client-1", "rotated"))
        .await
        .assert_redirect();
    assert_eq!(status(&account).await?, ConnectionStatus::Connected);

    app.put("/connections/anilist")
        .json(anilist("client-2", ""))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast("Saved the AniList client. 1 account has to be reconnected."),
        );
    assert_eq!(status(&account).await?, ConnectionStatus::ReauthorizationRequired);
    assert_eq!(status(&mal).await?, ConnectionStatus::Connected);

    app.delete("/connections/anilist")
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("Reset the AniList client."));
    assert!(stored("anilist").await?.is_none());

    Ok(())
}
