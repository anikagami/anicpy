//! Reading, downloading and deleting the application's log files. Spec: `docu/functionality/logs.md`.
//!
//! The `daily` channel writes one JSON object per line (see `config/logging.rs`). A file may also hold plain
//! text lines written before that was set up, so those are read too, and any other line counts as a
//! continuation of the entry above it.

use std::collections::VecDeque;

use laravel::storage::{self, Disk};
use laravel::stream::TryStreamExt;
use laravel::time::{Dates, Timestamp};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::constants::{LOG_DETAILS_CHARS, LOG_SUMMARY_CHARS, LOG_WINDOW_BYTES};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Level {
    Trace,
    Debug,
    Info,
    Warning,
    Error,
}

impl Level {
    /// The framework's JSON names and the text format's upper-case ones.
    fn parse(name: &str) -> Option<Self> {
        match name.to_ascii_lowercase().as_str() {
            "trace" => Some(Self::Trace),
            "debug" => Some(Self::Debug),
            "info" => Some(Self::Info),
            "warn" | "warning" => Some(Self::Warning),
            "error" => Some(Self::Error),
            _ => None,
        }
    }

    pub fn from_query(name: &str) -> Option<Self> {
        Self::parse(name)
    }
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct LogFile {
    pub name: String,
    pub size: u64,
    pub modified_at: Option<Timestamp>,
    /// Whether the application is writing to it right now, so deleting it empties it instead.
    pub writing: bool,
}

#[derive(Debug, Serialize)]
pub struct Entry {
    pub level: Level,
    pub time: String,
    pub summary: String,
    pub details: Option<String>,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Excerpt {
    pub entries: Vec<Entry>,
    /// Whether more entries match than were returned.
    pub has_more: bool,
    /// Whether the file is larger than what is read, so older entries are not listed.
    pub partial: bool,
}

#[derive(Debug, Default)]
pub struct Filter {
    pub level: Option<Level>,
    pub search: String,
    pub limit: usize,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Discarded {
    Deleted,
    Emptied,
}

fn disk() -> laravel::Result<Disk> {
    storage::disk("logs")
}

/// The file the daily channel is writing today. Its files are named by the UTC date.
fn todays_name() -> laravel::Result<String> {
    Ok(format!(
        "laravel.{}.log",
        laravel::now().in_tz("UTC")?.format("%Y-%m-%d")
    ))
}

fn is_log_name(name: &str) -> bool {
    name.ends_with(".log")
        && name
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b'_' | b'-'))
}

/// Every `*.log` file, most recently modified first and, for equal times, by name descending. Only these can
/// be read, downloaded or deleted, so a name taken from a request can never reach another file.
pub async fn files() -> laravel::Result<Vec<LogFile>> {
    let disk = disk()?;
    let today = todays_name()?;
    let names: Vec<String> = disk.files("").try_collect().await?;
    let mut files = Vec::new();

    for name in names.into_iter().filter(|name| is_log_name(name)) {
        let metadata = disk.metadata(&name).await?;

        files.push(LogFile {
            writing: name == today,
            size: metadata.size,
            modified_at: metadata.last_modified.and_then(|time| Timestamp::try_from(time).ok()),
            name,
        });
    }

    files.sort_by(|a, b| b.modified_at.cmp(&a.modified_at).then_with(|| b.name.cmp(&a.name)));

    Ok(files)
}

/// The listed file of that name, if there is one.
pub async fn find(name: &str) -> laravel::Result<Option<LogFile>> {
    Ok(files().await?.into_iter().find(|file| file.name == name))
}

/// Opens the file for download. Only a listed name is served.
pub async fn open(name: &str) -> laravel::Result<Option<storage::ReadFile>> {
    match find(name).await? {
        Some(file) => Ok(Some(disk()?.read_stream(&file.name).await?)),
        None => Ok(None),
    }
}

/// Entries of a listed file, newest first. Only the last 5 MiB is read, however large the file is, and the
/// file is streamed so it never sits in memory whole.
pub async fn excerpt(name: &str, filter: &Filter) -> laravel::Result<Option<Excerpt>> {
    let Some(file) = find(name).await? else {
        return Ok(None);
    };

    let (text, partial) = window(&file.name).await?;
    let needle = filter.search.to_lowercase();
    let mut matching = parse(&text)
        .into_iter()
        .rev()
        .filter(|entry| filter.level.is_none_or(|level| entry.level == level))
        .filter(|entry| needle.is_empty() || entry.body.to_lowercase().contains(&needle));

    let mut entries: Vec<Entry> = matching.by_ref().take(filter.limit).map(Entry::from).collect();
    let has_more = matching.next().is_some();
    entries.shrink_to_fit();

    Ok(Some(Excerpt {
        entries,
        has_more,
        partial,
    }))
}

/// Removes a listed file, or empties it when the application is writing to it: a long-running worker keeps
/// the file open and would otherwise write into one nobody can reach. `None` when the name is not listed.
pub async fn discard(name: &str) -> laravel::Result<Option<Discarded>> {
    let Some(file) = find(name).await? else {
        return Ok(None);
    };
    let disk = disk()?;

    if file.writing {
        disk.put(&file.name, Vec::<u8>::new()).await?;

        Ok(Some(Discarded::Emptied))
    } else {
        disk.delete(&file.name).await?;

        Ok(Some(Discarded::Deleted))
    }
}

/// The tail of the file as text, and whether anything before it was left out.
async fn window(name: &str) -> laravel::Result<(String, bool)> {
    let window = LOG_WINDOW_BYTES as usize;
    let mut stream = disk()?.read_stream(name).await?.stream;
    let mut chunks: VecDeque<_> = VecDeque::new();
    let mut held = 0usize;
    let mut total = 0u64;

    while let Some(chunk) = stream.try_next().await? {
        total += chunk.len() as u64;
        held += chunk.len();
        chunks.push_back(chunk);

        while let Some(front) = chunks.front() {
            if held - front.len() < window {
                break;
            }

            held -= front.len();
            chunks.pop_front();
        }
    }

    let mut bytes: Vec<u8> = chunks.iter().flat_map(|chunk| chunk.iter().copied()).collect();
    let partial = total > LOG_WINDOW_BYTES;

    if bytes.len() > window {
        bytes.drain(..bytes.len() - window);
    }

    let mut text = String::from_utf8_lossy(&bytes).into_owned();

    // The window starts mid-line: that first entry is incomplete, so it is dropped.
    if partial {
        text = text
            .split_once('\n')
            .map(|(_, rest)| rest.to_owned())
            .unwrap_or_default();
    }

    Ok((text, partial))
}

/// An entry before it is cut down for display: the whole text, so a search also finds what is truncated.
struct Parsed {
    level: Level,
    time: String,
    body: String,
}

impl From<Parsed> for Entry {
    fn from(parsed: Parsed) -> Self {
        let (first, rest) = parsed.body.split_once('\n').unwrap_or((&parsed.body, ""));

        let (summary, details) = if first.chars().count() > LOG_SUMMARY_CHARS {
            (cut(first, LOG_SUMMARY_CHARS), Some(parsed.body.as_str()))
        } else {
            (first.to_owned(), Some(rest).filter(|rest| !rest.trim().is_empty()))
        };

        Entry {
            level: parsed.level,
            time: parsed.time,
            summary,
            details: details.map(|details| cut(details.trim_end(), LOG_DETAILS_CHARS)),
        }
    }
}

fn cut(text: &str, limit: usize) -> String {
    match text.char_indices().nth(limit) {
        Some((end, _)) => format!("{}…", &text[..end]),
        None => text.to_owned(),
    }
}

/// Entries oldest first, as they stand in the file.
fn parse(text: &str) -> Vec<Parsed> {
    let mut entries: Vec<Parsed> = Vec::new();

    for line in text.lines().filter(|line| !line.trim().is_empty()) {
        if let Some(entry) = json_entry(line).or_else(|| text_entry(line)) {
            entries.push(entry);
        } else if let Some(last) = entries.last_mut() {
            last.body.push('\n');
            last.body.push_str(line);
        }
    }

    entries
}

fn json_entry(line: &str) -> Option<Parsed> {
    if !line.starts_with('{') {
        return None;
    }

    let Value::Object(mut fields) = serde_json::from_str(line).ok()? else {
        return None;
    };
    let level = Level::parse(fields.get("level")?.as_str()?)?;
    let time = fields.get("time")?.as_str()?.to_owned();
    let mut body = fields
        .get("message")
        .and_then(Value::as_str)
        .unwrap_or_default()
        .to_owned();

    for key in ["time", "level", "message", "trace_id", "span_id"] {
        fields.remove(key);
    }

    // What is left goes under the message in the order the framework wrote it: the request or job that wrote
    // it, fields, context and error. The logging target alone is not worth an expandable row.
    let target = fields.remove("target");
    let others = !fields.is_empty();

    for (key, value) in target
        .filter(|_| others)
        .into_iter()
        .map(|value| ("target".to_owned(), value))
        .chain(fields)
    {
        let text = match value {
            Value::String(text) => text,
            other => serde_json::to_string_pretty(&other).unwrap_or_default(),
        };

        body.push_str(&format!("\n{key}: {text}"));
    }

    Some(Parsed { level, time, body })
}

/// `2026-12-02T11:22:31.400588Z  INFO request{…}: laravel::request: GET /dashboard 200`
fn text_entry(line: &str) -> Option<Parsed> {
    let (time, rest) = line.split_once(char::is_whitespace)?;

    if !time.starts_with("20") || !time.contains('T') {
        return None;
    }

    let rest = rest.trim_start();
    let (level, message) = rest.split_once(char::is_whitespace)?;

    Some(Parsed {
        level: Level::parse(level)?,
        time: time.to_owned(),
        body: message.trim_start().to_owned(),
    })
}
