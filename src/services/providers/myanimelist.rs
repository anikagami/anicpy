//! MyAnimeList's REST API v2: identity and the anime and manga lists. Spec: `docu/integrations/myanimelist.md`.

use std::collections::HashSet;

use laravel::http::client::{self, Backoff, Error};
use laravel::time::ToSpan;
use serde_json::{Map, Value, json};

use super::credentials::{ProviderCredentials, RemoteAccount};
use super::http::Api;
use crate::constants::{MYANIMELIST_MAX_PAGES, MYANIMELIST_PAGE_SIZE};
use crate::services::canonical::MediaEntry;
use crate::services::canonical::value::{Fields, partial_date};
use crate::support::{MediaType, ProviderError};

const API: Api = Api::new("MyAnimeList");
const BASE: &str = "https://api.myanimelist.net/v2";

const ANIME_FIELDS: &str = "alternative_titles,media_type,num_episodes,nsfw,list_status{status,score,num_episodes_watched,is_rewatching,start_date,finish_date,priority,num_times_rewatched,rewatch_value,tags,comments,updated_at}";
const MANGA_FIELDS: &str = "alternative_titles,media_type,num_volumes,num_chapters,nsfw,list_status{status,score,num_volumes_read,num_chapters_read,is_rereading,start_date,finish_date,priority,num_times_reread,reread_value,tags,comments,updated_at}";

pub async fn fetch_account(credentials: &ProviderCredentials) -> Result<RemoteAccount, ProviderError> {
    let profile = get(credentials, "/users/@me", &[]).await?;

    let id = profile.get("id").and_then(Value::as_i64);
    let name = profile
        .get("name")
        .and_then(Value::as_str)
        .map(str::trim)
        .filter(|name| !name.is_empty());

    match (id, name) {
        (Some(id), Some(name)) => Ok(RemoteAccount {
            id: id.to_string(),
            username: name.to_owned(),
        }),
        _ => Err(API.returned("a profile without an account ID and name")),
    }
}

pub async fn fetch_list(
    credentials: &ProviderCredentials,
    media_type: MediaType,
) -> Result<Vec<MediaEntry>, ProviderError> {
    let (path, fields, noun) = match media_type {
        MediaType::Anime => ("/users/@me/animelist", ANIME_FIELDS, "an anime"),
        MediaType::Manga => ("/users/@me/mangalist", MANGA_FIELDS, "a manga"),
    };
    let unreadable_page = || API.returned("a list page that could not be read");

    let mut entries = Vec::new();
    let mut seen = HashSet::new();
    let mut offset = 0_u64;

    for page in 1..=MYANIMELIST_MAX_PAGES {
        // `status` is never sent: every status is wanted. `nsfw` must be asked for or adult entries vanish
        // and would later look removed.
        let query = [
            ("limit", MYANIMELIST_PAGE_SIZE.to_string()),
            ("offset", offset.to_string()),
            ("nsfw", "true".to_owned()),
            ("fields", fields.to_owned()),
        ];
        let body = get(credentials, path, &query).await?;

        let items = body.get("data").and_then(Value::as_array).ok_or_else(unreadable_page)?;
        let paging = body
            .get("paging")
            .and_then(Value::as_object)
            .ok_or_else(unreadable_page)?;

        for item in items {
            let entry = map_entry(media_type, item)?;

            if !seen.insert(entry.provider_media_id.clone()) {
                return Err(API.inconsistent_list(&format!("{noun} appears more than once")));
            }

            entries.push(entry);
        }

        let next = match paging.get("next") {
            None | Some(Value::Null) => return Ok(entries),
            Some(Value::String(next)) => next,
            Some(_) => return Err(unreadable_page()),
        };

        // The next URL came from a response, so it is never followed: only its offset is read.
        let next_offset = next_offset(next).ok_or_else(unreadable_page)?;

        if next_offset <= offset {
            return Err(API.inconsistent_list("the next page does not start further on"));
        }

        if page == MYANIMELIST_MAX_PAGES {
            return Err(API.inconsistent_list("there are more pages than a backup will read"));
        }

        offset = next_offset;
    }

    unreachable!("the page cap returns before the loop ends")
}

/// The `offset` query value of a `paging.next` URL: digits only.
fn next_offset(next: &str) -> Option<u64> {
    let query = next.split_once('?')?.1.split('#').next()?;
    let value = query.split('&').find_map(|pair| pair.strip_prefix("offset="))?;

    (!value.is_empty() && value.bytes().all(|byte| byte.is_ascii_digit())).then(|| value.parse().ok())?
}

/// A read, retried on `429`, `5xx` and network failure because it changes nothing. The token only ever goes
/// to the fixed API origin.
async fn get(
    credentials: &ProviderCredentials,
    path: &str,
    query: &[(&str, String)],
) -> Result<Map<String, Value>, ProviderError> {
    let result = client::get(format!("{BASE}{path}"))
        .accept_json()
        .token(&credentials.token)
        .query(query)
        .timeout(30.seconds())
        .total_timeout(90.seconds())
        .retry(3, Backoff::exponential(1.second()))
        .retry_when(|error, _| match error {
            Error::Connection(_) => true,
            Error::Status(response) => response.status() == 429 || response.status().is_server_error(),
            _ => false,
        })
        .ensure_successful()
        .await;

    match result {
        Ok(response) => API.object(&response),
        Err(error) => Err(API.failure(&error)),
    }
}

