//! Anica's REST API: identity and the anime list, read page by page and accepted only when provably complete.
//! Spec: `docu/integrations/anica.md`.

use std::collections::HashSet;
use std::time::Duration;

use laravel::http::client::{self, Error, Response};
use laravel::time::ToSpan;
use serde_json::{Map, Value, json};

use super::credentials::{ProviderCredentials, RemoteAccount};
use super::http::{Api, asks_to_wait_longer_than};
use crate::constants::{ANICA_MAX_PAGES, ANICA_PAGE_SIZE};
use crate::services::canonical::MediaEntry;
use crate::services::canonical::value::{Fields, calendar_date};
use crate::support::{MediaType, ProviderError};

const API: Api = Api::new("Anica");
const MAX_ACCEPTED_WAIT: Duration = Duration::from_secs(120);
const DEFAULT_SCOPE: &str = "account:read";

pub async fn fetch_account(credentials: &ProviderCredentials) -> Result<RemoteAccount, ProviderError> {
    let profile = get(credentials, "/me", &[]).await?;
    let data = profile.get("data").and_then(Value::as_object);

    let id = data.and_then(|data| data.get("id")).and_then(integer);
    let username = data
        .and_then(|data| data.get("username"))
        .and_then(Value::as_str)
        .map(str::trim)
        .filter(|name| !name.is_empty());

    match (id, username) {
        (Some(id), Some(username)) => Ok(RemoteAccount {
            id: id.to_string(),
            username: username.to_owned(),
        }),
        _ => Err(API.returned("a profile without an account ID and username")),
    }
}

pub async fn fetch_list(
    credentials: &ProviderCredentials,
    media_type: MediaType,
) -> Result<Vec<MediaEntry>, ProviderError> {
    if media_type != MediaType::Anime {
        return Err(ProviderError::message("The provider does not supply a list of manga."));
    }

    let mut entries = Vec::new();
    let mut seen = HashSet::new();
    let mut first_page: Option<(u64, u64)> = None;

    for page in 1u64.. {
        let query = [
            ("page", page.to_string()),
            ("per_page", ANICA_PAGE_SIZE.to_string()),
            ("include", "reminder,note".to_owned()),
        ];
        let body = get(credentials, "/me/animelist", &query).await?;
        let page_info = PageInfo::read(&body).ok_or_else(|| API.returned("a list page that could not be read"))?;

        if page_info.current != page {
            return Err(inconsistent("the pages are not consecutive"));
        }

        let (last_page, total) = *first_page.get_or_insert((page_info.last, page_info.total));

        if page_info.last != last_page || page_info.total != total {
            return Err(inconsistent("the page count or total changed between pages"));
        }

        if total == 0 && (last_page != 1 || !page_info.items.is_empty()) {
            return Err(inconsistent("a total of zero requires a single page without entries"));
        }

        if last_page > ANICA_MAX_PAGES as u64 {
            return Err(inconsistent("there are more pages than a backup will read"));
        }

        if (page_info.current == last_page) != page_info.next_is_null {
            return Err(inconsistent("the next link disagrees with the last page"));
        }

        for item in page_info.items {
            let entry = map_entry(item)?;

            if !seen.insert(entry.provider_media_id.clone()) {
                return Err(inconsistent("an anime appears more than once"));
            }

            entries.push(entry);
        }

        if entries.len() as u64 > total {
            return Err(inconsistent("there are more entries than the reported total"));
        }

        if page_info.current == last_page {
            if entries.len() as u64 != total {
                return Err(inconsistent("fewer entries arrived than the reported total"));
            }

            return Ok(entries);
        }
    }

    unreachable!("the loop ends on the last page")
}

fn inconsistent(reason: &str) -> ProviderError {
    API.inconsistent_list(reason)
}

struct PageInfo<'a> {
    current: u64,
    last: u64,
    total: u64,
    next_is_null: bool,
    items: &'a [Value],
}

impl<'a> PageInfo<'a> {
    fn read(body: &'a Map<String, Value>) -> Option<Self> {
        let items = body.get("data")?.as_array()?;
        let next = body.get("links")?.as_object()?.get("next")?;
        let meta = body.get("meta")?.as_object()?;
        let count = |key: &str, minimum: u64| meta.get(key)?.as_u64().filter(|value| *value >= minimum);

        let next_is_null = match next {
            Value::Null => true,
            Value::String(text) if !text.is_empty() => false,
            _ => return None,
        };

        Some(Self {
            current: count("current_page", 1)?,
            last: count("last_page", 1)?,
            total: count("total", 0)?,
            next_is_null,
            items,
        })
    }
}

