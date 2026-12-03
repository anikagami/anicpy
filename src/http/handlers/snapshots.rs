use laravel::http::Download;
use laravel::inertia::{self, Page, props};
use laravel::pagination::Paginator;
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde::Serialize;

use crate::actions::connections::find_by_uuid;
use crate::actions::retention::expired;
use crate::actions::snapshot_pages::Context;
use crate::actions::snapshots::{SnapshotError, delete};
use crate::constants::SNAPSHOT_PAGE_SIZE;
use crate::models::{Connection, Snapshot};
use crate::services::archive::{ArchiveError, ArchiveReader, ArchiveWriter};
use crate::support::{ChangeSummary, MediaType, ToastKind, flash_toast};

#[laravel::query]
#[derive(Clone)]
pub struct IndexQuery {
    connection: Option<String>,
    list: Option<String>,
    /// A version to point out: its page is opened and its row highlighted.
    version: Option<u32>,
    page: Option<u64>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Row {
    id: String,
    version: u32,
    current: bool,
    previous: bool,
    created_at: Timestamp,
    entries: u32,
    changes: Option<ChangeSummary>,
    size_bytes: u64,
    file_missing: bool,
}

pub async fn index(Query(query): Query<IndexQuery>) -> laravel::Result<Page> {
    let context = Context::load(query.connection.as_deref(), query.list.as_deref()).await?;
    let shown = context.shown();

    let (Some(connection), Some(media_type)) = (context.connection.as_ref(), context.media) else {
        return Ok(inertia::render(
            "Snapshots/Index",
            props! {
                candidates => context.candidates,
                connection => shown,
                lists => context.lists,
                media => context.media,
                snapshots => inertia::null(),
            },
        ));
    };

    let of_list = || {
        Snapshot::query()
            .filter(Snapshot::connection_id.eq(connection.id))
            .filter(Snapshot::media_type.eq(media_type))
    };
    let total = of_list().count().await?;
    let expired_count = expired(connection, media_type).await?.len();
    let working = (
        context.current.as_ref().map(|version| version.version_number),
        context.previous.as_ref().map(|version| version.version_number),
    );

    // Opening the page that holds a pointed-out version means counting the newer ones. A page asked for by
    // number wins, so paging away from the highlighted row works.
    let page = match (query.page, query.version) {
        (None, Some(version)) => match of_list().filter(Snapshot::version_number.eq(version)).first().await? {
            Some(_) => {
                let newer = of_list().filter(Snapshot::version_number.gt(version)).count().await?;

                Some(newer / SNAPSHOT_PAGE_SIZE as u64 + 1)
            }
            None => None,
        },
        (page, _) => page,
    };

    let paginator: Paginator<Snapshot> = of_list()
        .order_by(Snapshot::version_number.desc())
        .paginate(SNAPSHOT_PAGE_SIZE as u64)
        .page(page)
        .await?
        .with_query_string();
    // Checked on every render: a file removed on disk shows as missing straight away.
    let writer = ArchiveWriter::backups()?;
    let mut missing = Vec::new();

    for snapshot in paginator.items() {
        if !writer.contains(&snapshot.path).await.unwrap_or(false) {
            missing.push(snapshot.id);
        }
    }

    let snapshots = paginator.map(|snapshot| Row {
        id: snapshot.uuid.to_string(),
        version: snapshot.version_number,
        current: working.0 == Some(snapshot.version_number),
        previous: working.1 == Some(snapshot.version_number),
        created_at: snapshot.created_at,
        entries: snapshot.entry_count,
        changes: snapshot.change_summary,
        size_bytes: snapshot.size_bytes,
        file_missing: missing.contains(&snapshot.id),
    });

    Ok(inertia::render(
        "Snapshots/Index",
        props! {
            candidates => context.candidates,
            connection => shown,
            lists => context.lists,
            media => context.media,
            total,
            expiredCount => expired_count,
            hasPrevious => context.previous.is_some(),
            highlight => query.version,
            snapshots,
        },
    ))
}

#[laravel::query]
pub struct Selected {
    connection: Option<String>,
    list: Option<String>,
    page: Option<u64>,
}

/// `DELETE /snapshots/{snapshot}?connection=…`: the snapshot is looked up among the selected account's own, so
/// another account's id finds nothing.
pub async fn destroy(Params(id): Params<String>, Query(selected): Query<Selected>) -> laravel::Result<Redirect> {
    let Some(connection) = (match selected.connection.as_deref() {
        Some(connection) => find_by_uuid(connection).await?,
        None => None,
    }) else {
        return gone(None);
    };

    let snapshot = match id.parse::<laravel::str::Uuid>() {
        Ok(uuid) => {
            Snapshot::query()
                .filter(Snapshot::uuid.eq(uuid))
                .filter(Snapshot::connection_id.eq(connection.id))
                .first()
                .await?
        }
        Err(_) => None,
    };

    let Some(snapshot) = snapshot else {
        return gone(Some(&connection));
    };

    match delete(&connection, &snapshot).await {
        Ok(()) => flash_toast(
            ToastKind::Success,
            format!("Deleted version {}.", snapshot.version_number),
        )?,
        Err(SnapshotError::InProgress) => flash_toast(ToastKind::Warning, SnapshotError::InProgress.to_string())?,
        Err(SnapshotError::Internal(error)) => return Err(error),
    }

    // Stepping back a page when this one is now empty.
    let remaining = Snapshot::query()
        .filter(Snapshot::connection_id.eq(connection.id))
        .filter(Snapshot::media_type.eq(snapshot.media_type))
        .count()
        .await?;
    let last_page = remaining.div_ceil(SNAPSHOT_PAGE_SIZE as u64).max(1);
    let page = selected.page.unwrap_or(1).min(last_page);

    Ok(Redirect::to(index_url(&connection, snapshot.media_type, page)))
}

fn gone(connection: Option<&Connection>) -> laravel::Result<Redirect> {
    flash_toast(ToastKind::Danger, "That snapshot no longer exists.")?;

    Ok(Redirect::to(match connection {
        Some(connection) => format!("/snapshots?connection={}", connection.uuid),
        None => "/snapshots".to_owned(),
    }))
}

fn index_url(connection: &Connection, media_type: MediaType, page: u64) -> String {
    let list = match media_type {
        MediaType::Anime => "anime",
        MediaType::Manga => "manga",
    };

    format!("/snapshots?connection={}&list={list}&page={page}", connection.uuid)
}

/// `GET /snapshots/{snapshot}/download`: the archive exactly as stored.
pub async fn download(snapshot: Snapshot) -> laravel::Result<Download> {
    let name = target(&snapshot).await?;
    let bytes = ArchiveReader::backups()?
        .read(&snapshot.path, snapshot.size_bytes, &snapshot.file_checksum)
        .await
        .map_err(refused)?;

    Ok(secure(Download::new(name, bytes), "application/gzip"))
}

/// `GET /snapshots/{snapshot}/download.json`: the same document, decompressed.
pub async fn download_json(snapshot: Snapshot) -> laravel::Result<Download> {
    let name = target(&snapshot).await?;
    let json = ArchiveReader::backups()?
        .read_json(&snapshot.path, snapshot.size_bytes, &snapshot.file_checksum)
        .await
        .map_err(refused)?;

    let name = name.strip_suffix(".gz").unwrap_or(&name).to_owned();

    Ok(secure(Download::new(name, json), "application/json"))
}

/// `{slug of "provider username list directory"}-{stored file name}`
async fn target(snapshot: &Snapshot) -> laravel::Result<String> {
    let connection = Connection::find_or_fail(snapshot.connection_id).await?;
    let stored = snapshot.path.rsplit('/').next().unwrap_or(&snapshot.path);
    let directory = snapshot.media_type.archive_directory().unwrap_or_default();
    let prefix = format!("{} {} {directory}", connection.provider, connection.username).slug();

    Ok(format!("{prefix}-{stored}"))
}

fn secure(download: Download, content_type: &str) -> Download {
    download
        .with_header("content-type", content_type)
        .with_header("x-content-type-options", "nosniff")
}

/// A file that is not there is a 404; one that is there but fails its checks is a 500 with the safe message.
fn refused(error: ArchiveError) -> laravel::Error {
    if error.is_missing() {
        laravel::abort_with(404, error.to_string())
    } else {
        laravel::abort_with(500, error.to_string())
    }
}
