use app::actions::administrator;
use app::models::User;
use laravel::db;
use laravel::hash::Password;
use laravel::model::create;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;

const PASSWORD: &str = "Passw0rdOK";

async fn administrator_with(email: &str) -> laravel::Result<User> {
    create!(User::factory() { email: email, password: PASSWORD }).await
}

fn registration<'a>(email: &'a str, password: &'a str, confirmation: &'a str) -> [(&'a str, &'a str); 4] {
    [
        ("name", "Ada Lovelace"),
        ("email", email),
        ("password", password),
        ("password_confirmation", confirmation),
    ]
}

async fn failed_login(app: &Application, email: &str) -> TestResponse {
    app.post("/login")
        .from("/login")
        .form([("email", email), ("password", "wrong-Passw0rd")])
        .await
}

// 4.1 Guard and route protection

#[laravel::test]
async fn guests_are_sent_to_the_login_page_from_every_protected_route(app: Application) {
    let pages = [
        "/dashboard",
        "/connections",
        "/connections/myanimelist",
        "/connections/anilist",
        "/oauth/mal/callback?code=abc&state=xyz",
        "/anime-list",
        "/manga-list",
        "/snapshots",
        "/snapshots/compare",
        "/sync-history",
        "/settings",
        "/settings/profile",
        "/settings/security",
        "/settings/backups",
        "/settings/appearance",
        "/settings/logs",
    ];

    for uri in pages {
        app.get(uri).await.assert_redirect_to("/login");
    }

    app.post("/logout").await.assert_redirect_to("/login");
}

#[laravel::test]
async fn the_home_page_sends_guests_to_the_login_and_the_administrator_to_the_dashboard(
    app: Application,
) -> laravel::Result<()> {
    app.get("/").await.assert_redirect_to("/login");

    let user = administrator_with("admin@example.com").await?;

    app.get("/").acting_as(&user).await.assert_redirect_to("/dashboard");

    Ok(())
}

#[laravel::test]
async fn a_signed_in_administrator_is_sent_away_from_the_guest_pages(app: Application) -> laravel::Result<()> {
    let user = administrator_with("admin@example.com").await?;

    for uri in ["/login", "/register"] {
        app.get(uri).acting_as(&user).await.assert_redirect_to("/dashboard");
    }

    Ok(())
}

// 4.2 Accounts-disabled mode

