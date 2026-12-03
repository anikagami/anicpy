mod support;

use app::jobs::RunBackup;
use app::models::{BackupRun, Connection, ConnectionList, User};
use app::support::{ConnectionStatus, RunStatus, Trigger};
use laravel::model::{create, update};
use laravel::queue;
use laravel::storage;
use laravel::testing::prelude::*;
use laravel::time::ToSpan;

const PASSWORD: &str = "Passw0rdOK";

async fn administrator() -> laravel::Result<User> {
    create!(User::factory() { name: "Ada", email: "ada@example.com", password: PASSWORD }).await
}

// 19.1 admin:provision

#[laravel::test]
async fn provisioning_asks_for_everything_and_creates_the_administrator(app: Application) -> laravel::Result<()> {
    app.command("admin:provision")
        .expects_question("Name", " Ada ")
        .expects_question("Email address", " Ada@Example.com ")
        .expects_password("Password", PASSWORD)
        .expects_password("Confirm password", PASSWORD)
        .await
        .assert_successful()
        .assert_error_output_contains("Administrator [ada@example.com] created. You can now log in.");

    let user = User::query().first().await?.unwrap();
    assert_eq!((user.name.as_str(), user.email.as_str()), ("Ada", "ada@example.com"));

    app.post("/login")
        .form([("email", "ada@example.com"), ("password", PASSWORD)])
        .await
        .assert_redirect_to("/dashboard");

    Ok(())
}

#[laravel::test]
async fn options_skip_their_prompts(app: Application) -> laravel::Result<()> {
    app.command("admin:provision --name=Ada --email=ada@example.com")
        .expects_password("Password", PASSWORD)
        .expects_password("Confirm password", PASSWORD)
        .await
        .assert_successful();

    assert_eq!(User::query().count().await?, 1);

    Ok(())
}

#[laravel::test]
async fn provisioning_refuses_when_an_administrator_exists(app: Application) -> laravel::Result<()> {
    administrator().await?;

    app.command("admin:provision --name=Bob --email=bob@example.com")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("An administrator already exists, so no further account can be created.");

    assert_eq!(User::query().count().await?, 1);

    Ok(())
}

#[laravel::test]
async fn provisioning_prints_each_validation_failure_and_creates_nothing(app: Application) -> laravel::Result<()> {
    app.command("admin:provision --name=Ada --email=not-an-email")
        .expects_password("Password", "weak")
        .expects_password("Confirm password", "different")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("email")
        .assert_error_output_contains("password");

    assert_eq!(User::query().count().await?, 0);

    Ok(())
}

// 19.2 password:reset

#[laravel::test]
async fn resetting_without_an_account_fails(app: Application) -> laravel::Result<()> {
    app.command("password:reset")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("There is no account yet.");

    Ok(())
}

