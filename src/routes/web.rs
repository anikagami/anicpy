use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::prelude::*;

use crate::http::handlers::{
    appearance, backup_settings, connection_backups, connection_disconnections, connection_lists, connections,
    dashboard, data_erasure, expired_snapshots, home, lists, log_downloads, logs, oauth_callback, pairings, password,
    pending_pairing, profile, provider_apps, register, session, snapshot_comparison, snapshots, sync_history,
};
use crate::http::middleware::registration_is_open;

/// With accounts off, the registration, profile and security routes do not exist (the fallback answers 404) and
/// nothing is behind `Authenticate`, so every visitor is the administrator. `/login` is the one exception: the
/// framework refuses to start unless the handler marked as the login page is routed, so it is, and it answers 404.
pub fn routes(route: &mut Router, accounts_enabled: bool) {
    if accounts_enabled {
        route.get("/", home::show);

        route.middleware(RedirectIfAuthenticated).group(|route| {
            route.get("/login", session::create);
            route.post("/login", session::store);

            route.middleware(registration_is_open).group(|route| {
                route.get("/register", register::create);
                route.post("/register", register::store);
            });
        });

        route.middleware(Authenticate).group(|route| {
            route.post("/logout", session::destroy);

            route.redirect("/settings", "/settings/profile");
            route.get("/settings/profile", profile::edit);
            route.patch("/settings/profile", profile::update);
            route.delete("/settings/profile", profile::destroy);
            route.get("/settings/security", password::edit);
            route.put("/settings/password", password::update);

            application_routes(route);
        });
    } else {
        route.redirect("/", "/dashboard");
        route.any("/login", session::create);
        route.redirect("/settings", "/settings/backups");

        application_routes(route);
    }

    route.fallback(async || laravel::abort(404));
}

fn application_routes(route: &mut Router) {
    route.get("/dashboard", dashboard::show);

    route.get("/connections", connections::index);
    route.post("/connections/pairings", pairings::store);
    route.delete("/connections/pairings/{pairing}", pairings::destroy);
    route.post("/connections/pending-pairing", pending_pairing::store);
    route.delete("/connections/pending-pairing", pending_pairing::destroy);
    route.patch("/connections/{connection}", connections::update);
    route.delete("/connections/{connection}", connections::destroy);
    route.post("/connections/{connection}/backups", connection_backups::store);
    route.put("/connections/{connection}/lists", connection_lists::update);
    route.post(
        "/connections/{connection}/disconnection",
        connection_disconnections::store,
    );
    route.get("/connections/myanimelist", provider_apps::myanimelist_show);
    route.put("/connections/myanimelist", provider_apps::myanimelist_update);
    route.delete("/connections/myanimelist", provider_apps::myanimelist_destroy);
    route.get("/connections/anilist", provider_apps::anilist_show);
    route.put("/connections/anilist", provider_apps::anilist_update);
    route.delete("/connections/anilist", provider_apps::anilist_destroy);
    route.get("/oauth/{provider}/callback", oauth_callback::show);

    route.get("/anime-list", lists::anime);
    route.get("/manga-list", lists::manga);

    route.get("/snapshots", snapshots::index);
    route.delete("/snapshots/expired", expired_snapshots::destroy);
    route.delete("/snapshots/{snapshot}", snapshots::destroy);
    route.get("/snapshots/{snapshot}/download", snapshots::download);
    route.get("/snapshots/{snapshot}/download.json", snapshots::download_json);
    route.get("/snapshots/compare", snapshot_comparison::show);

    route.get("/sync-history", sync_history::index);

    route.get("/settings/backups", backup_settings::edit);
    route.patch("/settings/backups", backup_settings::update);
    route.delete("/settings/data", data_erasure::destroy);
    route.get("/settings/appearance", appearance::edit);
    route.patch("/settings/appearance", appearance::update);
    route.get("/settings/logs", logs::index);
    route.get("/settings/logs/{file}/download", log_downloads::show);
    route.delete("/settings/logs/{file}", logs::destroy);
}