// --- entry mapping ---------------------------------------------------------------------------------------

fn map_entry(media_type: MediaType, item: &Value) -> Result<MediaEntry, ProviderError> {
    let invalid = |field: &str| API.invalid_entry_field(field);

    let item = item.as_object().ok_or_else(|| invalid("entry"))?;
    let (Some(node), Some(status)) = (
        item.get("node").and_then(Value::as_object),
        item.get("list_status").and_then(Value::as_object),
    ) else {
        return Err(invalid("entry"));
    };

    let id = match node.get("id") {
        Some(Value::Number(number)) if number.is_i64() || number.is_u64() => number.to_string(),
        Some(Value::String(text)) if !text.trim().is_empty() => text.clone(),
        _ => return Err(invalid("id")),
    };
    let title = match node.get("title") {
        Some(Value::String(title)) if !title.trim().is_empty() => title.trim().to_owned(),
        None | Some(Value::Null) | Some(Value::String(_)) => id.clone(),
        _ => return Err(invalid("title")),
    };

    let mut fields = Fields::new();
    let mut put = |key: &str, value: Value| {
        fields.insert(key.to_owned(), value);
    };

    put(
        "alternative_titles",
        alternative_titles(node.get("alternative_titles"))?,
    );
    put("media_type", text(node, "media_type")?);

    match media_type {
        MediaType::Anime => put("num_episodes", count(node, "num_episodes")?),
        MediaType::Manga => {
            put("num_volumes", count(node, "num_volumes")?);
            put("num_chapters", count(node, "num_chapters")?);
        }
    }

    put("nsfw", text(node, "nsfw")?);
    put("status", text(status, "status")?);
    put("score", score(status)?);

    let (read, repeating, repeats, repeat_value) = match media_type {
        MediaType::Anime => (
            vec!["num_episodes_watched"],
            "is_rewatching",
            "num_times_rewatched",
            "rewatch_value",
        ),
        MediaType::Manga => (
            vec!["num_volumes_read", "num_chapters_read"],
            "is_rereading",
            "num_times_reread",
            "reread_value",
        ),
    };

    for key in read {
        put(key, count(status, key)?);
    }

    put(repeating, flag(status, repeating)?);
    put(repeats, count(status, repeats)?);
    put("priority", count(status, "priority")?);
    put(repeat_value, count(status, repeat_value)?);
    put("tags", tags(status.get("tags"))?);
    put("comments", text(status, "comments")?);
    put("start_date", date(status, "start_date")?);
    put("finish_date", date(status, "finish_date")?);
    put("updated_at", text(status, "updated_at")?);

    Ok(MediaEntry {
        provider_media_id: id,
        title,
        fields,
    })
}

fn text(object: &Map<String, Value>, key: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::String(text)) => Ok(json!(text)),
        _ => Err(API.invalid_entry_field(key)),
    }
}

/// A non-negative integer, or `null` when absent. (MyAnimeList's `0` for "unknown" is turned into `null` by
/// the entry format, not here.)
fn count(object: &Map<String, Value>, key: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(value) => value
            .as_u64()
            .map(Value::from)
            .ok_or_else(|| API.invalid_entry_field(key)),
    }
}

fn flag(object: &Map<String, Value>, key: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Bool(flag)) => Ok(Value::Bool(*flag)),
        _ => Err(API.invalid_entry_field(key)),
    }
}

fn score(status: &Map<String, Value>) -> Result<Value, ProviderError> {
    match status.get("score") {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(value) => value
            .as_u64()
            .filter(|score| *score <= 10)
            .map(Value::from)
            .ok_or_else(|| API.invalid_entry_field("score")),
    }
}

/// Dates are kept as MyAnimeList wrote them (`2017`, `2017-05`, `2017-05-01`).
fn date(status: &Map<String, Value>, key: &str) -> Result<Value, ProviderError> {
    partial_date(status.get(key).unwrap_or(&Value::Null)).map_err(|_| API.invalid_entry_field(key))
}

fn tags(value: Option<&Value>) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(json!([])),
        Some(Value::Array(items)) => {
            if items.iter().all(Value::is_string) {
                Ok(Value::Array(items.clone()))
            } else {
                Err(API.invalid_entry_field("tags"))
            }
        }
        _ => Err(API.invalid_entry_field("tags")),
    }
}

fn alternative_titles(value: Option<&Value>) -> Result<Value, ProviderError> {
    let field = "alternative_titles";

    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Object(titles)) => {
            let synonyms = match titles.get("synonyms") {
                None | Some(Value::Null) => json!([]),
                Some(Value::Array(items)) if items.iter().all(Value::is_string) => Value::Array(items.clone()),
                _ => return Err(API.invalid_entry_field(field)),
            };

            Ok(json!({
                "synonyms": synonyms,
                "en": text(titles, "en").map_err(|_| API.invalid_entry_field(field))?,
                "ja": text(titles, "ja").map_err(|_| API.invalid_entry_field(field))?,
            }))
        }
        _ => Err(API.invalid_entry_field(field)),
    }
}