#[laravel::test(app = app::testing::create_without_accounts)]
async fn without_accounts_everyone_is_the_administrator(app: Application) {
    app.get("/").await.assert_redirect_to("/dashboard");
    app.get("/dashboard").await.assert_ok();
    app.get("/connections").await.assert_ok();
    app.get("/settings").await.assert_redirect_to("/settings/backups");
    app.get("/settings/backups").await.assert_ok();
    app.get("/oauth/mal/callback?code=abc&state=xyz")
        .await
        .assert_redirect_to("/connections");
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn without_accounts_the_login_registration_and_account_pages_do_not_exist(app: Application) {
    for uri in ["/login", "/register", "/settings/profile", "/settings/security"] {
        app.get(uri).await.assert_not_found();
    }

    for uri in ["/login", "/register", "/logout"] {
        app.post(uri).await.assert_not_found();
    }
}

#[laravel::test]
async fn with_accounts_the_settings_page_opens_the_profile(app: Application) -> laravel::Result<()> {
    let user = administrator_with("admin@example.com").await?;

    app.get("/settings")
        .acting_as(&user)
        .await
        .assert_redirect_to("/settings/profile");

    Ok(())
}

// 4.3 Registration

#[laravel::test]
async fn registration_is_open_on_an_empty_database(app: Application) {
    app.get("/register")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Auth/Register");
}

#[laravel::test]
async fn registering_creates_the_one_administrator_and_signs_them_in(app: Application) -> laravel::Result<()> {
    app.post("/register")
        .form(registration("Ada@Example.com", PASSWORD, PASSWORD))
        .await
        .assert_redirect_to("/dashboard")
        .assert_authenticated();

    let users = User::all().await?;
    assert_eq!(users.len(), 1);
    assert_eq!(users[0].name, "Ada Lovelace");
    assert_eq!(users[0].email, "ada@example.com");

    let stored = db::query!("SELECT password FROM users").scalar::<String>().await?;
    assert_ne!(stored.as_deref(), Some(PASSWORD));

    Ok(())
}

#[laravel::test]
async fn registration_closes_once_the_administrator_exists(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    app.get("/register").await.assert_not_found();
    app.post("/register")
        .form(registration("second@example.com", PASSWORD, PASSWORD))
        .await
        .assert_not_found();

    assert_eq!(User::all().await?.len(), 1);

    Ok(())
}

#[laravel::test]
async fn the_loser_of_a_registration_race_is_not_found(_app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    let error = administrator::register("Second", "second@example.com", &Password::from(PASSWORD))
        .await
        .expect_err("a second administrator cannot be created");

    assert_eq!(error.status(), 404);
    assert_eq!(User::all().await?.len(), 1);

    Ok(())
}

#[laravel::test]
async fn registration_validates_each_field(app: Application) {
    app.post("/register")
        .form([
            ("name", ""),
            ("email", "not-an-email"),
            ("password", PASSWORD),
            ("password_confirmation", "Different1Pass"),
        ])
        .await
        .assert_invalid(&["name", "email", "password"])
        .assert_invalid_messages(&[("email", "valid email address")]);
}

#[laravel::test]
async fn passwords_need_eight_characters_mixed_case_and_a_number(app: Application) {
    let weak = [
        ("Short1a", "at least 8 characters"),
        ("alllowercase1", "uppercase"),
        ("ALLUPPERCASE1", "lowercase"),
        ("NoNumbersHere", "number"),
    ];

    for (password, message) in weak {
        app.post("/register")
            .form(registration("ada@example.com", password, password))
            .await
            .assert_invalid_messages(&[("password", message)]);
    }

    app.post("/register")
        .form(registration("ada@example.com", "Passw0rd", "Passw0rd"))
        .await
        .assert_valid(&["password"]);
}

#[laravel::test]
async fn a_failed_registration_keeps_the_name_and_email_but_never_the_passwords(app: Application) {
    app.post("/register")
        .from("/register")
        .form(registration("not-an-email", PASSWORD, PASSWORD))
        .await
        .assert_redirect_back_with_errors(&["email"])
        .assert_session_has_input("name", "Ada Lovelace")
        .assert_session_has_input("email", "not-an-email")
        .assert_session_missing_input("password")
        .assert_session_missing_input("password_confirmation");

    assert_eq!(User::all().await.unwrap().len(), 0);
}

// 4.4 Login and logout

#[laravel::test]
async fn the_login_page_offers_registration_only_while_it_is_open(app: Application) -> laravel::Result<()> {
    app.get("/login")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Auth/Login")
        .equals("canRegister", true);

    administrator_with("admin@example.com").await?;

    app.get("/login")
        .await
        .assert_inertia()
        .component("Auth/Login")
        .equals("canRegister", false);

    Ok(())
}

#[laravel::test]
async fn the_administrator_logs_in_with_an_email_and_password(app: Application) -> laravel::Result<()> {
    let user = administrator_with("admin@example.com").await?;

    let response = app
        .post("/login")
        .form([("email", "Admin@Example.com"), ("password", PASSWORD)])
        .await;

    response.assert_redirect_to("/dashboard").assert_authenticated_as(&user);

    app.get("/dashboard").with_cookies_from(&response).await.assert_ok();

    Ok(())
}

#[laravel::test]
async fn a_login_returns_to_the_page_the_guest_asked_for(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    let guest = app.get("/connections").await;
    guest.assert_redirect_to("/login");

    app.post("/login")
        .with_cookies_from(&guest)
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_redirect_to("/connections");

    Ok(())
}

#[laravel::test]
async fn wrong_credentials_go_back_to_the_form_with_the_email_kept(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    app.post("/login")
        .from("/login")
        .form([("email", "admin@example.com"), ("password", "wrong-Passw0rd")])
        .await
        .assert_redirect_back_with_errors(&["email"])
        .assert_invalid_messages(&[("email", "These credentials do not match our records.")])
        .assert_session_has_input("email", "admin@example.com")
        .assert_session_missing_input("password")
        .assert_guest();

    Ok(())
}

#[laravel::test]
async fn remember_me_issues_a_remember_token(app: Application) -> laravel::Result<()> {
    let user = administrator_with("admin@example.com").await?;

    app.post("/login")
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_authenticated();
    assert!(User::find_or_fail(user.id).await?.remember_token.is_none());

    app.post("/login")
        .form([
            ("email", "admin@example.com"),
            ("password", PASSWORD),
            ("remember", "on"),
        ])
        .await
        .assert_authenticated();
    assert!(User::find_or_fail(user.id).await?.remember_token.is_some());

    Ok(())
}

#[laravel::test]
async fn the_sixth_failed_attempt_in_a_minute_is_throttled(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    for _ in 0..5 {
        failed_login(&app, "admin@example.com").await.assert_guest();
    }

    app.post("/login")
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_status(429)
        .assert_header_contains("retry-after", "")
        .assert_guest();

    app.travel(2.minutes());

    app.post("/login")
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_authenticated();

    Ok(())
}

#[laravel::test]
async fn the_throttle_is_kept_per_email_and_address(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    for _ in 0..5 {
        failed_login(&app, "admin@example.com").await;
    }

    failed_login(&app, "admin@example.com").await.assert_status(429);

    failed_login(&app, "other@example.com")
        .await
        .assert_redirect_back_with_errors(&["email"]);

    app.post("/login")
        .with_ip([203, 0, 113, 7])
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_authenticated();

    Ok(())
}

#[laravel::test]
async fn a_successful_login_clears_the_failures(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    for _ in 0..4 {
        failed_login(&app, "admin@example.com").await.assert_guest();
    }

    app.post("/login")
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_authenticated();

    for _ in 0..5 {
        failed_login(&app, "admin@example.com")
            .await
            .assert_redirect_back_with_errors(&["email"]);
    }

    failed_login(&app, "admin@example.com").await.assert_status(429);

    Ok(())
}

#[laravel::test]
async fn a_login_without_the_csrf_token_from_another_site_is_rejected(app: Application) -> laravel::Result<()> {
    administrator_with("admin@example.com").await?;

    app.post("/login")
        .header("sec-fetch-site", "cross-site")
        .form([("email", "admin@example.com"), ("password", PASSWORD)])
        .await
        .assert_status(419)
        .assert_guest();

    Ok(())
}

#[laravel::test]
async fn logging_out_returns_to_the_home_page_as_a_guest(app: Application) -> laravel::Result<()> {
    let user = administrator_with("admin@example.com").await?;

    app.post("/logout")
        .acting_as(&user)
        .await
        .assert_redirect_to("/")
        .assert_guest();

    Ok(())
}
