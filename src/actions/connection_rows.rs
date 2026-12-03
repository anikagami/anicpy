//! What the Connections page shows. Spec: `docu/routes/connections.md`.

use std::collections::BTreeMap;

use laravel::time::Timestamp;
use serde::Serialize;

use crate::actions::backups::{connection_health, enabled_lists};
use crate::actions::retention;
use crate::models::{BackupSettings, Connection, Snapshot};
use crate::services::providers::display_name;
use crate::services::scheduling::resolve_zone;
use crate::support::{AccountLabel, BackupSchedule, ConnectionStatus, MediaType, Provider};

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Row {
    pub id: String,
    #[serde(flatten)]
    pub label: AccountLabel,
    pub provider_name: String,
    pub status: ConnectionStatus,
    pub health: &'static str,
    pub health_detail: Option<String>,
    pub needs_attention: bool,
    /// The lists backed up, and the lists the provider could supply.
    pub lists: Vec<MediaType>,
    pub available_lists: Vec<MediaType>,
    /// A connected account that supplies several lists and has not been asked which to back up yet.
    pub needs_list_choice: bool,
    pub schedule: BackupSchedule,
    pub schedule_label: &'static str,
    pub schedule_time: String,
    /// The connection's own zone, if it has one; `timezone` is the zone its time is actually read in.
    pub schedule_timezone: Option<String>,
    pub timezone: String,
    pub keep_last: Option<u32>,
    pub max_age_days: Option<u32>,
    pub retention: String,
    pub next_backup: Option<Timestamp>,
    pub snapshots: u64,
    pub snapshot_bytes: u64,
}

#[derive(Debug, Serialize)]
pub struct Note {
    pub provider: &'static str,
    pub name: &'static str,
    pub note: &'static str,
}

/// Every account, by provider and then username.
pub async fn rows() -> laravel::Result<Vec<Row>> {
    let administrator = BackupSettings::load().await?.timezone;
    let connections = Connection::query()
        .order_by(Connection::provider)
        .order_by(Connection::username)
        .get()
        .await?;
    let mut rows = Vec::with_capacity(connections.len());

    for connection in &connections {
        rows.push(row(connection, &administrator).await?);
    }

    Ok(rows)
}

async fn row(connection: &Connection, administrator: &str) -> laravel::Result<Row> {
    let health = connection_health(connection).await?;
    let provider = Provider::from_identifier(&connection.provider);
    let snapshots = Snapshot::query().filter(Snapshot::connection_id.eq(connection.id));

    Ok(Row {
        id: connection.uuid.to_string(),
        label: connection.into(),
        provider_name: display_name(&connection.provider),
        status: connection.status,
        health: health.key,
        health_detail: health.detail,
        needs_attention: health.needs_attention,
        lists: enabled_lists(connection)
            .await?
            .into_iter()
            .map(|list| list.media_type)
            .collect(),
        available_lists: provider.map_or_else(
            || vec![MediaType::Anime],
            |provider| provider.capabilities().media_types.to_vec(),
        ),
        needs_list_choice: connection.lists_chosen_at.is_none() && connection.status == ConnectionStatus::Connected,
        schedule: connection.schedule,
        schedule_label: connection.schedule.label(),
        schedule_time: connection.schedule_time.clone(),
        schedule_timezone: connection.schedule_timezone.clone(),
        timezone: resolve_zone(connection.schedule_timezone.as_deref(), administrator),
        keep_last: connection.retention_keep_last,
        max_age_days: connection.retention_max_age_days,
        retention: retention::summary(connection.retention_keep_last, connection.retention_max_age_days),
        next_backup: connection.next_backup_at,
        snapshots: snapshots.clone().count().await?,
        snapshot_bytes: snapshots
            .sum(Snapshot::size_bytes)
            .await?
            .map_or(0, |bytes: i64| bytes.cast_unsigned()),
    })
}

/// A note per provider that has accounts and something to say about its backups.
pub fn notes(rows: &[Row]) -> Vec<Note> {
    let providers: BTreeMap<&str, ()> = rows.iter().map(|row| (row.label.provider.as_str(), ())).collect();

    Provider::ALL
        .into_iter()
        .filter(|provider| providers.contains_key(provider.slug()))
        .filter_map(|provider| {
            Some(Note {
                provider: provider.slug(),
                name: provider.name(),
                note: provider.capabilities().retrieval_note?,
            })
        })
        .collect()
}
