use laravel::time::Timestamp;
use serde::Serialize;

use crate::constants::DEAD_RUN_AFTER;
use crate::models::{BackupRun, Connection};
use crate::support::{ConnectionStatus, MediaType, RunStatus};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum HealthColor {
    Amber,
    Zinc,
    Red,
    Blue,
    Green,
}

/// How a connection is doing, derived from its status and the latest run of each list. Never stored.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ConnectionHealth {
    /// What the front end switches on.
    pub key: &'static str,
    pub label: &'static str,
    pub color: HealthColor,
    pub needs_attention: bool,
    pub detail: Option<String>,
}

impl ConnectionHealth {
    fn new(label: &'static str, color: HealthColor, needs_attention: bool, detail: Option<String>) -> Self {
        let key = match label {
            "Needs reauthorization" => "needs_reauthorization",
            "Disconnected" => "disconnected",
            "Last backup failed" => "last_backup_failed",
            "Backing up" => "backing_up",
            "Waiting for first backup" => "waiting_for_first_backup",
            _ => "healthy",
        };

        Self {
            key,
            label,
            color,
            needs_attention,
            detail,
        }
    }
}

pub async fn connection_health(connection: &Connection) -> laravel::Result<ConnectionHealth> {
    let runs = latest_runs(connection).await?;

    Ok(derive_health(connection, &runs, laravel::now().timestamp()))
}

/// The run with the highest id per list: a failure that a later run of the same list recovered from isn't shown.
pub async fn latest_runs(connection: &Connection) -> laravel::Result<Vec<BackupRun>> {
    let mut runs = Vec::new();

    for media_type in MediaType::ALL {
        let latest = BackupRun::query()
            .filter(BackupRun::connection_id.eq(connection.id))
            .filter(BackupRun::media_type.eq(media_type))
            .latest(BackupRun::id)
            .first()
            .await?;

        runs.extend(latest);
    }

    Ok(runs)
}

/// The health rules, in priority order. `latest_runs` holds at most one run per list.
pub fn derive_health(connection: &Connection, latest_runs: &[BackupRun], now: Timestamp) -> ConnectionHealth {
    match connection.status {
        ConnectionStatus::ReauthorizationRequired => {
            return ConnectionHealth::new(
                "Needs reauthorization",
                HealthColor::Amber,
                true,
                Some(
                    "The provider no longer accepts this account's authorization. Reconnect the account to resume backups. Backups already stored are kept."
                        .to_owned(),
                ),
            );
        }
        ConnectionStatus::Disconnected => {
            return ConnectionHealth::new(
                "Disconnected",
                HealthColor::Zinc,
                false,
                Some(
                    "Backups are stopped. Reconnect the account to resume them. Backups already stored are kept."
                        .to_owned(),
                ),
            );
        }
        ConnectionStatus::Connected => {}
    }

    let failed = latest_runs
        .iter()
        .filter(|run| run.status == RunStatus::Failed)
        .max_by_key(|run| (run.started_at, run.id));

    if let Some(run) = failed {
        let reason = run.error.clone().unwrap_or_else(|| "The backup failed.".to_owned());
        let detail = if latest_runs.len() > 1 {
            format!("{}: {reason}", run.media_type.label())
        } else {
            reason
        };

        return ConnectionHealth::new("Last backup failed", HealthColor::Red, true, Some(detail));
    }

    let recently_started =
        |run: &&BackupRun| now.as_second() - run.started_at.as_second() < DEAD_RUN_AFTER.as_secs().cast_signed();

    if latest_runs
        .iter()
        .filter(|run| run.status == RunStatus::Running)
        .any(|run| recently_started(&run))
    {
        return ConnectionHealth::new("Backing up", HealthColor::Blue, false, None);
    }

    if connection.last_synced_at.is_none() {
        return ConnectionHealth::new("Waiting for first backup", HealthColor::Zinc, false, None);
    }

    ConnectionHealth::new("Healthy", HealthColor::Green, false, None)
}
