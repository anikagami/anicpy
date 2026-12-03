use laravel::prelude::*;

use crate::actions::connections::find_by_uuid;
use crate::actions::snapshots::{SnapshotError, prune};
use crate::support::{MediaType, ToastKind, flash_toast};

#[laravel::query]
pub struct Selected {
    connection: Option<String>,
    list: Option<String>,
}

/// `DELETE /snapshots/expired?connection=…&list=…`: applies the account's retention to one list now.
pub async fn destroy(Query(selected): Query<Selected>) -> laravel::Result<Redirect> {
    let connection = match selected.connection.as_deref() {
        Some(id) => find_by_uuid(id).await?,
        None => None,
    };
    let Some(connection) = connection else {
        flash_toast(ToastKind::Danger, "That connection no longer exists.")?;

        return Ok(Redirect::to("/snapshots"));
    };

    let (media_type, list) = match selected.list.as_deref() {
        Some("manga") => (MediaType::Manga, "manga"),
        _ => (MediaType::Anime, "anime"),
    };

    match prune(&connection, media_type).await {
        Ok(1) => flash_toast(ToastKind::Success, "Deleted 1 snapshot.")?,
        Ok(count) => flash_toast(ToastKind::Success, format!("Deleted {count} snapshots."))?,
        Err(SnapshotError::InProgress) => flash_toast(ToastKind::Warning, SnapshotError::InProgress.to_string())?,
        Err(SnapshotError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::to(format!(
        "/snapshots?connection={}&list={list}",
        connection.uuid
    )))
}
