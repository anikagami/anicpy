use serde_json::{Map, Value};

use crate::services::canonical::value::{
    Fields, bool_value, get, int_or_zero, int_value, non_empty_strings, nullable_bool, nullable_int, partial_date,
    string_list, string_value, text,
};
use crate::services::canonical::{CanonicalError, DetailLabels, ListField};
use crate::support::MediaType;

const ANIME_PERSONAL: DetailLabels = &[
    ("is_rewatching", "Rewatching"),
    ("num_times_rewatched", "Times rewatched"),
    ("rewatch_value", "Rewatch value"),
    ("priority", "Priority"),
    ("tags", "Tags"),
];

const MANGA_PERSONAL: DetailLabels = &[
    ("is_rereading", "Rereading"),
    ("num_times_reread", "Times reread"),
    ("reread_value", "Reread value"),
    ("priority", "Priority"),
    ("tags", "Tags"),
];

pub const MEDIA_DETAILS: DetailLabels = &[
    ("alternative_titles.en", "English title"),
    ("alternative_titles.ja", "Japanese title"),
    ("alternative_titles.synonyms", "Synonyms"),
    ("media_type", "Type"),
    ("nsfw", "Adult content rating"),
    ("updated_at", "Updated on MyAnimeList"),
];

pub fn personal_details(media_type: MediaType) -> DetailLabels {
    match media_type {
        MediaType::Anime => ANIME_PERSONAL,
        MediaType::Manga => MANGA_PERSONAL,
    }
}

pub fn normalize(media_type: MediaType, fields: &Fields) -> Result<Fields, CanonicalError> {
    let mut record = Fields::new();
    let mut put = |key: &str, value: Value| {
        record.insert(key.to_owned(), value);
    };

    let unknown_is_null = |key: &str| int_value(nullable_int(get(fields, key)).filter(|number| *number != 0));
    let count = |key: &str| Value::from(int_or_zero(get(fields, key)));
    let optional_int = |key: &str| int_value(nullable_int(get(fields, key)));
    let optional_bool = |key: &str| bool_value(nullable_bool(get(fields, key)));
    let string = |key: &str| string_value(text(get(fields, key)));

    put(
        "alternative_titles",
        alternative_titles(get(fields, "alternative_titles")),
    );
    put("media_type", string("media_type"));

    match media_type {
        MediaType::Anime => put("num_episodes", unknown_is_null("num_episodes")),
        MediaType::Manga => {
            put("num_volumes", unknown_is_null("num_volumes"));
            put("num_chapters", unknown_is_null("num_chapters"));
        }
    }

    put("nsfw", string("nsfw"));
    put("status", string("status"));
    put("score", unknown_is_null("score"));

    match media_type {
        MediaType::Anime => {
            put("num_episodes_watched", count("num_episodes_watched"));
            put("is_rewatching", optional_bool("is_rewatching"));
            put("num_times_rewatched", optional_int("num_times_rewatched"));
            put("priority", optional_int("priority"));
            put("rewatch_value", optional_int("rewatch_value"));
        }
        MediaType::Manga => {
            put("num_volumes_read", count("num_volumes_read"));
            put("num_chapters_read", count("num_chapters_read"));
            put("is_rereading", optional_bool("is_rereading"));
            put("num_times_reread", optional_int("num_times_reread"));
            put("priority", optional_int("priority"));
            put("reread_value", optional_int("reread_value"));
        }
    }

    put("tags", tags(get(fields, "tags")));
    put("comments", string("comments"));
    put("start_date", partial_date(get(fields, "start_date"))?);
    put("finish_date", partial_date(get(fields, "finish_date"))?);
    put("updated_at", string("updated_at"));

    Ok(record)
}

fn alternative_titles(value: &Value) -> Value {
    let Value::Object(titles) = value else {
        return Value::Null;
    };

    let mut record = Map::new();
    record.insert(
        "synonyms".to_owned(),
        string_list(non_empty_strings(get(titles, "synonyms"))),
    );
    record.insert("en".to_owned(), string_value(text(get(titles, "en"))));
    record.insert("ja".to_owned(), string_value(text(get(titles, "ja"))));

    Value::Object(record)
}

/// Sorted, so the order MyAnimeList happens to return them in never makes a version.
fn tags(value: &Value) -> Value {
    let mut tags = non_empty_strings(value);
    tags.sort_unstable();

    string_list(tags)
}

pub fn compared(media_type: MediaType, normalized: &Fields) -> Fields {
    super::pick(
        normalized,
        match media_type {
            MediaType::Anime => &[
                "status",
                "score",
                "num_episodes_watched",
                "is_rewatching",
                "num_times_rewatched",
                "priority",
                "rewatch_value",
                "tags",
                "comments",
                "start_date",
                "finish_date",
            ],
            MediaType::Manga => &[
                "status",
                "score",
                "num_volumes_read",
                "num_chapters_read",
                "is_rereading",
                "num_times_reread",
                "priority",
                "reread_value",
                "tags",
                "comments",
                "start_date",
                "finish_date",
            ],
        },
    )
}

pub fn path(media_type: MediaType, field: ListField) -> Option<&'static str> {
    match (media_type, field) {
        (_, ListField::Status) => Some("status"),
        (_, ListField::Score) => Some("score"),
        (_, ListField::StartedAt) => Some("start_date"),
        (_, ListField::CompletedAt) => Some("finish_date"),
        (_, ListField::Notes) => Some("comments"),
        (MediaType::Anime, ListField::EpisodesWatched) => Some("num_episodes_watched"),
        (MediaType::Anime, ListField::EpisodesTotal) => Some("num_episodes"),
        (MediaType::Manga, ListField::ChaptersRead) => Some("num_chapters_read"),
        (MediaType::Manga, ListField::ChaptersTotal) => Some("num_chapters"),
        (MediaType::Manga, ListField::VolumesRead) => Some("num_volumes_read"),
        (MediaType::Manga, ListField::VolumesTotal) => Some("num_volumes"),
        _ => None,
    }
}
