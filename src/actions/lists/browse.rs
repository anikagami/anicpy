use std::collections::HashSet;

use laravel::db;
use laravel::pagination::Paginator;
use laravel::time::Timestamp;
use serde::Serialize;
use serde_json::Value;

use super::titles::Titles;
use crate::actions::snapshot_pages::Candidate;
use crate::models::{Connection, ConnectionList, DisplaySettings, ListEntry, ListVersion, TitleLanguage};
use crate::services::canonical::{EntryFormat, ListField};
use crate::support::{AccountLabel, ConnectionStatus, MediaType, Provider};

/// What the address asks for. Unknown values are ignored rather than refused.
#[laravel::query]
#[derive(Clone)]
pub struct ListParams {
    pub connection: Option<String>,
    pub q: Option<String>,
    pub status: Option<String>,
    #[serde(rename = "sortBy")]
    pub sort_by: Option<String>,
    #[serde(rename = "sortDirection")]
    pub sort_direction: Option<String>,
    /// The entry whose details are wanted, loaded by a partial reload.
    pub entry: Option<i64>,
}

/// Which of the page's situations applies.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum State {
    NoAccounts,
    /// Accounts exist but none supplies this kind of list.
    Unsupported,
    /// The list is on but was never backed up.
    NeverBackedUp,
    /// The list is off and was never backed up.
    Disabled,
    Empty,
    Ready,
}

