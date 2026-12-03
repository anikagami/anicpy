//! AniList's GraphQL API: the viewer, and the lists in chunks. Spec: `docu/integrations/anilist.md`.

use std::collections::HashMap;
use std::time::{Duration, Instant};

use laravel::http::client::{self, Backoff, Error, Response};
use laravel::rate_limit::{self, Limit};
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Map, Value, json};

use super::credentials::{ProviderCredentials, RemoteAccount};
use super::http::{Api, asks_to_wait_longer_than};
use crate::constants::{ANILIST_CHUNK_SIZE, ANILIST_MAX_CHUNKS, ANILIST_REQUESTS_PER_MINUTE, ANILIST_RETRIEVAL_BUDGET};
use crate::services::canonical::MediaEntry;
use crate::services::canonical::value::Fields;
use crate::support::{MediaType, ProviderError};

const API: Api = Api::new("AniList");
const ENDPOINT: &str = "https://graphql.anilist.co";
const LONGEST_ACCEPTED_WAIT: Duration = Duration::from_secs(90);
const BUCKET: &str = "anilist:requests";

const VIEWER: &str = "query { Viewer { id name } }";

const ENTRY_FIELDS: &str = "status score(format: POINT_100) progress repeat priority private hiddenFromStatusLists advancedScores notes createdAt updatedAt startedAt { year month day } completedAt { year month day }";

pub async fn fetch_account(credentials: &ProviderCredentials) -> Result<RemoteAccount, ProviderError> {
    let budget = Budget::start();
    let data = query(
        credentials,
        &budget,
        &Limit::per_minute(ANILIST_REQUESTS_PER_MINUTE),
        VIEWER,
        json!({}),
    )
    .await?;

    let viewer = data
        .get("Viewer")
        .and_then(Value::as_object)
        .ok_or_else(|| ProviderError::reauthorization_required("AniList did not recognize the access token."))?;

    let id = viewer.get("id").and_then(Value::as_i64).filter(|id| *id >= 1);
    let name = viewer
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
    fetch_list_paced(credentials, media_type, Limit::per_minute(ANILIST_REQUESTS_PER_MINUTE)).await
}

/// Every request first takes a token from one cache-backed bucket, so concurrent retrievals (several workers,
/// several connections) together stay inside AniList's limit instead of each pacing itself alone.
pub async fn fetch_list_paced(
    credentials: &ProviderCredentials,
    media_type: MediaType,
    limit: Limit,
) -> Result<Vec<MediaEntry>, ProviderError> {
    let budget = Budget::start();
    let user_id = viewer_id(credentials, &budget, &limit).await?;
    let (noun, graphql_type) = match media_type {
        MediaType::Anime => ("an anime", "ANIME"),
        MediaType::Manga => ("a manga", "MANGA"),
    };
    let unreadable_chunk = || API.returned("a list chunk that could not be read");

    let mut entries: Vec<MediaEntry> = Vec::new();
    let mut positions: HashMap<String, usize> = HashMap::new();

    for chunk in 1..=ANILIST_MAX_CHUNKS {
        let variables = json!({
            "userId": user_id,
            "type": graphql_type,
            "chunk": chunk,
            "perChunk": ANILIST_CHUNK_SIZE,
        });
        let data = query(credentials, &budget, &limit, &list_query(media_type), variables).await?;

        let collection = data
            .get("MediaListCollection")
            .and_then(Value::as_object)
            .ok_or_else(unreadable_chunk)?;
        let lists = collection
            .get("lists")
            .and_then(Value::as_array)
            .ok_or_else(unreadable_chunk)?;
        let has_next = collection
            .get("hasNextChunk")
            .and_then(Value::as_bool)
            .ok_or_else(unreadable_chunk)?;

        for list in lists {
            let items = list
                .as_object()
                .and_then(|list| list.get("entries"))
                .and_then(Value::as_array)
                .ok_or_else(unreadable_chunk)?;

            for item in items {
                let entry = map_entry(media_type, item)?;

                // An entry in several lists comes back several times and must be identical each time.
                match positions.get(&entry.provider_media_id) {
                    Some(position) if entries[*position] == entry => {}
                    Some(_) => {
                        return Err(
                            API.inconsistent_list(&format!("{noun} appears more than once with different details"))
                        );
                    }
                    None => {
                        positions.insert(entry.provider_media_id.clone(), entries.len());
                        entries.push(entry);
                    }
                }
            }
        }

        if !has_next {
            return Ok(entries);
        }
    }

    Err(API.inconsistent_list("there are more chunks than a backup will read"))
}

