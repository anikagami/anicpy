mod support;

use app::models::{
    BackupSettings, Connection, DeviceAuthorization, DisplaySettings, ListView, ProviderConfiguration, Setting,
    Snapshot, TitleLanguage, User,
};
use app::services::scheduling::reschedule;
use app::support::ConnectionStatus;
use laravel::cache;
use laravel::model::{create, update};
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::json;
use support::anica_connection;

const PASSWORD: &str = "Passw0rdOK";

fn toast(kind: &str, message: &str) -> serde_json::Value {
    json!({ "kind": kind, "message": message })
}

async fn administrator() -> laravel::Result<User> {
    create!(User::factory() { name: "Ada", email: "ada@example.com", password: PASSWORD }).await
}

/// An account with one snapshot whose file is on the fake disk.
async fn account_with_a_snapshot(disk: &storage::FakeDisk) -> laravel::Result<Connection> {
    let connection = anica_connection().await?;
    let path = format!("anica/{}/2026/11/x-v0001.json.gz", connection.uuid);
    disk.put(&path, b"archive".as_slice()).await?;
    create!(Snapshot::factory() { connection: &connection, path: path.as_str() }).await?;

    Ok(connection)
}

async fn files(disk: &storage::FakeDisk) -> usize {
    disk.all_files("").try_collect::<Vec<String>>().await.unwrap().len()
}

async fn stored(provider: &str) -> laravel::Result<Option<ProviderConfiguration>> {
    ProviderConfiguration::query()
        .filter(ProviderConfiguration::provider.eq(provider))
        .first()
        .await
}

// 16.2 Profile

#[laravel::test]
async fn the_profile_page_counts_what_deleting_the_account_would_take(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let disk = storage::fake("backups")?;
    account_with_a_snapshot(&disk).await?;

    app.get("/settings/profile")
        .acting_as(&user)
        .await
        .assert_inertia()
        .component("Settings/Profile")
        .equals(
            "erasure",
            json!({ "accounts": 1, "snapshots": 1, "storageBytes": 1024 }),
        )
        .etc();

    Ok(())
}

#[laravel::test]
async fn saving_the_profile_lowercases_the_email_and_confirms(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;

    app.patch("/settings/profile")
        .acting_as(&user)
        .from("/settings/profile")
        .json(json!({ "name": "Ada Lovelace", "email": "ADA@Example.org" }))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Profile updated."))
        .etc();

    let user = User::find_or_fail(user.id).await?;
    assert_eq!(
        (user.name.as_str(), user.email.as_str()),
        ("Ada Lovelace", "ada@example.org")
    );

    Ok(())
}

#[laravel::test]
async fn an_email_another_login_holds_is_refused_but_your_own_is_not(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    create!(User::factory() { email: "other@example.com" }).await?;

    app.patch("/settings/profile")
        .acting_as(&user)
        .json(json!({ "name": "Ada", "email": "other@example.com" }))
        .await
        .assert_invalid(&["email"]);
    app.patch("/settings/profile")
        .acting_as(&user)
        .json(json!({ "name": "", "email": "ada@example.com" }))
        .await
        .assert_invalid(&["name"]);
    app.patch("/settings/profile")
        .acting_as(&user)
        .json(json!({ "name": "Ada", "email": "ada@example.com" }))
        .await
        .assert_redirect();

    Ok(())
}

// 16.3 Security

#[laravel::test]
async fn the_password_needs_the_current_one_and_a_good_new_one(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let change = |current: &str, new: &str, confirmation: &str| json!({ "current_password": current, "password": new, "password_confirmation": confirmation });

    app.put("/settings/password")
        .acting_as(&user)
        .json(change("wrong-Passw0rd", "N3wPassw0rd!", "N3wPassw0rd!"))
        .await
        .assert_invalid(&["current_password"]);
    app.put("/settings/password")
        .acting_as(&user)
        .json(change(PASSWORD, "weak", "weak"))
        .await
        .assert_invalid(&["password"]);
    app.put("/settings/password")
        .acting_as(&user)
        .json(change(PASSWORD, "N3wPassw0rdA", "different"))
        .await
        .assert_invalid(&["password"]);

    Ok(())
}

