use laravel::inertia::{self, Page, props};
use laravel::prelude::*;

use crate::actions::lists::{Browse, ListParams, State, entries_page, entry_details};
use crate::models::{DisplaySettings, ListView};
use crate::support::MediaType;

pub async fn anime(Query(params): Query<ListParams>) -> laravel::Result<Page> {
    show(MediaType::Anime, params).await
}

pub async fn manga(Query(params): Query<ListParams>) -> laravel::Result<Page> {
    show(MediaType::Manga, params).await
}

/// One page for both lists. In the paginated view the entries come as numbered pages; in the full view the one
/// page holds every entry that matches.
async fn show(media_type: MediaType, params: ListParams) -> laravel::Result<Page> {
    let browse = Browse::load(media_type, &params).await?;
    let display = DisplaySettings::load().await?;
    let full = display.list_view == ListView::Full;
    let per_page = match (&browse.version, full) {
        (Some(version), true) => u64::from(version.entries).max(1),
        _ => u64::from(display.page_size),
    };

    let entries = match (&browse.selection, browse.state == State::Ready) {
        (Some(selection), true) => Some(selection.clone()),
        _ => None,
    };
    let details = browse.selection.clone().zip(params.entry);
    let page_params = params.clone();

    let filters = serde_json::json!({
        "q": params.q.clone().unwrap_or_default(),
        "status": params.status.clone().unwrap_or_default(),
        "sortBy": params.sort_by.clone().unwrap_or_else(|| "title".to_owned()),
        "sortDirection": if params.sort_direction.as_deref() == Some("desc") { "desc" } else { "asc" },
    });

    Ok(inertia::render(
        match media_type {
            MediaType::Anime => "AnimeList/Index",
            MediaType::Manga => "MangaList/Index",
        },
        props! {
            mediaType => media_type,
            state => browse.state,
            supporting => browse.supporting,
            candidates => browse.candidates,
            connection => browse.connection,
            columns => browse.columns,
            version => browse.version,
            notices => browse.notices,
            statuses => browse.statuses,
            filters,
            fullView => full,
            // Opening an entry reloads only `entry`, so a long list is not read again for it.
            if let Some(selection) = entries {
                entries => inertia::lazy(async move || entries_page(&selection, &page_params, per_page).await),
            }
            if let Some((selection, id)) = details {
                entry => inertia::optional(async move || entry_details(&selection, id).await),
            }
        },
    ))
}