async fn viewer_id(credentials: &ProviderCredentials, budget: &Budget, limit: &Limit) -> Result<i64, ProviderError> {
    let data = query(credentials, budget, limit, VIEWER, json!({})).await?;

    data.get("Viewer")
        .and_then(Value::as_object)
        .ok_or_else(|| ProviderError::reauthorization_required("AniList did not recognize the access token."))?
        .get("id")
        .and_then(Value::as_i64)
        .filter(|id| *id >= 1)
        .ok_or_else(|| API.returned("a profile without an account ID and name"))
}

fn list_query(media_type: MediaType) -> String {
    let (extra, media) = match media_type {
        MediaType::Anime => ("", "episodes"),
        MediaType::Manga => ("progressVolumes customLists", "chapters volumes"),
    };

    format!(
        "query ($userId: Int, $type: MediaType, $chunk: Int, $perChunk: Int) {{ MediaListCollection(userId: $userId, type: $type, chunk: $chunk, perChunk: $perChunk) {{ hasNextChunk lists {{ entries {{ {ENTRY_FIELDS} {extra} media {{ id idMal title {{ romaji english native }} synonyms format isAdult {media} }} }} }} }} }}"
    )
}

/// What is left of the 180 s a whole retrieval may take, so it ends well before the job's own timeout.
struct Budget {
    started: Instant,
}

impl Budget {
    fn start() -> Self {
        Self {
            started: Instant::now(),
        }
    }

    fn remaining(&self) -> Duration {
        ANILIST_RETRIEVAL_BUDGET
            .saturating_sub(self.started.elapsed())
            .max(Duration::from_secs(1))
    }
}

/// One GraphQL request. The body is read before the status is judged, because AniList reports errors as a
/// GraphQL `errors` array, sometimes under a non-200 status.
async fn query(
    credentials: &ProviderCredentials,
    budget: &Budget,
    limit: &Limit,
    query: &str,
    variables: Value,
) -> Result<Map<String, Value>, ProviderError> {
    take_token(limit).await?;

    let result = client::post(ENDPOINT)
        .accept_json()
        .token(&credentials.token)
        .json(json!({ "query": query, "variables": variables }))
        .timeout(30.seconds())
        .total_timeout(budget.remaining())
        .retry(3, Backoff::exponential(2.seconds()))
        .retry_when(|error, _| match error {
            Error::Connection(_) => true,
            Error::Status(response) => {
                !rejects_token(response)
                    && (response.status() == 429 || response.status().is_server_error())
                    && !asks_to_wait_longer_than(response, LONGEST_ACCEPTED_WAIT)
            }
            _ => false,
        })
        .ensure_successful()
        .await;

    let response = match result {
        Ok(response) => response,
        Err(Error::Status(response)) => return Err(status_failure(&response)),
        Err(Error::Connection(_)) => return Err(API.unreachable()),
        Err(_) => return Err(API.unreadable_response()),
    };

    let body = API.object(&response)?;

    if rejects_token(&response) {
        return Err(API.rejected_token());
    }

    if body
        .get("errors")
        .is_some_and(|errors| !errors.is_null() && errors != &json!([]))
    {
        return Err(ProviderError::message("AniList reported an error for the request."));
    }

    body.get("data")
        .and_then(Value::as_object)
        .cloned()
        .ok_or_else(|| API.unreadable_response())
}

/// Waits for a token from the shared bucket. The cache is only a pacing tool: if it fails, the request is
/// reported as not sent rather than risking the account's rate limit.
async fn take_token(limit: &Limit) -> Result<(), ProviderError> {
    loop {
        match rate_limit::attempt(BUCKET, *limit).await {
            Ok(Ok(_)) => return Ok(()),
            Ok(Err(throttled)) => laravel::task::sleep(throttled.retry_after()).await,
            Err(error) => {
                tracing::error!(%error, "The AniList request bucket could not be read");

                return Err(API.unreachable());
            }
        }
    }
}

