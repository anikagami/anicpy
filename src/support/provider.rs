use super::MediaType;

/// The three providers Anicpy can back up. The identifier is what `connections.provider` stores and what
/// archive paths and snapshot documents carry, so it never changes.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Provider {
    Anica,
    MyAnimeList,
    AniList,
}

impl Provider {
    pub const ALL: [Self; 3] = [Self::Anica, Self::MyAnimeList, Self::AniList];

    pub const fn identifier(self) -> &'static str {
        match self {
            Self::Anica => "anica",
            Self::MyAnimeList => "mal",
            Self::AniList => "anilist",
        }
    }

    /// The name the front end and the page URLs use (`/connections/myanimelist`).
    pub const fn slug(self) -> &'static str {
        match self {
            Self::Anica => "anica",
            Self::MyAnimeList => "myanimelist",
            Self::AniList => "anilist",
        }
    }

    /// The provider's own page for a title, by its id there. An id that is not plain enough to sit in an
    /// address has no page.
    pub fn media_url(self, media_type: MediaType, id: &str) -> Option<String> {
        if id.is_empty()
            || !id
                .bytes()
                .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_'))
        {
            return None;
        }

        let kind = match media_type {
            MediaType::Anime => "anime",
            MediaType::Manga => "manga",
        };

        Some(match self {
            Self::Anica => format!("https://anica.jp/{kind}/{id}"),
            Self::MyAnimeList => format!("https://myanimelist.net/{kind}/{id}"),
            Self::AniList => format!("https://anilist.co/{kind}/{id}"),
        })
    }

    pub fn from_identifier(identifier: &str) -> Option<Self> {
        Self::ALL
            .into_iter()
            .find(|provider| provider.identifier() == identifier)
    }
}
