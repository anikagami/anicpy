use app::events::BackupFinished;
use app::jobs::ReportBackupStatus;
use app::listeners::queue_status_report;
use app::models::{BackupRun, Connection, Credential, Setting};
use app::support::{BackupSchedule, ConnectionStatus, RunStatus, Trigger};
use laravel::db::Json;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::queue;
use laravel::testing::prelude::*;
use laravel::time::{Dates, ToSpan};
use serde_json::json;

const ENDPOINT: &str = "api.anica.jp/v1/anicpy/status";

async fn reporting(on: bool) -> laravel::Result<()> {
    Setting::put("report_status_to_anica", Some(json!(on))).await
}

async fn anica(scopes: &[&str]) -> laravel::Result<Connection> {
    let connection = create!(Connection::factory() { provider: "anica", schedule: BackupSchedule::Weekly }).await?;

    create!(Credential::factory() {
        connection: &connection,
        token: "access",
        refresh_token: "refresh",
        expires_at: laravel::now().timestamp().plus(60.days()),
        scopes: Json(scopes.iter().map(|scope| (*scope).to_owned()).collect::<Vec<_>>()),
    })
    .await?;

    Ok(connection)
}

fn job(connection: &Connection, succeeded: bool) -> ReportBackupStatus {
    ReportBackupStatus {
        connection: connection.clone(),
        succeeded,
        schedule: connection.schedule,
    }
}

async fn finished(connection: &Connection, status: RunStatus) -> laravel::Result<BackupFinished> {
    let run = create!(BackupRun {
        connection: connection,
        trigger: Trigger::Scheduled,
        status: status,
        started_at: laravel::now(),
    })
    .await?;

    Ok(BackupFinished {
        connection: connection.clone(),
        run,
    })
}

// 20.1 Listener

#[laravel::test]
async fn a_finished_anica_backup_queues_a_report_while_the_setting_is_on(app: Application) -> laravel::Result<()> {
    let jobs = queue::fake();
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;

    app.listener(queue_status_report, finished(&connection, RunStatus::Completed).await?)
        .await?;
    app.listener(queue_status_report, finished(&connection, RunStatus::Failed).await?)
        .await?;

    jobs.assert_pushed_times::<ReportBackupStatus>(2);
    jobs.assert_pushed_where::<ReportBackupStatus>(|job| job.succeeded && job.schedule == BackupSchedule::Weekly);
    jobs.assert_pushed_where::<ReportBackupStatus>(|job| !job.succeeded);

    Ok(())
}

#[laravel::test]
async fn nothing_is_queued_when_the_setting_is_off_or_the_provider_is_not_anica(
    app: Application,
) -> laravel::Result<()> {
    let jobs = queue::fake();
    let connection = anica(&["anicpy:status"]).await?;

    app.listener(queue_status_report, finished(&connection, RunStatus::Completed).await?)
        .await?;

    reporting(true).await?;
    let other = create!(Connection::factory() { provider: "mal" }).await?;
    app.listener(queue_status_report, finished(&other, RunStatus::Completed).await?)
        .await?;

    jobs.assert_nothing_pushed();

    Ok(())
}

// 20.2 The job

#[laravel::test]
async fn a_completed_weekly_backup_sends_success_and_weekly_with_the_bearer_token(
    app: Application,
) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["account:read", "anicpy:status"]).await?;
    let http = client::fake().with(ENDPOINT, 204);

    app.job(job(&connection, true)).await.assert_succeeded();

    http.assert_sent_count(1);
    http.assert_sent(|request| {
        request.method() == "POST"
            && request.url() == "https://api.anica.jp/v1/anicpy/status"
            && request.has_header("authorization", "Bearer access")
            && request.has_header("accept", "application/json")
            && request.data() == json!({ "status": "success", "interval": "weekly" })
    });

    Ok(())
}