/// One GET, with a `429` retried up to three times (a missing `Retry-After` waits five seconds) unless it asks
/// for more than two minutes. The token only ever goes to the configured API origin.
async fn get(
    credentials: &ProviderCredentials,
    path: &str,
    query: &[(&str, String)],
) -> Result<Map<String, Value>, ProviderError> {
    let base = laravel::config()
        .section::<crate::config::anicpy::Anicpy>()
        .anica_api_url()
        .map_err(ProviderError::message)?;

    let result = client::get(format!("{base}{path}"))
        .accept_json()
        .token(&credentials.token)
        .query(query)
        .timeout(30.seconds())
        .total_timeout(150.seconds())
        .retry(4, 5.seconds())
        .retry_when(|error, _| {
            error.response().is_some_and(|response| {
                response.status() == 429 && !asks_to_wait_longer_than(response, MAX_ACCEPTED_WAIT)
            })
        })
        .ensure_successful()
        .await;

    match result {
        Ok(response) => API.object(&response),
        Err(Error::Status(response)) => Err(status_failure(&response)),
        Err(Error::Connection(_)) => Err(API.unreachable()),
        Err(_) => Err(API.unreadable_response()),
    }
}

fn status_failure(response: &Response) -> ProviderError {
    match response.status().as_u16() {
        401 => API.rejected_token(),
        403 => ProviderError::reauthorization_required(format!(
            "Anica refused the request because the access token lacks the required scope ({}). Authorize the account again.",
            missing_scope(response)
        )),
        422 => ProviderError::message("Anica rejected the request as invalid (HTTP 422)."),
        429 if asks_to_wait_longer_than(response, MAX_ACCEPTED_WAIT) => ProviderError::message(
            "Anica is rate limiting requests and asked for a longer wait than a backup holds for. Try again later.",
        ),
        429 => ProviderError::message("Anica is rate limiting requests. Try again later."),
        status => API.status(status),
    }
}

/// The scope named in `WWW-Authenticate: ... scope="..."`, when it is plain text.
fn missing_scope(response: &Response) -> String {
    response
        .header("www-authenticate")
        .and_then(|header| header.split_once("scope=\"")?.1.split_once('"').map(|(scope, _)| scope))
        .filter(|scope| {
            (1..=100).contains(&scope.len())
                && scope
                    .chars()
                    .all(|c| c.is_ascii_alphanumeric() || matches!(c, ':' | '_' | '.' | '-' | ' '))
        })
        .unwrap_or(DEFAULT_SCOPE)
        .to_owned()
}

fn integer(value: &Value) -> Option<i64> {
    value.as_i64()
}

// --- entry mapping ---------------------------------------------------------------------------------------

