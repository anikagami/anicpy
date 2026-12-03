use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde::Serialize;

use crate::actions::snapshot_comparison::{ComparisonView, compare_snapshots, compare_versions};
use crate::actions::snapshot_pages::Context;
use crate::models::Snapshot;

#[laravel::query]
pub struct CompareQuery {
    connection: Option<String>,
    list: Option<String>,
    from: Option<String>,
    to: Option<String>,
}

/// Which situation the page is in. Only `Ready` has a comparison to show.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
enum State {
    None,
    NoBackup,
    SingleVersion,
    Incomplete,
    Unknown,
    Same,
    Ready,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Choice {
    number: u32,
    created_at: Timestamp,
    entries: u32,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Side {
    number: u32,
    created_at: Timestamp,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Header {
    from: Side,
    to: Side,
    /// Whether it was read from the working versions in the database or from two snapshot files.
    from_files: bool,
    backwards: bool,
}

enum Source {
    Versions,
    Files(Box<Snapshot>, Box<Snapshot>),
}

/// `GET /snapshots/compare`. The selects and header come with the page; the comparison itself is a deferred prop
/// because reading and comparing two lists can take a moment.
pub async fn show(Query(query): Query<CompareQuery>) -> laravel::Result<Page> {
    let context = Context::load(query.connection.as_deref(), query.list.as_deref()).await?;
    let shown = context.shown();

    let (Some(connection), Some(media_type)) = (context.connection.clone(), context.media) else {
        let state = if context.connection.is_none() {
            State::None
        } else {
            State::NoBackup
        };

        return Ok(inertia::render(
            "Snapshots/Compare",
            props! {
                state,
                candidates => context.candidates,
                connection => shown,
                lists => context.lists,
                media => context.media,
            },
        ));
    };

    let snapshots = Snapshot::query()
        .filter(Snapshot::connection_id.eq(connection.id))
        .filter(Snapshot::media_type.eq(media_type))
        .order_by(Snapshot::version_number.desc())
        .get()
        .await?;
    let options: Vec<Choice> = snapshots
        .iter()
        .map(|snapshot| Choice {
            number: snapshot.version_number,
            created_at: snapshot.created_at,
            entries: snapshot.entry_count,
        })
        .collect();

    let (state, header, source) = decide(&context, &snapshots, &query);
    let from = query
        .from
        .clone()
        .filter(|_| state != State::Ready || header.as_ref().is_some_and(|header| header.from_files));
    let to = query
        .to
        .clone()
        .filter(|_| state != State::Ready || header.as_ref().is_some_and(|header| header.from_files));

    let versions = context.current.clone().zip(context.previous.clone());
    let comparison = source.map(|source| {
        inertia::defer(async move || -> laravel::Result<ComparisonView> {
            match (source, versions) {
                (Source::Files(older, newer), _) => compare_snapshots(&connection, media_type, &older, &newer).await,
                (Source::Versions, Some((current, previous))) => {
                    compare_versions(&connection, media_type, &previous, &current).await
                }
                (Source::Versions, None) => unreachable!("the latest two versions need both"),
            }
        })
    });

    Ok(inertia::render(
        "Snapshots/Compare",
        props! {
            state,
            candidates => context.candidates,
            connection => shown,
            lists => context.lists,
            media => context.media,
            snapshots => options,
            from,
            to,
            header,
            if let Some(comparison) = comparison {
                comparison => comparison,
            }
        },
    ))
}

/// With neither number the page compares the two working versions from the database; with both, two snapshot
/// files. The numbers are checked against the snapshots the account keeps.
fn decide(context: &Context, snapshots: &[Snapshot], query: &CompareQuery) -> (State, Option<Header>, Option<Source>) {
    let (Some(current), previous) = (context.current.as_ref(), context.previous.as_ref()) else {
        return (State::NoBackup, None, None);
    };
    let number = |text: &Option<String>| text.as_deref().and_then(|text| text.trim().parse::<u32>().ok());
    let find = |number: u32| snapshots.iter().find(|snapshot| snapshot.version_number == number);

    match (&query.from, &query.to) {
        (None, None) => match previous {
            Some(previous) => (
                State::Ready,
                Some(Header {
                    from: Side {
                        number: previous.version_number,
                        created_at: previous.created_at,
                    },
                    to: Side {
                        number: current.version_number,
                        created_at: current.created_at,
                    },
                    from_files: false,
                    backwards: false,
                }),
                Some(Source::Versions),
            ),
            None => (State::SingleVersion, None, None),
        },
        (Some(_), None) | (None, Some(_)) => (State::Incomplete, None, None),
        (from, to) => {
            let (from_number, to_number) = (
                number(&Some(from.clone().unwrap_or_default())),
                number(&Some(to.clone().unwrap_or_default())),
            );

            if from_number.is_some() && from_number == to_number {
                return (State::Same, None, None);
            }

            match (from_number.and_then(find), to_number.and_then(find)) {
                (Some(older), Some(newer)) => (
                    State::Ready,
                    Some(Header {
                        from: Side {
                            number: older.version_number,
                            created_at: older.created_at,
                        },
                        to: Side {
                            number: newer.version_number,
                            created_at: newer.created_at,
                        },
                        from_files: true,
                        backwards: older.version_number > newer.version_number,
                    }),
                    Some(Source::Files(Box::new(older.clone()), Box::new(newer.clone()))),
                ),
                _ => (State::Unknown, None, None),
            }
        }
    }
}
