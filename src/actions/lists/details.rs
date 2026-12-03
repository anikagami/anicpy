use serde::Serialize;
use serde_json::Value;

use super::browse::{Selection, lookup};
use super::display::{display_date, display_value, field_label};
use crate::models::ListEntry;
use crate::services::canonical::{EntryFormat, ListField};
use crate::support::MediaType;

#[derive(Debug, Serialize)]
pub struct Fact {
    pub label: String,
    pub value: String,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct EntryDetails {
    pub id: i64,
    pub title: String,
    pub status: Option<String>,
    pub progress: Vec<Fact>,
    pub score: Option<String>,
    pub started: Option<String>,
    pub completed: Option<String>,
    pub personal: Vec<Fact>,
    pub notes: Option<String>,
    pub more: Vec<Fact>,
}

/// The details of one entry of the version being browsed. An entry of another version or list is not found, so
/// the id in the address cannot reach anything the page does not show.
pub async fn entry_details(selection: &Selection, id: i64) -> laravel::Result<Option<EntryDetails>> {
    let entry = ListEntry::query()
        .filter(ListEntry::id.eq(id))
        .filter(ListEntry::list_version_id.eq(selection.version_id))
        .first()
        .await?;

    Ok(entry.map(|entry| build(&entry, selection)))
}

fn build(entry: &ListEntry, selection: &Selection) -> EntryDetails {
    let data = &entry.data;
    let format = selection.format();
    let field = |field: ListField| {
        format
            .and_then(|format| format.path(field))
            .map(|path| lookup(data, path))
    };
    let present = |value: &Value| !value.is_null() && value.as_array().is_none_or(|items| !items.is_empty());
    let text = |value: Option<&Value>| value.filter(|value| present(value)).map(display_value);
    let date = |value: Option<&Value>| match value {
        Some(Value::String(text)) if !text.is_empty() => Some(display_date(text)),
        other => text(other),
    };

    let facts = |labels: &[(&str, &str)]| -> Vec<Fact> {
        labels
            .iter()
            .filter_map(|(path, label)| {
                let value = lookup(data, path);

                present(value).then(|| Fact {
                    label: (*label).to_owned(),
                    value: display_value(value),
                })
            })
            .collect()
    };

    let more = match format {
        Some(format) => {
            let mut more = facts(format.media_details());

            if let Some(romaji) = own_romaji_title(entry, format) {
                more.insert(0, romaji);
            }

            more
        }
        None => data
            .as_object()
            .map(|fields| {
                fields
                    .iter()
                    .filter(|(_, value)| present(value))
                    .map(|(key, value)| Fact {
                        label: field_label(key),
                        value: display_value(value),
                    })
                    .collect()
            })
            .unwrap_or_default(),
    };

    EntryDetails {
        id: entry.id,
        title: selection.titles().of(entry),
        status: field(ListField::Status).and_then(|value| text(Some(value))),
        progress: progress(selection.media_type, &field),
        score: text(field(ListField::Score)),
        started: date(field(ListField::StartedAt)),
        completed: date(field(ListField::CompletedAt)),
        personal: format
            .map(|format| facts(format.personal_details()))
            .unwrap_or_default(),
        notes: text(field(ListField::Notes)),
        more,
    }
}

/// `3 of 12 episodes`, or `3 episodes` while the total is unknown.
fn progress<'a>(media_type: MediaType, field: &impl Fn(ListField) -> Option<&'a Value>) -> Vec<Fact> {
    let line = |label: &str, done: ListField, total: ListField, unit: &str| -> Option<Fact> {
        let done = field(done)?.as_i64()?;
        let value = match field(total).and_then(Value::as_i64).filter(|total| *total > 0) {
            Some(total) => format!("{done} of {total} {unit}"),
            None => format!("{done} {unit}"),
        };

        Some(Fact {
            label: label.to_owned(),
            value,
        })
    };

    match media_type {
        MediaType::Anime => [line(
            "Progress",
            ListField::EpisodesWatched,
            ListField::EpisodesTotal,
            "episodes",
        )]
        .into_iter()
        .flatten()
        .collect(),
        MediaType::Manga => [
            line(
                "Chapters",
                ListField::ChaptersRead,
                ListField::ChaptersTotal,
                "chapters",
            ),
            line("Volumes", ListField::VolumesRead, ListField::VolumesTotal, "volumes"),
        ]
        .into_iter()
        .flatten()
        .collect(),
    }
}

/// MyAnimeList and Anica keep the romaji title only as the entry's own title, so it is not among the stored
/// fields. It is left out when it is just the English or Japanese title again, or the id standing in for one.
fn own_romaji_title(entry: &ListEntry, format: EntryFormat) -> Option<Fact> {
    let paths = format.title_paths();

    if paths.romaji.is_some() {
        return None;
    }

    let title = entry.title.trim();
    let repeats = [paths.english, paths.japanese]
        .into_iter()
        .flatten()
        .any(|path| lookup(&entry.data, path).as_str().map(str::trim) == Some(title));

    (!title.is_empty() && title != entry.provider_media_id && !repeats).then(|| Fact {
        label: "Romaji title".to_owned(),
        value: title.to_owned(),
    })
}