/// A raw list item as Anica sends it, mapped strictly: an item of the wrong shape fails the whole list, because
/// repairing it would be recorded as a spurious change.
fn map_entry(item: &Value) -> Result<MediaEntry, ProviderError> {
    let invalid = |field: &str| API.invalid_entry_field(field);

    let item = item.as_object().ok_or_else(|| invalid("entry"))?;
    let anime = item
        .get("anime")
        .and_then(Value::as_object)
        .ok_or_else(|| invalid("anime"))?;

    let id = match anime.get("id") {
        Some(Value::Number(number)) if number.is_i64() || number.is_u64() => number.to_string(),
        Some(Value::String(text)) if !text.trim().is_empty() => text.clone(),
        _ => return Err(invalid("anime.id")),
    };

    let titles = match anime.get("title") {
        Some(Value::Object(titles)) => titles,
        None | Some(Value::Null) => &Map::new(),
        _ => return Err(invalid("anime.title")),
    };
    let title_of = |key: &str, field: &str| nullable_string(titles.get(key), field);
    let (romaji, english, japanese) = (
        title_of("ro", "anime.title.ro")?,
        title_of("en", "anime.title.en")?,
        title_of("jp", "anime.title.jp")?,
    );
    let title = [&romaji, &english, &japanese]
        .into_iter()
        .flatten()
        .map(|title| title.trim())
        .find(|title| !title.is_empty())
        .map_or_else(|| id.clone(), str::to_owned);

    let external = |key: &str, field: &str| -> Result<Value, ProviderError> {
        let external_ids = anime.get("external_ids").and_then(Value::as_object);

        match external_ids.and_then(|ids| ids.get(key)) {
            None | Some(Value::Null) => Ok(Value::Null),
            Some(Value::String(text)) => Ok(json!(text)),
            Some(Value::Number(number)) if number.is_i64() || number.is_u64() => Ok(json!(number.to_string())),
            _ => Err(invalid(field)),
        }
    };

    let mut fields = Fields::new();
    fields.insert("title_english".into(), string_value(english));
    fields.insert("title_japanese".into(), string_value(japanese));
    fields.insert(
        "type".into(),
        string_value(nullable_string(anime.get("type"), "anime.type")?),
    );
    fields.insert(
        "airing_status".into(),
        string_value(nullable_string(anime.get("status"), "anime.status")?),
    );
    fields.insert("is_nsfw".into(), nullable_bool(anime.get("is_nsfw"), "anime.is_nsfw")?);
    fields.insert("anilist_id".into(), external("anilist", "anime.external_ids.anilist")?);
    fields.insert(
        "myanimelist_id".into(),
        external("myanimelist", "anime.external_ids.myanimelist")?,
    );
    fields.insert(
        "episodes_total".into(),
        nullable_count(anime.get("episode_count"), "anime.episode_count")?,
    );
    fields.insert(
        "reported_episode_count".into(),
        nullable_count(anime.get("reported_ep_count"), "anime.reported_ep_count")?,
    );
    fields.insert(
        "status".into(),
        string_value(nullable_string(item.get("status"), "status")?),
    );
    fields.insert("score".into(), Value::Null);
    fields.insert(
        "episodes_watched".into(),
        item.get("watched_episodes")
            .and_then(Value::as_u64)
            .map(Value::from)
            .ok_or_else(|| invalid("watched_episodes"))?,
    );
    fields.insert(
        "started_at".into(),
        day(item.get("started_watching_on"), "started_watching_on")?,
    );
    fields.insert(
        "completed_at".into(),
        day(item.get("completed_watching_on"), "completed_watching_on")?,
    );
    fields.insert(
        "watched_episode_numbers".into(),
        episode_numbers(item.get("watched_episode_numbers"))?,
    );
    fields.insert("note".into(), note(item.get("note"))?);
    fields.insert("reminder".into(), reminder(item.get("reminder"))?);

    Ok(MediaEntry {
        provider_media_id: id,
        title,
        fields,
    })
}

fn string_value(value: Option<String>) -> Value {
    value.map_or(Value::Null, Value::String)
}

fn nullable_string(value: Option<&Value>, field: &str) -> Result<Option<String>, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(None),
        Some(Value::String(text)) => Ok(Some(text.clone())),
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn nullable_bool(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Bool(flag)) => Ok(Value::Bool(*flag)),
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn nullable_count(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(value) => value
            .as_u64()
            .map(Value::from)
            .ok_or_else(|| API.invalid_entry_field(field)),
    }
}

/// `YYYY-MM-DD`; a time after it (`T…` or a space) is ignored so the calendar day never shifts.
fn day(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::String(text)) => {
            let date = match text.get(10..11) {
                Some("T" | " ") => &text[..10],
                _ => text,
            };

            calendar_date(&Value::String(date.to_owned())).map_err(|_| API.invalid_entry_field(field))
        }
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn episode_numbers(value: Option<&Value>) -> Result<Value, ProviderError> {
    let field = "watched_episode_numbers";

    match value {
        None | Some(Value::Null) => Ok(json!([])),
        Some(Value::Array(items)) => {
            let mut numbers = items
                .iter()
                .map(|item| item.as_i64().ok_or_else(|| API.invalid_entry_field(field)))
                .collect::<Result<Vec<_>, _>>()?;
            numbers.sort_unstable();

            Ok(json!(numbers))
        }
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn note(value: Option<&Value>) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Object(note)) => Ok(json!({
            "body": string_value(nullable_string(note.get("body"), "note.body")?),
            "updated_at": string_value(nullable_string(note.get("updated_at"), "note.updated_at")?),
        })),
        _ => Err(API.invalid_entry_field("note")),
    }
}

fn reminder(value: Option<&Value>) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Object(reminder)) => {
            let when_finished = match reminder.get("when_finished") {
                None | Some(Value::Null) => false,
                Some(Value::Bool(flag)) => *flag,
                _ => return Err(API.invalid_entry_field("reminder.when_finished")),
            };

            Ok(json!({
                "remind_at": string_value(nullable_string(reminder.get("remind_at"), "reminder.remind_at")?),
                "when_finished": when_finished,
            }))
        }
        _ => Err(API.invalid_entry_field("reminder")),
    }
}
