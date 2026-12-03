//! What the Snapshots and Compare pages share: the account, its lists and the working versions. Spec:
//! `docu/routes/snapshots.md`.

use laravel::time::Timestamp;
use serde::Serialize;

use crate::actions::retention;
use crate::models::{Connection, ConnectionList, ListVersion};
use crate::services::providers::display_name;
use crate::support::{AccountLabel, MediaType};

#[derive(Debug, Serialize)]
pub struct Candidate {
    pub id: String,
    pub label: String,
    /// The name shown for the account, and the provider whose logo goes with it.
    pub name: String,
    pub provider: String,
}

impl Candidate {
    /// An account as the select on a page names it: `Sakura (Anica)`.
    pub fn of(connection: &Connection) -> Self {
        let name = connection.display_name.as_deref().unwrap_or(&connection.username);

        Self {
            id: connection.uuid.to_string(),
            label: format!("{name} ({})", display_name(&connection.provider)),
            name: name.to_owned(),
            provider: AccountLabel::from(connection).provider,
        }
    }
}

/// One card of the list switcher.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ListCard {
    pub media: MediaType,
    pub enabled: bool,
    pub version: Option<VersionLine>,
    pub changed_at: Option<Timestamp>,
}

#[derive(Debug, Serialize)]
pub struct VersionLine {
    pub number: u32,
    pub entries: u32,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Shown {
    pub id: String,
    #[serde(flatten)]
    pub label: AccountLabel,
    pub retention: String,
}

/// The selected account and list, as the query string chose them.
pub struct Context {
    pub candidates: Vec<Candidate>,
    pub connection: Option<Connection>,
    pub lists: Vec<ListCard>,
    pub media: Option<MediaType>,
    pub current: Option<ListVersion>,
    pub previous: Option<ListVersion>,
}

impl Context {
    /// Every account is selectable, disconnected ones included: each keeps its snapshots. An unknown account or
    /// list falls back to the first. Lists shown are those switched on or with a current version.
    pub async fn load(connection: Option<&str>, list: Option<&str>) -> laravel::Result<Self> {
        let connections = Connection::query()
            .order_by(Connection::provider)
            .order_by(Connection::username)
            .get()
            .await?;

        let candidates = connections.iter().map(Candidate::of).collect();

        let chosen = connection
            .and_then(|id| connections.iter().find(|connection| connection.uuid.to_string() == id))
            .or_else(|| connections.first())
            .cloned();

        let mut context = Self {
            candidates,
            connection: chosen.clone(),
            lists: Vec::new(),
            media: None,
            current: None,
            previous: None,
        };

        let Some(chosen) = chosen else {
            return Ok(context);
        };

        let mut selected = Vec::new();

        for list in ConnectionList::query()
            .filter(ConnectionList::connection_id.eq(chosen.id))
            .order_by(ConnectionList::id)
            .get()
            .await?
        {
            let current = match list.current_version_id {
                Some(id) => ListVersion::find(id).await?,
                None => None,
            };

            if !list.enabled && current.is_none() {
                continue;
            }

            context.lists.push(ListCard {
                media: list.media_type,
                enabled: list.enabled,
                version: current.as_ref().map(|version| VersionLine {
                    number: version.version_number,
                    entries: version.entry_count,
                }),
                changed_at: list.last_changed_at,
            });
            selected.push((list, current));
        }

        let wanted = list.and_then(|name| match name {
            "anime" => Some(MediaType::Anime),
            "manga" => Some(MediaType::Manga),
            _ => None,
        });
        let index = selected
            .iter()
            .position(|(list, _)| Some(list.media_type) == wanted)
            .unwrap_or(0);

        if let Some((list, current)) = selected.into_iter().nth(index) {
            context.media = Some(list.media_type);
            context.previous = match list.previous_version_id {
                Some(id) => ListVersion::find(id).await?,
                None => None,
            };
            context.current = current;
        }

        Ok(context)
    }

    pub fn shown(&self) -> Option<Shown> {
        let connection = self.connection.as_ref()?;

        Some(Shown {
            id: connection.uuid.to_string(),
            label: connection.into(),
            retention: retention::summary(connection.retention_keep_last, connection.retention_max_age_days),
        })
    }
}
