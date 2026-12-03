//! The synchronization history: every backup attempt with its outcome. Spec: `docu/routes/sync-history.md`.

use std::collections::HashMap;

use laravel::db;
use laravel::pagination::Paginator;
use laravel::time::{Dates, Timestamp, ToSpan};
use serde::Serialize;

use crate::actions::connections::find_by_uuid;
use crate::actions::snapshot_pages::Candidate;
use crate::constants::HISTORY_PAGE_SIZE;
use crate::models::{BackupRun, BackupSettings, Connection, ConnectionList, Snapshot};
use crate::support::{AccountLabel, ChangeSummary, MediaType, RunStatus, Trigger};

/// What the query string narrowed the history to. A value that names nothing real narrows nothing.
#[derive(Debug, Default, Clone, Serialize)]
pub struct Filters {
    pub connection: String,
    pub status: String,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SnapshotLink {
    pub connection: String,
    pub media: MediaType,
    pub version: u32,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Row {
    pub id: i64,
    pub account: AccountLabel,
    /// Only when the account backs up more than one list, so the row can say which.
    pub media: Option<MediaType>,
    pub trigger: Trigger,
    pub status: RunStatus,
    pub started_at: Timestamp,
    pub finished_at: Option<Timestamp>,
    pub error: Option<String>,
    pub changes: Option<ChangeSummary>,
    /// Present only while the run's snapshot still exists.
    pub snapshot: Option<SnapshotLink>,
}

pub struct History {
    pub candidates: Vec<Candidate>,
    pub filters: Filters,
    pub runs: Paginator<Row>,
    /// Whether any run exists at all, to tell "nothing yet" from "nothing matches".
    pub any: bool,
}

fn parse_status(status: &str) -> Option<RunStatus> {
    match status {
        "running" => Some(RunStatus::Running),
        "completed" => Some(RunStatus::Completed),
        "failed" => Some(RunStatus::Failed),
        _ => None,
    }
}

pub async fn load(connection: Option<&str>, status: Option<&str>, page: Option<u64>) -> laravel::Result<History> {
    let candidates = Connection::query()
        .order_by(Connection::provider)
        .order_by(Connection::username)
        .get()
        .await?
        .iter()
        .map(Candidate::of)
        .collect();

    let narrowed = match connection {
        Some(id) => find_by_uuid(id).await?,
        None => None,
    };
    let status = status.and_then(|name| parse_status(name).map(|status| (status, name)));

    let mut query = BackupRun::query();

    if let Some(connection) = &narrowed {
        query = query.filter(BackupRun::connection_id.eq(connection.id));
    }
    if let Some((status, _)) = status {
        query = query.filter(BackupRun::status.eq(status));
    }

    let paginator: Paginator<BackupRun> = query
        .order_by(BackupRun::started_at.desc())
        .order_by(BackupRun::id.desc())
        .paginate(HISTORY_PAGE_SIZE as u64)
        .page(page)
        .await?
        .with_query_string();

    let any = !paginator.items().is_empty() || BackupRun::query().count().await? > 0;
    let lookups = Lookups::load(paginator.items()).await?;
    let runs = paginator.map(|run| lookups.row(run));

    Ok(History {
        candidates,
        filters: Filters {
            connection: narrowed
                .map(|connection| connection.uuid.to_string())
                .unwrap_or_default(),
            status: status.map(|(_, name)| name.to_owned()).unwrap_or_default(),
        },
        runs,
        any,
    })
}

/// The accounts and snapshots a page of runs refers to, fetched once for the page.
struct Lookups {
    connections: HashMap<i64, Connection>,
    list_counts: HashMap<i64, usize>,
    snapshots: HashMap<i64, Snapshot>,
}

impl Lookups {
    async fn load(runs: &[BackupRun]) -> laravel::Result<Self> {
        let connection_ids: Vec<i64> = runs.iter().map(|run| run.connection_id).collect();
        let snapshot_ids: Vec<i64> = runs.iter().filter_map(|run| run.snapshot_id).collect();

        let connections = Connection::query()
            .filter(Connection::id.is_in(connection_ids.clone()))
            .get()
            .await?
            .into_iter()
            .map(|connection| (connection.id, connection))
            .collect();

        let mut list_counts: HashMap<i64, usize> = HashMap::new();

        for list in ConnectionList::query()
            .filter(ConnectionList::connection_id.is_in(connection_ids))
            .filter(ConnectionList::enabled.eq(true))
            .get()
            .await?
        {
            *list_counts.entry(list.connection_id).or_default() += 1;
        }

        let snapshots = Snapshot::query()
            .filter(Snapshot::id.is_in(snapshot_ids))
            .get()
            .await?
            .into_iter()
            .map(|snapshot| (snapshot.id, snapshot))
            .collect();

        Ok(Self {
            connections,
            list_counts,
            snapshots,
        })
    }

    fn row(&self, run: BackupRun) -> Row {
        let connection = &self.connections[&run.connection_id];
        let completed = run.status == RunStatus::Completed;

        Row {
            id: run.id,
            account: connection.into(),
            media: (self.list_counts.get(&run.connection_id).copied().unwrap_or(0) > 1).then_some(run.media_type),
            trigger: run.trigger,
            status: run.status,
            started_at: run.started_at,
            finished_at: run.finished_at,
            error: run.error,
            changes: completed.then_some(ChangeSummary {
                added: run.added_count,
                removed: run.removed_count,
                updated: run.updated_count,
            }),
            snapshot: run
                .snapshot_id
                .and_then(|id| self.snapshots.get(&id))
                .map(|snapshot| SnapshotLink {
                    connection: connection.uuid.to_string(),
                    media: snapshot.media_type,
                    version: snapshot.version_number,
                }),
        }
    }
}

/// Deletes the runs that started before the kept number of months, so the history does not grow for ever. A run
/// still going and the latest run of each list stay however old: they are what an account's health is read from.
/// Returns how many went.
pub async fn prune_history() -> laravel::Result<u64> {
    let months = BackupSettings::load().await?.history_months;
    let cutoff = laravel::now().timestamp().minus(i32::try_from(months)?.months());

    let latest: Vec<i64> = db::query!("SELECT MAX(id) AS id FROM backup_runs GROUP BY connection_id, media_type")
        .select()
        .await?
        .iter()
        .map(|row| row.try_get("id"))
        .collect::<Result<_, _>>()?;

    BackupRun::query()
        .filter(BackupRun::started_at.lt(cutoff))
        .filter(BackupRun::status.ne(RunStatus::Running))
        .filter(BackupRun::id.is_not_in(latest))
        .delete()
        .await
}