/// Which columns the provider has data for.
#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct Columns {
    pub status: bool,
    pub progress: bool,
    pub chapters: bool,
    pub volumes: bool,
    pub score: bool,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Shown {
    pub id: String,
    #[serde(flatten)]
    pub label: AccountLabel,
    pub status: ConnectionStatus,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct VersionLine {
    pub number: u32,
    pub entries: u32,
    pub created_at: Timestamp,
}

#[derive(Debug, Serialize)]
pub struct StatusCount {
    pub value: String,
    pub count: u64,
}

#[derive(Debug, Serialize)]
pub struct Count {
    pub done: i64,
    pub total: Option<i64>,
}

#[derive(Debug, Serialize)]
pub struct EntryRow {
    pub id: i64,
    pub title: String,
    /// The entry's page on the provider.
    pub url: Option<String>,
    pub status: Option<String>,
    pub progress: Option<Count>,
    pub chapters: Option<Count>,
    pub volumes: Option<Count>,
    pub score: Option<String>,
}

/// The version being browsed, for loading its entries and details.
#[derive(Clone, Debug)]
pub struct Selection {
    pub version_id: i64,
    pub provider: Option<Provider>,
    pub media_type: MediaType,
    pub title_language: TitleLanguage,
}

impl Selection {
    pub(super) fn titles(&self) -> Titles {
        Titles::new(self.format(), self.title_language)
    }

    pub fn format(&self) -> Option<EntryFormat> {
        self.provider
            .and_then(|provider| provider.entry_format(self.media_type))
    }
}

/// Everything about the page except the entries themselves.
#[derive(Debug)]
pub struct Browse {
    pub state: State,
    /// Providers that supply this kind of list, for the page that has nothing to browse.
    pub supporting: Vec<&'static str>,
    pub candidates: Vec<Candidate>,
    pub connection: Option<Shown>,
    pub columns: Columns,
    pub version: Option<VersionLine>,
    pub notices: Vec<String>,
    pub statuses: Vec<StatusCount>,
    pub selection: Option<Selection>,
}

impl Browse {
    pub async fn load(media_type: MediaType, params: &ListParams) -> laravel::Result<Self> {
        let connections = Connection::query()
            .order_by(Connection::provider)
            .order_by(Connection::username)
            .get()
            .await?;

        let lists: Vec<ConnectionList> = ConnectionList::query()
            .filter(ConnectionList::media_type.eq(media_type))
            .get()
            .await?;
        let backed_up: HashSet<i64> = lists
            .iter()
            .filter(|list| list.current_version_id.is_some())
            .map(|list| list.connection_id)
            .collect();

        let candidates: Vec<&Connection> = connections
            .iter()
            .filter(|connection| {
                backed_up.contains(&connection.id)
                    || Provider::from_identifier(&connection.provider)
                        .is_some_and(|provider| provider.supports(media_type))
            })
            .collect();

        let mut browse = Self {
            state: State::NoAccounts,
            supporting: Provider::ALL
                .into_iter()
                .filter(|provider| provider.supports(media_type))
                .map(Provider::name)
                .collect(),
            candidates: candidates.iter().copied().map(Candidate::of).collect(),
            connection: None,
            columns: Columns::default(),
            version: None,
            notices: Vec::new(),
            statuses: Vec::new(),
            selection: None,
        };

        if connections.is_empty() {
            return Ok(browse);
        }

        let chosen = params
            .connection
            .as_deref()
            .and_then(|id| candidates.iter().find(|connection| connection.uuid.to_string() == id))
            .or_else(|| candidates.first())
            .copied();

        let Some(connection) = chosen else {
            browse.state = State::Unsupported;

            return Ok(browse);
        };

        browse.connection = Some(Shown {
            id: connection.uuid.to_string(),
            label: connection.into(),
            status: connection.status,
        });

        let list = lists.iter().find(|list| list.connection_id == connection.id);
        let version = match list.and_then(|list| list.current_version_id) {
            Some(id) => ListVersion::find(id).await?,
            None => None,
        };

        let Some(version) = version else {
            browse.state = if list.is_some_and(|list| list.enabled) {
                State::NeverBackedUp
            } else {
                State::Disabled
            };

            return Ok(browse);
        };

        let provider = Provider::from_identifier(&connection.provider);
        let selection = Selection {
            version_id: version.id,
            provider,
            media_type,
            title_language: DisplaySettings::load().await?.title_language,
        };
        browse.columns = columns(&selection);
        browse.state = if version.entry_count == 0 {
            State::Empty
        } else {
            State::Ready
        };
        browse.version = Some(VersionLine {
            number: version.version_number,
            entries: version.entry_count,
            created_at: version.created_at,
        });

        match connection.status {
            ConnectionStatus::Disconnected => browse
                .notices
                .push("This account is disconnected. You are browsing its last backup.".to_owned()),
            ConnectionStatus::ReauthorizationRequired => browse
                .notices
                .push("This account must be authorized again. You are browsing its last backup.".to_owned()),
            ConnectionStatus::Connected => {}
        }

        if !list.is_some_and(|list| list.enabled) {
            let noun = match media_type {
                MediaType::Anime => "anime list",
                MediaType::Manga => "manga list",
            };

            browse.notices.push(format!(
                "The {noun} is no longer backed up for this account. You are browsing its last backup."
            ));
        }

        if let Some(path) = selection.format().and_then(|format| format.path(ListField::Status)) {
            browse.statuses = status_counts(version.id, path).await?;
        }

        browse.selection = Some(selection);

        Ok(browse)
    }
}

fn columns(selection: &Selection) -> Columns {
    let Some(format) = selection.format() else {
        return Columns::default();
    };
    let has = |field| format.path(field).is_some();

    Columns {
        status: has(ListField::Status),
        progress: has(ListField::EpisodesWatched),
        chapters: has(ListField::ChaptersRead),
        volumes: has(ListField::VolumesRead),
        score: has(ListField::Score),
    }
}

async fn status_counts(version_id: i64, path: &str) -> laravel::Result<Vec<StatusCount>> {
    let json_path = format!("$.{path}");
    let rows = db::query!(
        "SELECT json_extract(data, {json_path}) AS status, COUNT(*) AS total FROM list_entries \
         WHERE list_version_id = {version_id} GROUP BY 1 ORDER BY 1"
    )
    .select()
    .await?;

    let mut counts = Vec::new();

    for row in rows {
        if let Some(value) = row.try_get::<Option<String>>("status")? {
            counts.push(StatusCount {
                value,
                count: row.try_get::<i64>("total")?.cast_unsigned(),
            });
        }
    }

    Ok(counts)
}

fn escape_like(text: &str) -> String {
    text.replace('\\', "\\\\").replace('%', "\\%").replace('_', "\\_")
}

enum Sort {
    Title,
    Text(&'static str),
    Number(&'static str),
}

/// Only columns the provider has data for can be sorted on; anything else is ignored.
fn sort(selection: &Selection, requested: Option<&str>) -> Sort {
    let Some(format) = selection.format() else {
        return Sort::Title;
    };
    let field = match requested {
        Some("status") => (ListField::Status, false),
        Some("progress") => (ListField::EpisodesWatched, true),
        Some("chapters") => (ListField::ChaptersRead, true),
        Some("volumes") => (ListField::VolumesRead, true),
        Some("score") => (ListField::Score, true),
        _ => return Sort::Title,
    };

    match format.path(field.0) {
        Some(path) if field.1 => Sort::Number(path),
        Some(path) => Sort::Text(path),
        None => Sort::Title,
    }
}

/// One page of the version's entries, filtered and sorted. Titles sort case-insensitively, counts and scores
/// numerically (an entry without one sorts lowest), and every other sort falls back to title and then id.
pub async fn entries_page(
    selection: &Selection,
    params: &ListParams,
    per_page: u64,
) -> laravel::Result<Paginator<EntryRow>> {
    let format = selection.format();
    let path = |field| format.and_then(|format| format.path(field));
    let titles = selection.titles();
    let mut query = ListEntry::query().filter(ListEntry::list_version_id.eq(selection.version_id));

    if let Some(search) = params.q.as_deref().map(str::trim).filter(|search| !search.is_empty()) {
        let pattern = format!("%{}%", escape_like(search));

        let mut matches = titles.matching(&pattern);

        if let Some(notes) = path(ListField::Notes) {
            let notes = format!("$.{notes}");

            matches.push(db::raw!("json_extract(data, {notes}) LIKE {pattern} ESCAPE char(92)").into());
        }

        query = query.filter(db::any(matches));
    }

    if let (Some(status), Some(status_path)) = (
        params.status.as_deref().filter(|status| !status.is_empty()),
        path(ListField::Status),
    ) {
        let status_path = format!("$.{status_path}");

        query = query.filter(db::raw!("json_extract(data, {status_path}) = {status}"));
    }

    let descending = params.sort_direction.as_deref() == Some("desc");
    let title = || titles.order();

    query = match sort(selection, params.sort_by.as_deref()) {
        Sort::Title => {
            let ordering = if descending { title().desc() } else { title().asc() };

            query.order_by(ordering).order_by(ListEntry::id)
        }
        Sort::Text(sort_path) => {
            let sort_path = format!("$.{sort_path}");
            let primary = db::raw!("json_extract(data, {sort_path}) COLLATE NOCASE");

            query
                .order_by(if descending { primary.desc() } else { primary.asc() })
                .order_by(title().asc())
                .order_by(ListEntry::id)
        }
        Sort::Number(sort_path) => {
            let sort_path = format!("$.{sort_path}");
            let primary = db::raw!("CAST(json_extract(data, {sort_path}) AS REAL)");

            query
                .order_by(if descending { primary.desc() } else { primary.asc() })
                .order_by(title().asc())
                .order_by(ListEntry::id)
        }
    };

    let page = query.paginate(per_page).await?.with_query_string();

    Ok(page.map(|entry| row(&entry, selection, &titles)))
}

fn row(entry: &ListEntry, selection: &Selection, titles: &Titles) -> EntryRow {
    let format = selection.format();
    let value = |field| {
        format
            .and_then(|format| format.path(field))
            .map(|path| lookup(&entry.data, path))
    };
    let count = |done, total| -> Option<Count> {
        let done = value(done)?.as_i64()?;

        Some(Count {
            done,
            total: value(total).and_then(Value::as_i64).filter(|total| *total > 0),
        })
    };

    EntryRow {
        id: entry.id,
        title: titles.of(entry),
        url: selection
            .provider
            .and_then(|provider| provider.media_url(selection.media_type, &entry.provider_media_id)),
        status: value(ListField::Status).and_then(text),
        progress: count(ListField::EpisodesWatched, ListField::EpisodesTotal),
        chapters: count(ListField::ChaptersRead, ListField::ChaptersTotal),
        volumes: count(ListField::VolumesRead, ListField::VolumesTotal),
        score: value(ListField::Score).and_then(text),
    }
}

/// The value at a dotted path of a stored record, `null` when any step is missing.
pub(super) fn lookup<'a>(record: &'a Value, path: &str) -> &'a Value {
    path.split('.')
        .try_fold(record, |value, key| value.get(key))
        .unwrap_or(&Value::Null)
}

fn text(value: &Value) -> Option<String> {
    match value {
        Value::Null => None,
        Value::String(text) => Some(text.clone()),
        other => Some(other.to_string()),
    }
}
