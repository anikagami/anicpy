//! Retention limits. Spec: `docu/functionality/retention-and-deletion.md` §1.

use laravel::time::{Dates, ToSpan};

use crate::models::{Connection, ConnectionList, ListVersion, Snapshot};
use crate::support::MediaType;

/// `Keeps the latest 3 · Deletes after 30 days`, or `Keeps every snapshot` when neither limit is set.
pub fn summary(keep_last: Option<u32>, max_age_days: Option<u32>) -> String {
    let parts: Vec<String> = [
        keep_last.map(|count| format!("Keeps the latest {count}")),
        max_age_days.map(|days| format!("Deletes after {days} days")),
    ]
    .into_iter()
    .flatten()
    .collect();

    if parts.is_empty() {
        "Keeps every snapshot".to_owned()
    } else {
        parts.join(" · ")
    }
}

/// The snapshots of one list that retention would delete now, oldest first. A snapshot goes when it is outside
/// either limit (its position among the list's snapshots, newest first, is past the count, or it is older than
/// the age). The versions the list is working from, current and previous, are never among them, and with both
/// limits unset nothing is.
pub async fn expired(connection: &Connection, media_type: MediaType) -> laravel::Result<Vec<Snapshot>> {
    if connection.retention_keep_last.is_none() && connection.retention_max_age_days.is_none() {
        return Ok(Vec::new());
    }

    let list = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(media_type))
        .first()
        .await?;

    let mut protected = Vec::new();

    if let Some(list) = &list {
        for id in [list.current_version_id, list.previous_version_id]
            .into_iter()
            .flatten()
        {
            protected.extend(ListVersion::find(id).await?.map(|version| version.version_number));
        }
    }

    let oldest_kept = connection
        .retention_max_age_days
        .map(|days| laravel::now().timestamp().minus(i64::from(days).days()));

    let newest_first = Snapshot::query()
        .filter(Snapshot::connection_id.eq(connection.id))
        .filter(Snapshot::media_type.eq(media_type))
        .order_by(Snapshot::version_number.desc())
        .get()
        .await?;

    let mut expired: Vec<Snapshot> = newest_first
        .into_iter()
        .enumerate()
        .filter(|(position, snapshot)| {
            let too_many = connection
                .retention_keep_last
                .is_some_and(|keep| *position >= keep as usize);
            let too_old = oldest_kept.is_some_and(|limit| snapshot.created_at < limit);

            (too_many || too_old) && !protected.contains(&snapshot.version_number)
        })
        .map(|(_, snapshot)| snapshot)
        .collect();

    expired.reverse();

    Ok(expired)
}
