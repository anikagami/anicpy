use std::sync::Arc;

use super::compare::{ListChanges, compare};
use super::entry::MediaEntry;
use super::format::EntryFormat;
use super::list::CanonicalList;
use crate::constants::HASH_FORMAT_VERSION;
use crate::models::ListVersion;
use crate::support::ChangeSummary;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Decision {
    /// The connection has no version of this list yet; whatever the list holds becomes version 1.
    Initial,
    Unchanged,
    Changed,
}

#[derive(Clone, Debug)]
pub struct BackupPlan {
    pub decision: Decision,
    /// The number the new version takes; `None` when nothing is stored.
    pub version_number: Option<u32>,
    pub candidate: Arc<CanonicalList>,
    pub changes: ListChanges,
}

impl BackupPlan {
    pub fn summary(&self) -> ChangeSummary {
        self.changes.summary()
    }
}

/// Decides whether a freshly fetched list is a new version. Only the connection's current version of the same
/// list is consulted: a list that returns to older content after another version is a normal change.
pub async fn plan_backup(
    format: EntryFormat,
    current: Option<&ListVersion>,
    fetched: Vec<MediaEntry>,
) -> laravel::Result<BackupPlan> {
    let candidate = Arc::new(CanonicalList::canonicalize(format, fetched).await?);

    let Some(current) = current else {
        let changes = compare(&CanonicalList::empty(format), &candidate)?;

        return Ok(BackupPlan {
            decision: Decision::Initial,
            version_number: Some(1),
            candidate,
            changes,
        });
    };

    if u32::from(current.hash_format_version) == HASH_FORMAT_VERSION && current.content_hash == candidate.content_hash {
        return Ok(unchanged(candidate));
    }

    // A version stored under an older format is re-read: it may still be semantically equal.
    let before = CanonicalList::of_version(format, current).await?;
    let changes = compare(&before, &candidate)?;

    if changes.is_empty() {
        return Ok(unchanged(candidate));
    }

    Ok(BackupPlan {
        decision: Decision::Changed,
        version_number: Some(current.version_number + 1),
        candidate,
        changes,
    })
}

fn unchanged(candidate: Arc<CanonicalList>) -> BackupPlan {
    BackupPlan {
        decision: Decision::Unchanged,
        version_number: None,
        candidate,
        changes: ListChanges::default(),
    }
}
