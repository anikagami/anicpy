use app::models::{Setting, User};
use app::support::{ToastKind, flash_toast};
use laravel::db;
use laravel::model::create;
use laravel::prelude::*;
use laravel::testing::prelude::*;
use serde_json::json;

use app::models::ProviderConfiguration;

async fn saved(provider: &str, client_id: &str, callback_url: &str, secret: Option<&str>) -> laravel::Result<()> {
    create!(ProviderConfiguration {
        provider: provider,
        client_id: client_id,
        callback_url: callback_url,
        client_secret: secret,
    })
    .await?;

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn no_provider_app_is_saved_on_a_new_installation(app: Application) {
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.myanimelist", false)
        .equals("providerApps.anilist", false);
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_myanimelist_app_needs_a_client_id_and_a_redirect_url(app: Application) -> laravel::Result<()> {
    saved("mal", "client", "", None).await?;
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.myanimelist", false);

    db::query!(
        "UPDATE provider_configurations SET callback_url = 'http://localhost/oauth/mal/callback' WHERE provider = 'mal'"
    )
    .update()
    .await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.myanimelist", true)
        .equals("providerApps.anilist", false);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_anilist_app_also_needs_a_secret(app: Application) -> laravel::Result<()> {
    saved("anilist", "client", "http://localhost/oauth/anilist/callback", None).await?;
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.anilist", false);

    db::query!("UPDATE provider_configurations SET client_secret = 'x' WHERE provider = 'anilist'")
        .update()
        .await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("providerApps.anilist", true);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_secret_that_cannot_be_decrypted_does_not_break_pages(app: Application) -> laravel::Result<()> {
    saved("mal", "client", "http://localhost/oauth/mal/callback", None).await?;
    db::query!("UPDATE provider_configurations SET client_secret = 'not-ciphertext' WHERE provider = 'mal'")
        .update()
        .await?;

    app.get("/dashboard").await.assert_ok();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn every_page_shares_the_administrator_timezone_and_the_zone_list(app: Application) -> laravel::Result<()> {
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("timezone", "UTC")
        .satisfies("timezones", |zones: Vec<String>| {
            zones.contains(&"Asia/Tokyo".to_owned()) && zones.contains(&"UTC".to_owned())
        });

    Setting::put("timezone", Some(json!("Asia/Tokyo"))).await?;

    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("timezone", "Asia/Tokyo");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn every_page_shares_that_accounts_are_off(app: Application) {
    app.get("/dashboard")
        .await
        .assert_inertia()
        .equals("accountsEnabled", false);
}

#[laravel::test]
async fn every_page_shares_that_accounts_are_on(app: Application) {
    app.get("/login").await.assert_inertia().equals("accountsEnabled", true);
}

#[laravel::test]
async fn the_signed_in_user_is_shared_without_secrets(app: Application) -> laravel::Result<()> {
    app.get("/login")
        .await
        .assert_inertia()
        .equals("auth.user", json!(null));

    let user = User::factory().create().await?;

    app.get("/dashboard")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("auth.user.email", user.email.as_str())
        .equals("auth.user.name", user.name.as_str())
        .missing("auth.user.password")
        .missing("auth.user.remember_token");

    Ok(())
}

async fn flashes_a_toast() -> laravel::Result<Redirect> {
    flash_toast(ToastKind::Success, "Saved the app.")?;

    Ok(Redirect::to("/dashboard"))
}

fn application_with_a_toast_route() -> Application {
    app::testing::configure()
        .with_env("ACCOUNT", "off")
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/toast", flashes_a_toast);
            });
        })
        .create()
}

#[laravel::test(app = application_with_a_toast_route)]
async fn a_flashed_toast_reaches_the_page_after_the_redirect(app: Application) {
    let page = app.post("/toast").follow_redirects().await;

    page.assert_ok()
        .assert_inertia()
        .component("Dashboard")
        .flash("toast", json!({ "kind": "success", "message": "Saved the app." }));

    app.get("/dashboard").await.assert_inertia().missing_flash("toast");
}