/// A rejected token is either HTTP 401 or an `errors` item that says so, whatever the HTTP status.
fn rejects_token(response: &Response) -> bool {
    if response.status() == 401 {
        return true;
    }

    let Ok(Value::Object(body)) = response.json::<Value>() else {
        return false;
    };

    body.get("errors").and_then(Value::as_array).is_some_and(|errors| {
        errors.iter().any(|error| {
            let message = error
                .get("message")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_lowercase();

            error.get("status").and_then(Value::as_u64) == Some(401)
                || message.starts_with("invalid token")
                || message.starts_with("unauthorized")
        })
    })
}

fn status_failure(response: &Response) -> ProviderError {
    if rejects_token(response) {
        return API.rejected_token();
    }

    match response.status().as_u16() {
        429 if asks_to_wait_longer_than(response, LONGEST_ACCEPTED_WAIT) => ProviderError::message(
            "AniList is limiting the rate of requests and asked for a longer wait than a backup holds for. Try again later.",
        ),
        429 => ProviderError::message("AniList is limiting the rate of requests. Try again in a minute."),
        status => API.status(status),
    }
}

// --- entry mapping ---------------------------------------------------------------------------------------

fn map_entry(media_type: MediaType, item: &Value) -> Result<MediaEntry, ProviderError> {
    let invalid = |field: &str| API.invalid_entry_field(field);

    let item = item.as_object().ok_or_else(|| invalid("entry"))?;
    let media = item
        .get("media")
        .and_then(Value::as_object)
        .ok_or_else(|| invalid("media"))?;

    let id = media
        .get("id")
        .and_then(Value::as_i64)
        .filter(|id| *id >= 1)
        .ok_or_else(|| invalid("media.id"))?
        .to_string();

    let titles = media
        .get("title")
        .and_then(Value::as_object)
        .ok_or_else(|| invalid("media.title"))?;
    let title_part = |key: &str| text(titles, key, "media.title");
    let (romaji, english, native) = (title_part("romaji")?, title_part("english")?, title_part("native")?);
    let title = [&romaji, &english, &native]
        .into_iter()
        .flat_map(Value::as_str)
        .map(str::trim)
        .find(|title| !title.is_empty())
        .map_or_else(|| id.clone(), str::to_owned);

    let mut fields = Fields::new();
    let mut put = |key: &str, value: Value| {
        fields.insert(key.to_owned(), value);
    };

    // The API's `title` is stored as `titles`: the export uses the key `title` for the display title.
    put(
        "titles",
        json!({ "romaji": romaji, "english": english, "native": native }),
    );
    put("synonyms", strings(media.get("synonyms"), "media.synonyms")?);
    put("format", text(media, "format", "media.format")?);

    match media_type {
        MediaType::Anime => put("episodes", count(media, "episodes", "media.episodes")?),
        MediaType::Manga => {
            put("chapters", count(media, "chapters", "media.chapters")?);
            put("volumes", count(media, "volumes", "media.volumes")?);
        }
    }

    put("idMal", count(media, "idMal", "media.idMal")?);
    put("isAdult", flag(media, "isAdult", "media.isAdult")?);
    put("status", text(item, "status", "status")?);
    put("score", score(item.get("score"), "score")?);
    put("progress", count(item, "progress", "progress")?);

    if media_type == MediaType::Manga {
        put("progressVolumes", count(item, "progressVolumes", "progressVolumes")?);
    }

    put("repeat", count(item, "repeat", "repeat")?);
    put("priority", count(item, "priority", "priority")?);
    put("private", flag(item, "private", "private")?);
    put(
        "hiddenFromStatusLists",
        flag(item, "hiddenFromStatusLists", "hiddenFromStatusLists")?,
    );

    if media_type == MediaType::Manga {
        put("customLists", custom_lists(item.get("customLists"))?);
    }

    put("advancedScores", advanced_scores(item.get("advancedScores"))?);
    put("notes", text(item, "notes", "notes")?);
    put("startedAt", partial_date(item.get("startedAt"), "startedAt")?);
    put("completedAt", partial_date(item.get("completedAt"), "completedAt")?);
    put("createdAt", timestamp(item.get("createdAt"), "createdAt")?);
    put("updatedAt", timestamp(item.get("updatedAt"), "updatedAt")?);

    Ok(MediaEntry {
        provider_media_id: id,
        title,
        fields,
    })
}