#[laravel::test]
async fn changing_the_password_signs_out_every_other_session(app: Application) -> laravel::Result<()> {
    administrator().await?;
    let login = || {
        app.post("/login")
            .form([("email", "ada@example.com"), ("password", PASSWORD)])
    };
    let here = login().await;
    let elsewhere = login().await;

    let changed = app
        .put("/settings/password")
        .with_cookies_from(&here)
        .from("/settings/security")
        .json(json!({
            "current_password": PASSWORD,
            "password": "N3wPassw0rdA",
            "password_confirmation": "N3wPassw0rdA",
        }))
        .await;
    changed.assert_redirect_to("/settings/security");

    app.get("/settings/security")
        .with_cookies_from(&changed)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Settings/Security")
        .flash("toast", toast("success", "Password updated."))
        .etc();
    app.get("/dashboard")
        .with_cookies_from(&elsewhere)
        .await
        .assert_redirect_to("/login");

    Ok(())
}

// 16.2 and 17.4: delete account

#[laravel::test]
async fn deleting_the_account_asks_for_the_password_first(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let disk = storage::fake("backups")?;
    account_with_a_snapshot(&disk).await?;

    app.delete("/settings/profile")
        .acting_as(&user)
        .json(json!({ "password": "wrong-Passw0rd" }))
        .await
        .assert_invalid(&["password"]);

    assert!(User::find(user.id).await?.is_some());
    assert_eq!(Connection::query().count().await?, 1);
    assert_eq!(files(&disk).await, 1);

    Ok(())
}

#[laravel::test]
async fn deleting_the_account_erases_everything_and_reopens_registration(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let disk = storage::fake("backups")?;
    account_with_a_snapshot(&disk).await?;
    create!(ProviderConfiguration::factory() { provider: "mal" }).await?;
    create!(ProviderConfiguration::factory() { provider: "anilist" }).await?;
    Setting::put("timezone", Some(json!("Asia/Tokyo"))).await?;
    Setting::put("list_view", Some(json!("full"))).await?;

    app.delete("/settings/profile")
        .acting_as(&user)
        .json(json!({ "password": PASSWORD }))
        .await
        .assert_redirect_to("/");

    assert!(User::find(user.id).await?.is_none());
    assert!(User::registration_open().await?);
    assert_eq!(Connection::query().count().await?, 0);
    assert_eq!(Snapshot::query().count().await?, 0);
    assert_eq!(files(&disk).await, 0);
    // No client secret is left for whoever registers next, and Anica's public client id stays.
    assert!(stored("mal").await?.is_none());
    assert!(stored("anilist").await?.is_none());
    assert!(stored("anica").await?.is_some());
    assert_eq!(BackupSettings::load().await?.timezone, "UTC");
    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Paginated);

    Ok(())
}

#[laravel::test]
async fn a_running_backup_stops_the_deletion_and_keeps_the_login(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    let disk = storage::fake("backups")?;
    let connection = account_with_a_snapshot(&disk).await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    app.delete("/settings/profile")
        .acting_as(&user)
        .json(json!({ "password": PASSWORD }))
        .await
        .assert_invalid_messages(&[(
            "erase",
            "A backup of Anica · ada is running, so nothing more was deleted and your login is kept. Try again when it has finished.",
        )]);

    assert!(User::find(user.id).await?.is_some());
    assert_eq!(Connection::query().count().await?, 1);

    Ok(())
}

// 16.4 Backups settings