#[laravel::test]
async fn a_failed_run_and_every_schedule_are_named_as_anica_expects(app: Application) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;
    let http = client::fake().with(ENDPOINT, 200);

    for (schedule, interval) in [
        (BackupSchedule::Manual, "manual"),
        (BackupSchedule::EveryTwoWeeks, "biweekly"),
        (BackupSchedule::Monthly, "monthly"),
    ] {
        app.job(ReportBackupStatus {
            connection: connection.clone(),
            succeeded: false,
            schedule,
        })
        .await
        .assert_succeeded();

        http.assert_sent(|request| request.data() == json!({ "status": "failed", "interval": interval }));
    }

    Ok(())
}

#[laravel::test]
async fn the_job_sends_nothing_when_it_no_longer_applies(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    let connection = anica(&["anicpy:status"]).await?;

    app.job(job(&connection, true)).await.assert_succeeded();

    reporting(true).await?;
    let mut gone = connection.clone();
    update!(gone {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    app.job(job(&connection, true)).await.assert_succeeded();

    Connection::query()
        .filter(Connection::id.eq(connection.id))
        .delete()
        .await?;
    app.job(job(&connection, true)).await.assert_deleted();

    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn an_account_authorized_without_the_scope_is_dropped_without_a_request(app: Application) -> laravel::Result<()> {
    let http = client::fake().prevent_stray_requests();
    reporting(true).await?;
    let connection = anica(&["account:read"]).await?;

    app.job(job(&connection, true)).await.assert_succeeded();

    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn a_rejected_report_is_dropped_with_a_warning_and_not_retried(app: Application) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;

    for status in [400, 401, 403, 404, 422] {
        let http = client::fake().with(ENDPOINT, status);

        app.job(job(&connection, true)).await.assert_succeeded();

        http.assert_sent_count(1);
    }

    Ok(())
}

#[laravel::test]
async fn a_slow_or_unwell_anica_is_retried_after_30_120_and_600_seconds_then_dropped(
    app: Application,
) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;
    let _http = client::fake().with(ENDPOINT, 503);

    app.job(job(&connection, true))
        .attempt(1)
        .await
        .assert_released_after(30.seconds());
    app.job(job(&connection, true))
        .attempt(2)
        .await
        .assert_released_after(120.seconds());
    app.job(job(&connection, true))
        .attempt(3)
        .await
        .assert_released_after(600.seconds());
    app.job(job(&connection, true)).attempt(4).await.assert_succeeded();

    Ok(())
}

#[laravel::test]
async fn a_lost_connection_is_retried_like_a_server_error(app: Application) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;
    let _http = client::fake().with(ENDPOINT, client::failed_connection());

    app.job(job(&connection, true))
        .await
        .assert_released_after(30.seconds());

    Ok(())
}

#[laravel::test]
async fn too_many_requests_waits_as_long_as_anica_asks_within_one_and_900_seconds(
    app: Application,
) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;

    for (header, expected) in [("45", 45), ("0", 1), ("5000", 900)] {
        let _http = client::fake().with(ENDPOINT, client::response().status(429).header("retry-after", header));

        app.job(job(&connection, true))
            .await
            .assert_released_after(expected.seconds());
    }

    let _http = client::fake().with(ENDPOINT, 429);
    app.job(job(&connection, true))
        .await
        .assert_released_after(30.seconds());

    Ok(())
}

#[laravel::test]
async fn expired_credentials_that_cannot_be_renewed_drop_the_report_quietly(app: Application) -> laravel::Result<()> {
    reporting(true).await?;
    let connection = anica(&["anicpy:status"]).await?;
    let mut credential = Credential::query()
        .filter(Credential::connection_id.eq(connection.id))
        .first()
        .await?
        .unwrap();
    update!(credential {
        expires_at: laravel::now().timestamp().minus(1.day()),
        refresh_token: None
    })
    .await?;
    let http = client::fake().prevent_stray_requests();

    app.job(job(&connection, true)).await.assert_succeeded();

    http.assert_nothing_sent();

    Ok(())
}
