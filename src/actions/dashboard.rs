//! What the dashboard shows. Spec: `docu/routes/dashboard.md`.

use std::collections::HashMap;

use laravel::time::Timestamp;
use serde::Serialize;

use crate::actions::backups::{connection_health, enabled_lists};
use crate::constants::DASHBOARD_RECENT_RUNS;
use crate::models::{BackupRun, Connection, ConnectionList, ListVersion, Snapshot};
use crate::services::scheduling::{SchedulerHeartbeat, SchedulerStatus};
use crate::support::{AccountLabel, ConnectionStatus, MediaType, RunStatus, Trigger};

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Stats {
    pub accounts: usize,
    pub needs_attention: usize,
    pub snapshots: u64,
    pub storage_bytes: u64,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Scheduler {
    pub status: SchedulerStatus,
    pub last_report: Option<Timestamp>,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Account {
    pub id: String,
    #[serde(flatten)]
    pub label: AccountLabel,
    pub status: ConnectionStatus,
    pub health: &'static str,
    pub health_detail: Option<String>,
    #[serde(skip)]
    pub needs_attention: bool,
    pub lists: Vec<MediaType>,
    /// A new account that supplies several lists is not backed up until the administrator picks which.
    pub needs_list_choice: bool,
    pub last_sync: Option<Timestamp>,
    pub last_change: Option<Timestamp>,
    pub next_backup: Option<Timestamp>,
    pub latest_versions: Vec<LatestVersion>,
}

#[derive(Debug, Serialize)]
pub struct LatestVersion {
    pub media: MediaType,
    pub version: u32,
    pub entries: u32,
}

#[derive(Debug, Serialize)]
pub struct Changes {
    pub added: u32,
    pub removed: u32,
    pub updated: u32,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Run {
    pub id: i64,
    pub account: AccountLabel,
    /// Only when the account backs up more than one list, so the row can say which.
    pub media: Option<MediaType>,
    pub trigger: Trigger,
    pub status: RunStatus,
    pub started_at: Timestamp,
    pub error: Option<String>,
    pub changes: Option<Changes>,
}

impl Stats {
    pub async fn load(accounts: &[Account]) -> laravel::Result<Self> {
        Ok(Self {
            accounts: accounts.len(),
            needs_attention: accounts.iter().filter(|account| account.needs_attention).count(),
            snapshots: Snapshot::query().count().await?,
            storage_bytes: Snapshot::query()
                .sum(Snapshot::size_bytes)
                .await?
                .map_or(0, |bytes: i64| bytes.cast_unsigned()),
        })
    }
}

/// Showing the status records that somebody is watching, which is what lets a silent scheduler turn red.
pub async fn scheduler() -> laravel::Result<Scheduler> {
    SchedulerHeartbeat::observe().await?;

    Ok(Scheduler {
        status: SchedulerHeartbeat::status().await?,
        last_report: SchedulerHeartbeat::last_report().await?,
    })
}

/// One card per account that is not disconnected, by provider and then username.
pub async fn accounts() -> laravel::Result<Vec<Account>> {
    let connections = Connection::query()
        .filter(Connection::status.ne(ConnectionStatus::Disconnected))
        .order_by(Connection::provider)
        .order_by(Connection::username)
        .get()
        .await?;
    let mut accounts = Vec::with_capacity(connections.len());

    for connection in &connections {
        accounts.push(account(connection).await?);
    }

    Ok(accounts)
}

async fn account(connection: &Connection) -> laravel::Result<Account> {
    let health = connection_health(connection).await?;
    let mut lists = Vec::new();
    let mut latest_versions = Vec::new();

    for list in enabled_lists(connection).await? {
        let version = match list.current_version_id {
            Some(id) => ListVersion::find(id).await?,
            None => None,
        };

        if let Some(version) = version {
            lists.push(list.media_type);
            latest_versions.push(LatestVersion {
                media: list.media_type,
                version: version.version_number,
                entries: version.entry_count,
            });
        }
    }

    Ok(Account {
        id: connection.uuid.to_string(),
        label: connection.into(),
        status: connection.status,
        health: health.key,
        health_detail: health.detail,
        needs_attention: health.needs_attention,
        lists,
        needs_list_choice: connection.lists_chosen_at.is_none() && connection.status == ConnectionStatus::Connected,
        last_sync: connection.last_synced_at,
        last_change: connection.last_changed_at,
        next_backup: connection.next_backup_at,
        latest_versions,
    })
}

/// The newest runs of every connection, disconnected ones included.
pub async fn recent_runs() -> laravel::Result<Vec<Run>> {
    let runs = BackupRun::query()
        .order_by(BackupRun::started_at.desc())
        .order_by(BackupRun::id.desc())
        .limit(DASHBOARD_RECENT_RUNS as u64)
        .get()
        .await?;

    let ids: Vec<i64> = runs.iter().map(|run| run.connection_id).collect();
    let connections: HashMap<i64, Connection> = Connection::query()
        .filter(Connection::id.is_in(ids.clone()))
        .get()
        .await?
        .into_iter()
        .map(|connection| (connection.id, connection))
        .collect();

    let mut list_counts: HashMap<i64, usize> = HashMap::new();

    for list in ConnectionList::query()
        .filter(ConnectionList::connection_id.is_in(ids))
        .filter(ConnectionList::enabled.eq(true))
        .get()
        .await?
    {
        *list_counts.entry(list.connection_id).or_default() += 1;
    }

    Ok(runs
        .into_iter()
        .filter_map(|run| {
            let connection = connections.get(&run.connection_id)?;
            let completed = run.status == RunStatus::Completed;

            Some(Run {
                id: run.id,
                account: connection.into(),
                media: (list_counts.get(&run.connection_id).copied().unwrap_or(0) > 1).then_some(run.media_type),
                trigger: run.trigger,
                status: run.status,
                started_at: run.started_at,
                error: run.error,
                changes: completed.then_some(Changes {
                    added: run.added_count,
                    removed: run.removed_count,
                    updated: run.updated_count,
                }),
            })
        })
        .collect())
}