fn backups_form() -> serde_json::Value {
    json!({
        "timezone": "Europe/Berlin",
        "schedule": "monthly",
        "keep_last": 10,
        "max_age_days": 90,
        "report_status": true,
    })
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_new_installation_shows_the_documented_defaults(app: Application) -> laravel::Result<()> {
    app.get("/settings/backups")
        .await
        .assert_inertia()
        .component("Settings/Backups")
        .equals(
            "settings",
            json!({
                "timezone": "UTC",
                "schedule": "weekly",
                "keepLast": 3,
                "maxAgeDays": null,
                "reportStatus": false,
                "historyMonths": 12,
                "historyMonthChoices": [3, 4, 12],
            }),
        )
        .has_count("accountsToReconnect", 0)
        .equals("erasure", json!({ "accounts": 0, "snapshots": 0, "storageBytes": 0 }))
        .etc();

    Ok(())
}

#[laravel::test]
async fn with_accounts_the_page_has_no_erase_section(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;

    app.get("/settings/backups")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("erasure", json!(null))
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn saving_stores_every_setting_and_confirms(app: Application) -> laravel::Result<()> {
    app.patch("/settings/backups")
        .from("/settings/backups")
        .json(backups_form())
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Backup settings saved."))
        .equals("settings.timezone", "Europe/Berlin")
        .equals("settings.keepLast", 10)
        .equals("settings.reportStatus", true)
        .etc();

    let settings = BackupSettings::load().await?;
    assert_eq!(settings.default_max_age_days, Some(90));
    assert!(settings.reports_status_to_anica);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_emptied_keep_last_keeps_every_snapshot_from_then_on(app: Application) -> laravel::Result<()> {
    app.patch("/settings/backups")
        .json(json!({ "timezone": "UTC", "schedule": "weekly", "keep_last": null, "max_age_days": null }))
        .await
        .assert_redirect();

    let settings = BackupSettings::load().await?;
    assert_eq!(settings.default_keep_last, None);
    assert_eq!(settings.default_max_age_days, None);
    assert!(!settings.reports_status_to_anica);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn invalid_backup_settings_are_refused_and_nothing_is_stored(app: Application) -> laravel::Result<()> {
    for (field, value) in [
        ("timezone", json!("Mars/Olympus")),
        ("schedule", json!("daily")),
        ("keep_last", json!(0)),
        ("keep_last", json!(100_001)),
        ("max_age_days", json!(0)),
        ("max_age_days", json!(36_501)),
    ] {
        let mut form = backups_form();
        form[field] = value;

        app.patch("/settings/backups").json(form).await.assert_unprocessable();
    }

    assert_eq!(Setting::query().count().await?, 0);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_new_timezone_moves_only_the_accounts_that_follow_it(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-12-03T10:00:00Z".parse::<Timestamp>().unwrap());
    let mut follower = anica_connection().await?;
    let mut own = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "7",
        username: "grace",
        schedule_timezone: "America/New_York",
    })
    .await?;
    let mut manual = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "8",
        username: "manual",
        schedule: app::support::BackupSchedule::Manual,
    })
    .await?;
    let mut disconnected = create!(Connection::factory() {
        provider: "anica",
        provider_user_id: "9",
        username: "gone",
        status: ConnectionStatus::Disconnected,
    })
    .await?;
    for connection in [&mut follower, &mut own, &mut manual] {
        reschedule(connection).await?;
    }
    let _ = &mut disconnected;
    let before = |connection: &Connection| connection.next_backup_at;
    let (follower_before, own_before) = (before(&follower), before(&own));
    assert!(follower_before.is_some());

    app.patch("/settings/backups")
        .json(json!({ "timezone": "Asia/Tokyo", "schedule": "weekly", "keep_last": 3, "max_age_days": null }))
        .await
        .assert_redirect();

    let reload = |connection: &Connection| Connection::find_or_fail(connection.id);
    assert_ne!(reload(&follower).await?.next_backup_at, follower_before);
    assert_eq!(reload(&own).await?.next_backup_at, own_before);
    assert_eq!(reload(&manual).await?.next_backup_at, None);
    assert_eq!(reload(&disconnected).await?.next_backup_at, None);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn anica_accounts_without_the_status_scope_are_listed_to_reconnect(app: Application) -> laravel::Result<()> {
    let old = anica_connection().await?;
    let current =
        create!(Connection::factory() { provider: "anica", provider_user_id: "7", username: "grace" }).await?;
    update!(app::models::Credential::query().filter(app::models::Credential::connection_id.eq(old.id)) {
        scopes: laravel::db::Json(vec!["public:read".to_owned(), "account:read".to_owned()])
    })
    .await?;
    create!(app::models::Credential::factory() {
        connection: &current,
        scopes: laravel::db::Json(vec!["public:read".to_owned(), "anicpy:status".to_owned()]),
    })
    .await?;

    app.get("/settings/backups")
        .await
        .assert_inertia()
        .has_count("accountsToReconnect", 1)
        .equals("accountsToReconnect.0.username", "ada")
        .etc();

    Ok(())
}

// 17.4 Erase all data (accounts off)

#[laravel::test(app = app::testing::create_without_accounts)]
async fn deleting_all_data_starts_over(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    account_with_a_snapshot(&disk).await?;
    disk.put("leftover/old.json.gz", b"x".as_slice()).await?;
    create!(ProviderConfiguration::factory() { provider: "mal" }).await?;
    DeviceAuthorization::factory().create().await?;
    Setting::put("timezone", Some(json!("Asia/Tokyo"))).await?;
    Setting::put("list_view", Some(json!("full"))).await?;

    app.delete("/settings/data")
        .from("/settings/backups")
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "All data was deleted."))
        .etc();

    assert_eq!(Connection::query().count().await?, 0);
    assert_eq!(DeviceAuthorization::query().count().await?, 0);
    assert_eq!(files(&disk).await, 0);
    assert!(stored("mal").await?.is_none());
    assert!(stored("anica").await?.is_some());
    assert_eq!(Setting::query().count().await?, 0);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_running_backup_leaves_the_settings_alone_so_a_second_try_finishes(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let connection = account_with_a_snapshot(&disk).await?;
    Setting::put("timezone", Some(json!("Asia/Tokyo"))).await?;
    let lock = cache::lock(&format!("backup:connection:{}", connection.uuid), 60.seconds())?;
    assert!(lock.acquire().await?);

    app.delete("/settings/data")
        .from("/settings/backups")
        .follow_redirects()
        .await
        .assert_inertia()
        .flash(
            "toast",
            toast(
                "danger",
                "A backup of Anica · ada is running, so nothing more was deleted. Try again when it has finished.",
            ),
        )
        .etc();

    assert_eq!(Connection::query().count().await?, 1);
    assert_eq!(BackupSettings::load().await?.timezone, "Asia/Tokyo");

    lock.release().await?;
    app.delete("/settings/data").await.assert_redirect();
    assert_eq!(Connection::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn with_accounts_deleting_all_data_is_forbidden(app: Application) -> laravel::Result<()> {
    let user = administrator().await?;
    anica_connection().await?;

    app.delete("/settings/data").acting_as(&user).await.assert_forbidden();
    assert_eq!(Connection::query().count().await?, 1);

    Ok(())
}

// 16.5 Appearance

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_list_display_is_saved_the_moment_it_changes(app: Application) -> laravel::Result<()> {
    app.get("/settings/appearance")
        .await
        .assert_inertia()
        .component("Settings/Appearance")
        .equals("listView", "paginated")
        .equals("titleLanguage", "romaji")
        .etc();

    app.patch("/settings/appearance")
        .from("/settings/appearance")
        .json(json!({ "list_view": "full", "title_language": "japanese" }))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "List display saved."))
        .equals("listView", "full")
        .equals("titleLanguage", "japanese")
        .etc();

    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Full);
    assert_eq!(DisplaySettings::load().await?.title_language, TitleLanguage::Japanese);

    app.patch("/settings/appearance")
        .json(json!({ "list_view": "everything", "title_language": "romaji" }))
        .await
        .assert_unprocessable();
    app.patch("/settings/appearance")
        .json(json!({ "list_view": "full", "title_language": "klingon" }))
        .await
        .assert_unprocessable();
    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Full);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_entries_per_page_are_chosen_among_the_offered_sizes(app: Application) -> laravel::Result<()> {
    app.get("/settings/appearance")
        .await
        .assert_inertia()
        .equals("pageSize", 25)
        .equals("pageSizes", json!([25, 50, 100]))
        .etc();

    app.patch("/settings/appearance")
        .json(json!({ "page_size": 50 }))
        .await
        .assert_redirect();
    assert_eq!(DisplaySettings::load().await?.page_size, 50);

    app.patch("/settings/appearance")
        .json(json!({ "page_size": 30 }))
        .await
        .assert_unprocessable();
    assert_eq!(DisplaySettings::load().await?.page_size, 50);

    // Changing something else leaves the size alone.
    app.patch("/settings/appearance")
        .json(json!({ "list_view": "full" }))
        .await
        .assert_redirect();
    assert_eq!(DisplaySettings::load().await?.page_size, 50);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn changing_one_display_setting_keeps_the_other(app: Application) -> laravel::Result<()> {
    app.patch("/settings/appearance")
        .json(json!({ "title_language": "english" }))
        .await
        .assert_redirect();
    app.patch("/settings/appearance")
        .json(json!({ "list_view": "full" }))
        .await
        .assert_redirect();

    let settings = DisplaySettings::load().await?;
    assert_eq!(settings.list_view, ListView::Full);
    assert_eq!(settings.title_language, TitleLanguage::English);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_synchronization_history_is_kept_for_twelve_months_until_another_choice_is_saved(
    app: Application,
) -> laravel::Result<()> {
    app.get("/settings/backups")
        .await
        .assert_inertia()
        .equals("settings.historyMonths", 12)
        .equals("settings.historyMonthChoices", json!([3, 4, 12]))
        .etc();

    let mut form = backups_form();
    form["history_months"] = json!(4);
    app.patch("/settings/backups").json(form).await.assert_redirect();
    assert_eq!(BackupSettings::load().await?.history_months, 4);

    // A form that leaves it out keeps what was chosen.
    app.patch("/settings/backups")
        .json(backups_form())
        .await
        .assert_redirect();
    assert_eq!(BackupSettings::load().await?.history_months, 4);

    let mut form = backups_form();
    form["history_months"] = json!(5);
    app.patch("/settings/backups")
        .json(form)
        .follow_redirects()
        .await
        .assert_invalid_messages(&[("history_months", "Choose 3, 4 or 12 months.")]);
    assert_eq!(BackupSettings::load().await?.history_months, 4);

    Ok(())
}
