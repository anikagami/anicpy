use laravel::inertia::{self, Page, props};
use laravel::prelude::*;

use crate::actions::sync_history::load;

#[laravel::query]
pub struct IndexQuery {
    connection: Option<String>,
    status: Option<String>,
    page: Option<u64>,
}

pub async fn index(Query(query): Query<IndexQuery>) -> laravel::Result<Page> {
    let history = load(query.connection.as_deref(), query.status.as_deref(), query.page).await?;

    Ok(inertia::render(
        "SyncHistory/Index",
        props! {
            candidates => history.candidates,
            filters => history.filters,
            runs => history.runs,
            any => history.any,
        },
    ))
}
