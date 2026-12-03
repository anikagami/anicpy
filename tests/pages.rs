use app::models::User;
use laravel::testing::prelude::*;

#[laravel::test]
async fn settings_redirects_to_the_profile_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get("/settings")
        .acting_as(&user)
        .await
        .assert_redirect_to("/settings/profile");

    Ok(())
}

#[laravel::test]
async fn the_oauth_callback_returns_to_connections(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get("/oauth/mal/callback?code=abc&state=xyz")
        .acting_as(&user)
        .await
        .assert_redirect_to("/connections");

    Ok(())
}

#[laravel::test]
async fn every_page_shares_which_provider_apps_are_saved(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get("/connections")
        .acting_as(&user)
        .await
        .assert_inertia()
        .has("providerApps.myanimelist")
        .has("providerApps.anilist");

    Ok(())
}

#[laravel::test]
async fn every_page_route_renders_its_component(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let pages = [
        ("/connections", "Connections/Index"),
        ("/connections/myanimelist", "Connections/MyAnimeList"),
        ("/connections/anilist", "Connections/AniList"),
        ("/anime-list", "AnimeList/Index"),
        ("/manga-list", "MangaList/Index"),
        ("/snapshots", "Snapshots/Index"),
        ("/snapshots/compare", "Snapshots/Compare"),
        ("/sync-history", "SyncHistory/Index"),
        ("/settings/profile", "Settings/Profile"),
        ("/settings/security", "Settings/Security"),
        ("/settings/backups", "Settings/Backups"),
        ("/settings/appearance", "Settings/Appearance"),
        ("/settings/logs", "Settings/Logs"),
    ];

    for (uri, component) in pages {
        app.get(uri)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia()
            .component(component);
    }

    Ok(())
}

#[laravel::test]
async fn every_page_shares_the_version_from_the_version_file(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let version = std::fs::read_to_string(concat!(env!("CARGO_MANIFEST_DIR"), "/VERSION"))?;

    // The list pages send a `version` of their own, which must not replace the app's.
    for path in ["/dashboard", "/anime-list", "/manga-list"] {
        app.get(path)
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("appVersion", version.trim());
    }

    Ok(())
}
