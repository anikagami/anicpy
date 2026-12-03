use laravel::Enum;
use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum MediaType {
    Anime,
    Manga,
}

impl MediaType {
    pub const ALL: [Self; 2] = [Self::Anime, Self::Manga];

    pub const fn list_key(self) -> &'static str {
        match self {
            Self::Anime => "animelist",
            Self::Manga => "mangalist",
        }
    }

    pub const fn id_key(self) -> &'static str {
        match self {
            Self::Anime => "provider_anime_id",
            Self::Manga => "provider_manga_id",
        }
    }

    /// The subdirectory of a connection's archive, or `None` for anime, whose files sit in the connection
    /// directory itself...
    pub const fn archive_directory(self) -> Option<&'static str> {
        match self {
            Self::Anime => None,
            Self::Manga => Some("manga"),
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Anime => "Anime",
            Self::Manga => "Manga",
        }
    }
}
