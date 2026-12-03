use serde_json::{Map, Value};

use crate::services::canonical::value::{
    Fields, bool_value, calendar_date, finite_number, get, int_or_zero, int_value, nullable_bool, nullable_int,
    string_value, text, truthy,
};
use crate::services::canonical::{CanonicalError, DetailLabels, ListField};

pub const PERSONAL_DETAILS: DetailLabels = &[
    ("watched_episode_numbers", "Watched episode numbers"),
    ("reminder", "Reminder"),
];

pub const MEDIA_DETAILS: DetailLabels = &[
    ("title_english", "English title"),
    ("title_japanese", "Japanese title"),
    ("type", "Type"),
    ("airing_status", "Airing status"),
    ("is_nsfw", "Adult content"),
    ("anilist_id", "AniList ID"),
    ("myanimelist_id", "MyAnimeList ID"),
    ("reported_episode_count", "Episodes reported by the provider"),
    ("note.updated_at", "Note edited"),
];

pub fn normalize(fields: &Fields) -> Result<Fields, CanonicalError> {
    let mut record = Fields::new();
    let mut put = |key: &str, value: Value| {
        record.insert(key.to_owned(), value);
    };

    for key in ["title_english", "title_japanese", "type", "airing_status"] {
        put(key, string_value(text(get(fields, key))));
    }

    put("is_nsfw", bool_value(nullable_bool(get(fields, "is_nsfw"))));

    for key in ["anilist_id", "myanimelist_id"] {
        put(key, string_value(text(get(fields, key))));
    }

    for key in ["episodes_total", "reported_episode_count"] {
        put(key, int_value(nullable_int(get(fields, key))));
    }

    put("status", string_value(text(get(fields, "status"))));
    put("score", score(get(fields, "score"))?);
    put(
        "episodes_watched",
        Value::from(int_or_zero(get(fields, "episodes_watched"))),
    );
    put("started_at", calendar_date(get(fields, "started_at"))?);
    put("completed_at", calendar_date(get(fields, "completed_at"))?);
    put(
        "watched_episode_numbers",
        episode_numbers(get(fields, "watched_episode_numbers")),
    );
    put("note", note(get(fields, "note")));
    put("reminder", reminder(get(fields, "reminder")));

    Ok(record)
}

/// A string with exactly two decimals, so `8`, `8.0` and `"8.00"` are the same score.
fn score(value: &Value) -> Result<Value, CanonicalError> {
    if value.is_null() {
        return Ok(Value::Null);
    }

    let number = finite_number(value).ok_or_else(|| CanonicalError::invalid("A score must be a finite number."))?;

    Ok(Value::String(format!("{number:.2}")))
}

fn episode_numbers(value: &Value) -> Value {
    let mut numbers: Vec<i64> = value
        .as_array()
        .map(|items| items.iter().map(int_or_zero).collect())
        .unwrap_or_default();
    numbers.sort_unstable();

    Value::Array(numbers.into_iter().map(Value::from).collect())
}

fn note(value: &Value) -> Value {
    let Value::Object(note) = value else {
        return Value::Null;
    };

    let (body, updated_at) = (text(get(note, "body")), text(get(note, "updated_at")));

    if body.is_none() && updated_at.is_none() {
        return Value::Null;
    }

    let mut record = Map::new();
    record.insert("body".to_owned(), string_value(body));
    record.insert("updated_at".to_owned(), string_value(updated_at));

    Value::Object(record)
}

fn reminder(value: &Value) -> Value {
    let Value::Object(reminder) = value else {
        return Value::Null;
    };

    let mut record = Map::new();
    record.insert("remind_at".to_owned(), string_value(text(get(reminder, "remind_at"))));
    record.insert(
        "when_finished".to_owned(),
        Value::Bool(truthy(get(reminder, "when_finished"))),
    );

    Value::Object(record)
}

pub fn compared(normalized: &Fields) -> Fields {
    let body = get(normalized, "note").get("body").cloned().unwrap_or(Value::Null);

    let mut compared = super::pick(
        normalized,
        &[
            "status",
            "score",
            "episodes_watched",
            "started_at",
            "completed_at",
            "reminder",
            "watched_episode_numbers",
        ],
    );
    compared.insert("notes".to_owned(), body);

    compared
}

pub fn path(field: ListField) -> Option<&'static str> {
    match field {
        ListField::Status => Some("status"),
        ListField::Score => Some("score"),
        ListField::EpisodesWatched => Some("episodes_watched"),
        ListField::EpisodesTotal => Some("episodes_total"),
        ListField::StartedAt => Some("started_at"),
        ListField::CompletedAt => Some("completed_at"),
        ListField::Notes => Some("note.body"),
        ListField::ChaptersRead | ListField::ChaptersTotal | ListField::VolumesRead | ListField::VolumesTotal => None,
    }
}