fn text(object: &Map<String, Value>, key: &str, field: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::String(text)) => Ok(json!(text)),
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn count(object: &Map<String, Value>, key: &str, field: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(value) => value
            .as_u64()
            .map(Value::from)
            .ok_or_else(|| API.invalid_entry_field(field)),
    }
}

fn flag(object: &Map<String, Value>, key: &str, field: &str) -> Result<Value, ProviderError> {
    match object.get(key) {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Bool(flag)) => Ok(Value::Bool(*flag)),
        _ => Err(API.invalid_entry_field(field)),
    }
}

fn strings(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(json!([])),
        Some(Value::Array(items)) if items.iter().all(Value::is_string) => Ok(Value::Array(items.clone())),
        _ => Err(API.invalid_entry_field(field)),
    }
}

/// A number from 0 to 100, as an integer or a finite float.
fn score(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Number(number)) => number
            .as_f64()
            .filter(|score| score.is_finite() && (0.0..=100.0).contains(score))
            .map(|_| Value::Number(number.clone()))
            .ok_or_else(|| API.invalid_entry_field(field)),
        _ => Err(API.invalid_entry_field(field)),
    }
}

/// Criterion → non-negative finite number.
fn advanced_scores(value: Option<&Value>) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(Value::Array(items)) if items.is_empty() => Ok(Value::Null),
        Some(Value::Object(scores)) => {
            let valid = scores
                .values()
                .all(|score| score.as_f64().is_some_and(|score| score.is_finite() && score >= 0.0));

            if valid {
                Ok(Value::Object(scores.clone()))
            } else {
                Err(API.invalid_entry_field("advancedScores"))
            }
        }
        _ => Err(API.invalid_entry_field("advancedScores")),
    }
}

/// `{name: bool}`, as AniList sends it.
fn custom_lists(value: Option<&Value>) -> Result<Value, ProviderError> {
    match value {
        None | Some(Value::Null) => Ok(json!({})),
        Some(Value::Object(lists)) if lists.values().all(Value::is_boolean) => Ok(Value::Object(lists.clone())),
        Some(Value::Array(items)) if items.is_empty() => Ok(json!({})),
        _ => Err(API.invalid_entry_field("customLists")),
    }
}

/// `{year, month, day}` as one text that may stop at the month or the year; `null` when every part is.
fn partial_date(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    let invalid = || API.invalid_entry_field(field);

    let parts = match value {
        None | Some(Value::Null) => return Ok(Value::Null),
        Some(Value::Object(parts)) => parts,
        _ => return Err(invalid()),
    };
    let part = |key: &str| match parts.get(key) {
        None | Some(Value::Null) => Ok(None),
        Some(value) => value.as_u64().map(Some).ok_or_else(invalid),
    };
    let (year, month, day) = (part("year")?, part("month")?, part("day")?);

    let text = match (year, month, day) {
        (None, None, None) => return Ok(Value::Null),
        (Some(year), None, None) => format!("{year:04}"),
        (Some(year), Some(month), None) => format!("{year:04}-{month:02}"),
        (Some(year), Some(month), Some(day)) => format!("{year:04}-{month:02}-{day:02}"),
        _ => return Err(invalid()),
    };

    crate::services::canonical::value::partial_date(&Value::String(text.clone()))
        .map(|_| Value::String(text))
        .map_err(|_| invalid())
}

/// A Unix timestamp as ISO-8601 UTC text.
fn timestamp(value: Option<&Value>, field: &str) -> Result<Value, ProviderError> {
    let invalid = || API.invalid_entry_field(field);

    match value {
        None | Some(Value::Null) => Ok(Value::Null),
        Some(value) => {
            let seconds = value.as_i64().filter(|seconds| *seconds >= 0).ok_or_else(invalid)?;
            let moment = Timestamp::from_second(seconds).map_err(|_| invalid())?;

            Ok(Value::String(moment.strftime("%Y-%m-%dT%H:%M:%S+00:00").to_string()))
        }
    }
}
