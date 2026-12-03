use serde_json::{Map, Value};

use crate::services::canonical::value::{
    Fields, bool_value, finite_number, float_value, get, int_or_zero, int_value, non_empty_strings, nullable_bool,
    nullable_int, partial_date, round_two_decimals, string_list, string_value, text,
};
use crate::services::canonical::{CanonicalError, DetailLabels, ListField};
use crate::support::MediaType;

const ANIME_PERSONAL: DetailLabels = &[
    ("advancedScores", "Advanced scores"),
    ("repeat", "Rewatches"),
    ("priority", "Priority"),
    ("private", "Private"),
    ("hiddenFromStatusLists", "Hidden from status lists"),
];

const MANGA_PERSONAL: DetailLabels = &[
    ("advancedScores", "Advanced scores"),
    ("repeat", "Rereads"),
    ("priority", "Priority"),
    ("private", "Private"),
    ("hiddenFromStatusLists", "Hidden from status lists"),
    ("customLists", "Custom lists"),
];

pub const MEDIA_DETAILS: DetailLabels = &[
    ("titles.romaji", "Romaji title"),
    ("titles.english", "English title"),
    ("titles.native", "Native title"),
    ("synonyms", "Synonyms"),
    ("format", "Type"),
    ("isAdult", "Adult content"),
    ("idMal", "MyAnimeList ID"),
    ("createdAt", "Added on AniList"),
    ("updatedAt", "Updated on AniList"),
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

    let string = |key: &str| string_value(text(get(fields, key)));
    let optional_int = |key: &str| int_value(nullable_int(get(fields, key)));
    let optional_bool = |key: &str| bool_value(nullable_bool(get(fields, key)));
    let count = |key: &str| Value::from(int_or_zero(get(fields, key)));

    put("titles", titles(get(fields, "titles")));
    put("synonyms", string_list(non_empty_strings(get(fields, "synonyms"))));
    put("format", string("format"));

    match media_type {
        MediaType::Anime => put("episodes", optional_int("episodes")),
        MediaType::Manga => {
            put("chapters", optional_int("chapters"));
            put("volumes", optional_int("volumes"));
        }
    }

    put("idMal", optional_int("idMal"));
    put("isAdult", optional_bool("isAdult"));
    put("status", string("status"));
    put("score", score(get(fields, "score")));
    put("progress", count("progress"));

    if media_type == MediaType::Manga {
        put("progressVolumes", count("progressVolumes"));
    }

    put("repeat", optional_int("repeat"));
    put("priority", optional_int("priority"));
    put("private", optional_bool("private"));
    put("hiddenFromStatusLists", optional_bool("hiddenFromStatusLists"));

    if media_type == MediaType::Manga {
        put("customLists", custom_lists(get(fields, "customLists")));
    }

    put("advancedScores", advanced_scores(get(fields, "advancedScores")));
    put("notes", string("notes"));
    put("startedAt", partial_date(get(fields, "startedAt"))?);
    put("completedAt", partial_date(get(fields, "completedAt"))?);
    put("createdAt", string("createdAt"));
    put("updatedAt", string("updatedAt"));

    Ok(record)
}

fn titles(value: &Value) -> Value {
    let empty = Map::new();
    let titles = value.as_object().unwrap_or(&empty);

    let mut record = Map::new();

    for key in ["romaji", "english", "native"] {
        record.insert(key.to_owned(), string_value(text(get(titles, key))));
    }

    Value::Object(record)
}

/// A float rounded to two decimals; zero means "not scored".
fn score(value: &Value) -> Value {
    match finite_number(value).map(round_two_decimals) {
        Some(score) if score > 0.0 => float_value(score),
        _ => Value::Null,
    }
}

fn advanced_scores(value: &Value) -> Value {
    let Value::Object(scores) = value else {
        return Value::Null;
    };

    let mut kept: Vec<(&String, f64)> = scores
        .iter()
        .filter_map(|(criterion, score)| {
            finite_number(score)
                .map(round_two_decimals)
                .filter(|score| *score > 0.0)
                .map(|score| (criterion, score))
        })
        .collect();
    kept.sort_by(|left, right| left.0.cmp(right.0));

    if kept.is_empty() {
        return Value::Null;
    }

    Value::Object(
        kept.into_iter()
            .map(|(criterion, score)| (criterion.clone(), float_value(score)))
            .collect(),
    )
}

/// The names of the custom lists an entry is in: AniList's `{name: bool}` map, or names already listed.
fn custom_lists(value: &Value) -> Value {
    let mut names = match value {
        Value::Object(lists) => lists
            .iter()
            .filter(|(_, member)| **member == Value::Bool(true))
            .map(|(name, _)| name.clone())
            .collect(),
        other => non_empty_strings(other),
    };
    names.sort_unstable();
    names.dedup();

    string_list(names)
}

pub fn compared(media_type: MediaType, normalized: &Fields) -> Fields {
    super::pick(
        normalized,
        match media_type {
            MediaType::Anime => &[
                "status",
                "score",
                "advancedScores",
                "progress",
                "repeat",
                "priority",
                "private",
                "hiddenFromStatusLists",
                "notes",
                "startedAt",
                "completedAt",
            ],
            MediaType::Manga => &[
                "status",
                "score",
                "advancedScores",
                "progress",
                "progressVolumes",
                "repeat",
                "priority",
                "private",
                "hiddenFromStatusLists",
                "customLists",
                "notes",
                "startedAt",
                "completedAt",
            ],
        },
    )
}

pub fn path(media_type: MediaType, field: ListField) -> Option<&'static str> {
    match (media_type, field) {
        (_, ListField::Status) => Some("status"),
        (_, ListField::Score) => Some("score"),
        (_, ListField::StartedAt) => Some("startedAt"),
        (_, ListField::CompletedAt) => Some("completedAt"),
        (_, ListField::Notes) => Some("notes"),
        (MediaType::Anime, ListField::EpisodesWatched) => Some("progress"),
        (MediaType::Anime, ListField::EpisodesTotal) => Some("episodes"),
        (MediaType::Manga, ListField::ChaptersRead) => Some("progress"),
        (MediaType::Manga, ListField::ChaptersTotal) => Some("chapters"),
        (MediaType::Manga, ListField::VolumesRead) => Some("progressVolumes"),
        (MediaType::Manga, ListField::VolumesTotal) => Some("volumes"),
        _ => None,
    }
}
