//! Comparing two versions of a list for the Compare page. Both sources, the working versions in the database
//! and two snapshot files, go through the same comparator, so a field is judged changed by the same rules either
//! way. Spec: `docu/routes/snapshots.md`.

use std::collections::BTreeSet;

use laravel::task;
use serde::Serialize;
use serde_json::Value;

use crate::actions::lists::{display_value, field_label};
use crate::constants::COMPARISON_TITLE_CAP;
use crate::models::{Connection, ListVersion, Snapshot};
use crate::services::archive::ArchiveReader;
use crate::services::canonical::{
    CanonicalEntry, CanonicalList, EntryFormat, FieldChange, ListChanges, UpdatedEntry, compare,
};
use crate::support::{ChangeSummary, MediaType, Provider};

#[derive(Debug, Serialize)]
pub struct TitleRow {
    pub id: String,
    pub title: String,
}

/// The first entries of a group, and how many there are in all.
#[derive(Debug, Serialize)]
pub struct Titles {
    pub shown: Vec<TitleRow>,
    pub total: usize,
}

#[derive(Debug, Serialize)]
pub struct FieldView {
    pub field: String,
    pub before: String,
    pub after: String,
    /// What moved between the two sides, for values too long to compare by eye.
    pub delta: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct Modified {
    pub id: String,
    pub title: String,
    pub fields: Vec<FieldView>,
}

#[derive(Debug, Serialize)]
pub struct ComparisonView {
    /// Why the two could not be compared; everything else is empty then.
    pub error: Option<String>,
    pub summary: ChangeSummary,
    pub identical: bool,
    pub added: Titles,
    pub removed: Titles,
    pub updated: Vec<Modified>,
}

impl ComparisonView {
    fn failed(message: impl Into<String>) -> Self {
        Self {
            error: Some(message.into()),
            summary: ChangeSummary::default(),
            identical: false,
            added: Titles {
                shown: Vec::new(),
                total: 0,
            },
            removed: Titles {
                shown: Vec::new(),
                total: 0,
            },
            updated: Vec::new(),
        }
    }

