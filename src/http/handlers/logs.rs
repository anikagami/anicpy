use laravel::inertia::{self, Page, props};
use laravel::prelude::*;

use crate::actions::logs::{self, Discarded, Filter, Level};
use crate::constants::LOG_PAGE_SIZE;
use crate::support::{ToastKind, flash_toast};

/// The most entries one request lists, however often "Show more" is pressed.
const MOST_ENTRIES: usize = 2_000;

#[laravel::query]
pub struct IndexQuery {
    file: Option<String>,
    level: Option<String>,
    q: Option<String>,
    limit: Option<usize>,
}

/// `GET /settings/logs`. The file list and filters come at once; the entries are a deferred prop, since
/// reading a large file takes a moment.
pub async fn index(Query(query): Query<IndexQuery>) -> laravel::Result<Page> {
    let files = logs::files().await?;
    let selected = query
        .file
        .as_deref()
        .and_then(|name| files.iter().find(|file| file.name == name))
        .or(files.first())
        .map(|file| file.name.clone());

    let level = query.level.as_deref().and_then(Level::from_query);
    let search = query.q.clone().unwrap_or_default();
    let limit = query.limit.unwrap_or(LOG_PAGE_SIZE).clamp(LOG_PAGE_SIZE, MOST_ENTRIES);
    let filter = Filter {
        level,
        search: search.clone(),
        limit,
    };

    let excerpt = selected.clone().map(|name| {
        inertia::defer(async move || -> laravel::Result<_> {
            logs::excerpt(&name, &filter)
                .await?
                .ok_or_else(|| laravel::abort_with(404, "That log file no longer exists."))
        })
    });

    Ok(inertia::render(
        "Settings/Logs",
        props! {
            files => files,
            file => selected,
            filters => serde_json::json!({ "level": level, "q": search }),
            limit,
            if let Some(excerpt) = excerpt {
                excerpt => excerpt,
            }
        },
    ))
}

/// `DELETE /settings/logs/{file}`: removes the file, or empties it while it is being written.
pub async fn destroy(Params(file): Params<String>) -> laravel::Result<Redirect> {
    match logs::discard(&file).await {
        Ok(Some(Discarded::Deleted)) => flash_toast(ToastKind::Success, "Log file deleted.")?,
        Ok(Some(Discarded::Emptied)) => flash_toast(ToastKind::Success, "Log file emptied.")?,
        Ok(None) => flash_toast(ToastKind::Danger, "That log file no longer exists.")?,
        Err(error) => {
            tracing::warn!(%error, "A log file could not be deleted");
            flash_toast(ToastKind::Danger, "The log file could not be deleted.")?;
        }
    }

    Ok(Redirect::to("/settings/logs"))
}
