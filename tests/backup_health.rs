use app::actions::backups::{HealthColor, connection_health, derive_health};
use app::models::{BackupRun, Connection};
use app::support::{ConnectionStatus, MediaType, RunStatus, Trigger};
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::{Dates, Timestamp, ToSpan};

fn now() -> Timestamp {
    "2026-12-02T10:00:00Z".parse().unwrap()
}

async fn connection(status: ConnectionStatus, synced: bool) -> laravel::Result<Connection> {
    create!(Connection::factory() {
        status: status,
        last_synced_at: synced.then(now),
    })
    .await
}

async fn run(
    connection: &Connection,
    media_type: MediaType,
    status: RunStatus,
    started: Timestamp,
    error: Option<&str>,
) -> laravel::Result<BackupRun> {
    create!(BackupRun {
        connection: connection,
        media_type: media_type,
        trigger: Trigger::Scheduled,
        status: status,
        started_at: started,
        error: error.map(str::to_owned),
    })
    .await
}

// 9.6 Connection health

#[laravel::test]
async fn a_flagged_account_needs_reauthorization_whatever_its_runs_say(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::ReauthorizationRequired, true).await?;
    run(&connection, MediaType::Anime, RunStatus::Failed, now(), Some("boom")).await?;

    let health = connection_health(&connection).await?;

    assert_eq!(
        (health.label, health.color, health.needs_attention),
        ("Needs reauthorization", HealthColor::Amber, true)
    );
    assert_eq!(
        health.detail.as_deref(),
        Some(
            "The provider no longer accepts this account's authorization. Reconnect the account to resume backups. Backups already stored are kept."
        )
    );

    Ok(())
}

#[laravel::test]
async fn a_disconnected_account_is_not_a_cause_for_attention(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Disconnected, true).await?;
    run(&connection, MediaType::Anime, RunStatus::Failed, now(), Some("boom")).await?;

    let health = connection_health(&connection).await?;

    assert_eq!(
        (health.label, health.color, health.needs_attention),
        ("Disconnected", HealthColor::Zinc, false)
    );
    assert_eq!(
        health.detail.as_deref(),
        Some("Backups are stopped. Reconnect the account to resume them. Backups already stored are kept.")
    );

    Ok(())
}

#[laravel::test]
async fn a_failed_latest_run_shows_its_error(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    run(
        &connection,
        MediaType::Anime,
        RunStatus::Failed,
        now(),
        Some("Anica responded with HTTP 500."),
    )
    .await?;

    let health = connection_health(&connection).await?;

    assert_eq!(
        (health.label, health.color, health.needs_attention),
        ("Last backup failed", HealthColor::Red, true)
    );
    assert_eq!(health.detail.as_deref(), Some("Anica responded with HTTP 500."));

    Ok(())
}

#[laravel::test]
async fn a_failure_without_text_has_a_fallback(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    run(&connection, MediaType::Anime, RunStatus::Failed, now(), None).await?;

    assert_eq!(
        connection_health(&connection).await?.detail.as_deref(),
        Some("The backup failed.")
    );

    Ok(())
}

#[laravel::test]
async fn with_several_lists_the_detail_names_the_list_and_the_latest_failure_wins(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    run(
        &connection,
        MediaType::Anime,
        RunStatus::Failed,
        now().minus(2.hours()),
        Some("older"),
    )
    .await?;
    run(
        &connection,
        MediaType::Manga,
        RunStatus::Failed,
        now().minus(1.hour()),
        Some("newer"),
    )
    .await?;

    assert_eq!(
        connection_health(&connection).await?.detail.as_deref(),
        Some("Manga: newer")
    );

    Ok(())
}

#[laravel::test]
async fn a_failure_that_a_later_run_of_the_same_list_recovered_from_is_not_shown(
    app: Application,
) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    run(
        &connection,
        MediaType::Anime,
        RunStatus::Failed,
        now().minus(2.hours()),
        Some("old failure"),
    )
    .await?;
    run(
        &connection,
        MediaType::Anime,
        RunStatus::Completed,
        now().minus(1.hour()),
        None,
    )
    .await?;

    assert_eq!(connection_health(&connection).await?.label, "Healthy");

    Ok(())
}

#[laravel::test]
async fn a_recent_running_run_is_backing_up_and_a_dead_one_says_nothing(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    let started = run(
        &connection,
        MediaType::Anime,
        RunStatus::Running,
        now().minus(14.minutes()),
        None,
    )
    .await?;

    let health = connection_health(&connection).await?;
    assert_eq!(
        (health.label, health.color, health.needs_attention, health.detail),
        ("Backing up", HealthColor::Blue, false, None)
    );

    app.travel(2.minutes());
    assert_eq!(connection_health(&connection).await?.label, "Healthy");
    let _ = started;

    Ok(())
}

#[laravel::test]
async fn an_account_that_never_synced_is_waiting_for_its_first_backup(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, false).await?;

    let health = connection_health(&connection).await?;

    assert_eq!(
        (health.label, health.color, health.needs_attention),
        ("Waiting for first backup", HealthColor::Zinc, false)
    );

    Ok(())
}

#[laravel::test]
async fn a_synced_account_without_trouble_is_healthy(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;
    run(&connection, MediaType::Anime, RunStatus::Completed, now(), None).await?;

    let health = connection_health(&connection).await?;

    assert_eq!(
        (health.label, health.color, health.needs_attention, health.detail),
        ("Healthy", HealthColor::Green, false, None)
    );

    Ok(())
}

#[laravel::test]
async fn the_rules_also_work_on_runs_already_in_hand(app: Application) -> laravel::Result<()> {
    app.travel_to(now());
    let connection = connection(ConnectionStatus::Connected, true).await?;

    assert_eq!(derive_health(&connection, &[], now()).label, "Healthy");

    Ok(())
}
