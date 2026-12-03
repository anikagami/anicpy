use laravel::model::{create, update};
use laravel::time::Timestamp;
use serde_json::Value;

use super::BackupFailure;
use crate::models::{BackupRun, Connection, ConnectionList, ListEntry, ListVersion, NewListEntry, Snapshot};
use crate::services::archive::{ArchiveError, ArchiveLocation, ArchiveWriter, BuiltArchive};
use crate::services::canonical::BackupPlan;
use crate::support::{RunStatus, write_transaction};

/// A stored archive and the plan it was built from, ready to become the list's current version.
pub struct Promotion<'a> {
    pub run: &'a BackupRun,
    pub connection: &'a Connection,
    pub list: &'a ConnectionList,
    pub plan: &'a BackupPlan,
    pub built: &'a BuiltArchive,
    pub location: &'a ArchiveLocation,
    pub created_at: Timestamp,
}

/// Indexes the archive and makes its list the current version, in one transaction that only touches the
/// database. The current version must still be the one the plan was made against, and the file must be on disk.
/// The version that was previous is dropped, so a list keeps at most two working versions.
pub async fn promote(promotion: Promotion<'_>) -> Result<Snapshot, BackupFailure> {
    let Promotion {
        run,
        connection,
        list,
        plan,
        built,
        location,
        created_at,
    } = promotion;

    let version_number = plan.version_number.expect("a promoted plan stores a version");

    if !ArchiveWriter::backups()?.contains(location.path()).await? {
        return Err(ArchiveError::Missing.into());
    }

    let summary = plan.summary();
    let promoted = write_transaction(async |_| {
        let mut list = ConnectionList::find_or_fail(list.id).await?;
        let current = match list.current_version_id {
            Some(id) => ListVersion::find(id).await?,
            None => None,
        };

        if current.map_or(0, |version| version.version_number) + 1 != version_number {
            return Ok(None);
        }

        let now = laravel::now().timestamp();

        let snapshot = create!(Snapshot {
            connection: connection,
            media_type: list.media_type,
            version_number: version_number,
            path: location.path(),
            content_hash: &built.content_hash,
            hash_format_version: plan.candidate.hash_format_version as u16,
            file_checksum: &built.checksum,
            size_bytes: built.size_bytes,
            entry_count: built.entry_count,
            change_summary: summary,
            created_at: created_at,
        })
        .await?;

        let version = create!(ListVersion {
            connection: connection,
            media_type: list.media_type,
            version_number: version_number,
            content_hash: &built.content_hash,
            hash_format_version: plan.candidate.hash_format_version as u16,
            entry_count: built.entry_count,
            change_summary: summary,
            created_at: created_at,
        })
        .await?;

        let entries = plan
            .candidate
            .entries
            .iter()
            .map(|entry| NewListEntry {
                provider_media_id: entry.provider_media_id.clone(),
                title: entry.title.clone(),
                entry_hash: entry.hash.clone(),
                data: Value::Object(entry.fields.clone()),
            })
            .collect();
        ListEntry::insert_all(&version, entries).await?;

        let dropped = list.previous_version_id;
        update!(list {
            previous_version_id: list.current_version_id,
            current_version_id: version.id,
            last_changed_at: created_at,
            last_synced_at: now,
        })
        .await?;

        update!(Connection::query().filter(Connection::id.eq(connection.id)) {
            last_changed_at: created_at,
            last_synced_at: now,
        })
        .await?;

        if let Some(id) = dropped {
            ListVersion::query().filter(ListVersion::id.eq(id)).delete().await?;
        }

        update!(BackupRun::query().filter(BackupRun::id.eq(run.id)) {
            status: RunStatus::Completed,
            snapshot_id: snapshot.id,
            added_count: summary.added,
            removed_count: summary.removed,
            updated_count: summary.updated,
            finished_at: now,
        })
        .await?;

        Ok(Some(snapshot))
    })
    .await?;

    promoted.ok_or(BackupFailure::Stale)
}