    fn of(changes: &ListChanges) -> Self {
        Self {
            error: None,
            summary: changes.summary(),
            identical: changes.is_empty(),
            added: titles(&changes.added),
            removed: titles(&changes.removed),
            updated: changes.updated.iter().map(modified).collect(),
        }
    }
}

fn titles(entries: &[CanonicalEntry]) -> Titles {
    Titles {
        shown: entries
            .iter()
            .take(COMPARISON_TITLE_CAP)
            .map(|entry| TitleRow {
                id: entry.provider_media_id.clone(),
                title: entry.title.clone(),
            })
            .collect(),
        total: entries.len(),
    }
}

fn modified(updated: &UpdatedEntry) -> Modified {
    Modified {
        id: updated.after.provider_media_id.clone(),
        title: updated.after.title.clone(),
        fields: updated
            .fields
            .iter()
            .map(|change| field_view(change, &updated.before, &updated.after))
            .collect(),
    }
}

fn field_view(change: &FieldChange, before: &CanonicalEntry, after: &CanonicalEntry) -> FieldView {
    let field = field_label(&change.field);

    if change.field != "watched_episode_numbers" {
        return FieldView {
            field,
            before: display_value(&change.before),
            after: display_value(&change.after),
            delta: None,
        };
    }

    let (old, new) = (episode_set(&change.before), episode_set(&change.after));

    FieldView {
        field,
        before: with_progress(&old, before),
        after: with_progress(&new, after),
        delta: episode_delta(&old, &new),
    }
}

fn episode_set(value: &Value) -> BTreeSet<i64> {
    value
        .as_array()
        .map(|items| items.iter().filter_map(Value::as_i64).collect())
        .unwrap_or_default()
}

/// The watched episodes as ranges, then the progress: `1–1020 (1020 of 1184 watched)`, or `1–3 (3 watched)`
/// while the total is unknown.
fn with_progress(watched: &BTreeSet<i64>, entry: &CanonicalEntry) -> String {
    let text = if watched.is_empty() {
        "—".to_owned()
    } else {
        ranges(watched.iter().copied())
    };
    let total = entry
        .fields
        .get("episodes_total")
        .and_then(Value::as_i64)
        .filter(|total| *total > 0);

    match total {
        Some(total) => format!("{text} ({} of {total} watched)", watched.len()),
        None => format!("{text} ({} watched)", watched.len()),
    }
}

/// `+1021–1023, −5`: the episodes only the newer side has, then those only the older side has.
fn episode_delta(old: &BTreeSet<i64>, new: &BTreeSet<i64>) -> Option<String> {
    let parts: Vec<String> = [
        ('+', ranges(new.difference(old).copied())),
        ('−', ranges(old.difference(new).copied())),
    ]
    .into_iter()
    .filter(|(_, text)| !text.is_empty())
    .map(|(sign, text)| format!("{sign}{text}"))
    .collect();

    (!parts.is_empty()).then(|| parts.join(", "))
}

/// Ascending numbers with each run of consecutive ones folded: `1–500, 503, 510–512`.
fn ranges(numbers: impl IntoIterator<Item = i64>) -> String {
    let span = |(first, last): (i64, i64)| match first == last {
        true => first.to_string(),
        false => format!("{first}–{last}"),
    };

    let mut parts = Vec::new();
    let mut run: Option<(i64, i64)> = None;

    for number in numbers {
        run = match run {
            Some((first, last)) if number == last + 1 => Some((first, number)),
            Some(finished) => {
                parts.push(span(finished));
                Some((number, number))
            }
            None => Some((number, number)),
        };
    }

    parts.extend(run.map(span));
    parts.join(", ")
}

fn format_of(connection: &Connection, media_type: MediaType) -> Option<EntryFormat> {
    Provider::from_identifier(&connection.provider).and_then(|provider| provider.entry_format(media_type))
}

const COULD_NOT: &str = "These snapshots could not be compared.";

/// The previous and current versions of a list, read from the database.
pub async fn compare_versions(
    connection: &Connection,
    media_type: MediaType,
    previous: &ListVersion,
    current: &ListVersion,
) -> laravel::Result<ComparisonView> {
    let Some(format) = format_of(connection, media_type) else {
        return Ok(ComparisonView::failed(COULD_NOT));
    };

    let (before, after) = task::try_join!(
        CanonicalList::of_version(format, previous),
        CanonicalList::of_version(format, current)
    )?;

    Ok(match compare(&before, &after) {
        Ok(changes) => ComparisonView::of(&changes),
        Err(error) => ComparisonView::failed(error.to_string()),
    })
}

/// Two snapshot files, read and verified together. A file that is missing or cannot be read says why.
pub async fn compare_snapshots(
    connection: &Connection,
    media_type: MediaType,
    from: &Snapshot,
    to: &Snapshot,
) -> laravel::Result<ComparisonView> {
    let Some(format) = format_of(connection, media_type) else {
        return Ok(ComparisonView::failed(COULD_NOT));
    };
    let reader = ArchiveReader::backups()?;

    let read = |snapshot: &Snapshot| {
        let (path, size, checksum) = (
            snapshot.path.clone(),
            snapshot.size_bytes,
            snapshot.file_checksum.clone(),
        );
        let reader = reader.clone();

        async move { reader.read_document(&path, size, &checksum, media_type).await }
    };

    let (older, newer) = task::join!(read(from), read(to));
    let (older, newer) = match (older, newer) {
        (Ok(older), Ok(newer)) => (older, newer),
        (Err(error), _) | (_, Err(error)) => return Ok(ComparisonView::failed(format!("{COULD_NOT} {error}"))),
    };

    let (before, after) = (
        CanonicalList::of_snapshot(format, older).await,
        CanonicalList::of_snapshot(format, newer).await,
    );

    Ok(match (before, after) {
        (Ok(before), Ok(after)) => match compare(&before, &after) {
            Ok(changes) => ComparisonView::of(&changes),
            Err(error) => ComparisonView::failed(error.to_string()),
        },
        (Err(error), _) | (_, Err(error)) => ComparisonView::failed(format!("{COULD_NOT} {error}")),
    })
}