#[laravel::test]
async fn the_only_account_is_chosen_without_asking_and_old_sessions_end(app: Application) -> laravel::Result<()> {
    administrator().await?;
    let login = app
        .post("/login")
        .form([("email", "ada@example.com"), ("password", PASSWORD)])
        .await;
    app.get("/dashboard").with_cookies_from(&login).await.assert_ok();

    app.command("password:reset")
        .expects_password("New password", "N3wPassw0rdA")
        .expects_password("Confirm new password", "N3wPassw0rdA")
        .await
        .assert_successful()
        .assert_error_output_contains("Setting a new password for Ada <ada@example.com>.")
        .assert_error_output_contains("The password was changed. You can now log in with it.");

    app.get("/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_redirect_to("/login");
    app.post("/login")
        .form([("email", "ada@example.com"), ("password", "N3wPassw0rdA")])
        .await
        .assert_redirect_to("/dashboard");

    Ok(())
}

#[laravel::test]
async fn several_accounts_need_an_email_and_an_unknown_one_fails(app: Application) -> laravel::Result<()> {
    administrator().await?;
    create!(User::factory() { name: "Bob", email: "bob@example.com", password: PASSWORD }).await?;

    app.command("password:reset")
        .expects_question("Email address", "BOB@example.com")
        .expects_password("New password", "N3wPassw0rdA")
        .expects_password("Confirm new password", "N3wPassw0rdA")
        .await
        .assert_successful()
        .assert_error_output_contains("Setting a new password for Bob <bob@example.com>.");

    app.command("password:reset --email=nobody@example.com")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("No account has the email address [nobody@example.com].");

    Ok(())
}

#[laravel::test]
async fn a_weak_or_unconfirmed_password_changes_nothing(app: Application) -> laravel::Result<()> {
    administrator().await?;

    app.command("password:reset")
        .expects_password("New password", "weak")
        .expects_password("Confirm new password", "weak")
        .await
        .assert_exit_code(1);
    app.command("password:reset")
        .expects_password("New password", "N3wPassw0rdA")
        .expects_password("Confirm new password", "N3wPassw0rdB")
        .await
        .assert_exit_code(1);

    app.post("/login")
        .form([("email", "ada@example.com"), ("password", PASSWORD)])
        .await
        .assert_redirect_to("/dashboard");

    Ok(())
}

// 19.3 backup:run

async fn connection(username: &str) -> laravel::Result<Connection> {
    create!(Connection::factory() { provider: "anica", username: username }).await
}

#[laravel::test]
async fn due_and_connection_exclude_each_other(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();

    app.command("backup:run --due --connection=x")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("Choose either --due or --connection, not both.");

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn due_queues_what_the_scheduler_would(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();

    app.command("backup:run --due")
        .await
        .assert_successful()
        .assert_error_output_contains("No due backups to queue.");

    create!(Connection::factory() {
        provider: "anica",
        schedule_time: "03:00",
        schedule_timezone: "Europe/Berlin",
        next_backup_at: laravel::now().timestamp().minus(1.minute()),
    })
    .await?;

    app.command("backup:run --due")
        .await
        .assert_successful()
        .assert_error_output_contains("Queued 1 due backup(s).");

    jobs.assert_pushed_where::<RunBackup>(|job| job.trigger == Trigger::Scheduled && !job.limited);

    Ok(())
}

#[laravel::test]
async fn one_connection_queues_limited_manual_jobs(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let ada = connection("ada").await?;

    app.command(&format!("backup:run --connection={}", ada.uuid))
        .await
        .assert_successful()
        .assert_error_output_contains("Queued a backup of ada.");

    jobs.assert_pushed_where::<RunBackup>(|job| job.trigger == Trigger::Manual && job.limited);

    Ok(())
}

#[laravel::test]
async fn an_unknown_or_unusable_connection_fails(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let mut disconnected = connection("ada").await?;
    update!(disconnected {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    let mut waiting = connection("bob").await?;
    update!(waiting {
        status: ConnectionStatus::ReauthorizationRequired
    })
    .await?;

    app.command("backup:run --connection=nope")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("There is no connection with the UUID nope.");
    app.command(&format!("backup:run --connection={}", disconnected.uuid))
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("ada cannot be backed up: the account is disconnected.");
    app.command(&format!("backup:run --connection={}", waiting.uuid))
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("bob cannot be backed up: waiting to be authorized again.");

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn a_limited_connection_is_refused_with_the_reason(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    let ada = connection("ada").await?;
    let mut list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(ada.id))
        .first()
        .await?
        .unwrap();
    update!(list {
        last_synced_at: laravel::now().timestamp().minus(1.hour())
    })
    .await?;

    app.command(&format!("backup:run --connection={}", ada.uuid))
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("limited to one every 24 hours");

    jobs.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn without_options_every_free_connected_account_is_queued_and_limited_ones_are_skipped(
    app: Application,
) -> laravel::Result<()> {
    let jobs = queue::fake();

    app.command("backup:run")
        .await
        .assert_successful()
        .assert_error_output_contains("No backups to queue.");

    connection("ada").await?;
    let recent = connection("bob").await?;
    let mut list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(recent.id))
        .first()
        .await?
        .unwrap();
    update!(list {
        last_synced_at: laravel::now().timestamp().minus(1.hour())
    })
    .await?;
    let mut gone = connection("cy").await?;
    update!(gone {
        status: ConnectionStatus::Disconnected
    })
    .await?;

    app.command("backup:run")
        .await
        .assert_successful()
        .assert_error_output_contains("Queued 1 backup(s).")
        .assert_error_output_contains("Skipped 1 account(s): backed up less than 24 hours ago");

    jobs.assert_pushed_times::<RunBackup>(1);

    Ok(())
}

// 19.3 backup:recover

#[laravel::test]
async fn recovery_reports_what_it_cleaned_up(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let ada = support::anica_connection().await?;
    create!(BackupRun {
        connection: &ada,
        trigger: Trigger::Scheduled,
        status: RunStatus::Running,
        started_at: laravel::now().minus(1.hour()),
    })
    .await?;

    app.command("backup:recover")
        .await
        .assert_successful()
        .assert_error_output_contains(
            "Failed 1 interrupted run(s), removed 0 temporary file(s) and 0 unindexed archive file(s).",
        )
        .assert_error_output_missing("Skipped");

    Ok(())
}

#[laravel::test]
async fn recovery_skips_a_connection_whose_backup_is_running(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("backups")?;
    let ada = support::anica_connection().await?;
    let lock = laravel::cache::lock(&format!("backup:connection:{}", ada.uuid), 1.minute())?;
    assert!(lock.acquire().await?);

    app.command("backup:recover")
        .await
        .assert_successful()
        .assert_error_output_contains("Skipped 1 with a backup running.");

    Ok(())
}
