//! Per provider and media type, the rules that decide what a record looks like and which part of it counts as
//! a change. Their output is part of the canonical format: changing a rule means a new hash format version.

mod anica;
mod anilist;
mod myanimelist;

use crate::support::{MediaType, Provider};

use super::value::Fields;
use super::{CanonicalError, DetailLabels, ListField};

/// A record's titles by language. `None` is the entry's own `title`, which the provider's fetcher filled in.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct TitlePaths {
    pub romaji: Option<&'static str>,
    pub english: Option<&'static str>,
    pub japanese: Option<&'static str>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct EntryFormat {
    provider: Provider,
    media_type: MediaType,
}

impl EntryFormat {
    /// `None` when the provider has no list of that media type (Anica holds anime only).
    pub fn new(provider: Provider, media_type: MediaType) -> Option<Self> {
        let supported = match provider {
            Provider::Anica => media_type == MediaType::Anime,
            Provider::MyAnimeList | Provider::AniList => true,
        };

        supported.then_some(Self { provider, media_type })
    }

    pub const fn provider(self) -> Provider {
        self.provider
    }

    pub const fn media_type(self) -> MediaType {
        self.media_type
    }

    /// The canonical flat record, in export order. Idempotent.
    pub fn normalize(self, fields: &Fields) -> Result<Fields, CanonicalError> {
        match self.provider {
            Provider::Anica => anica::normalize(fields),
            Provider::MyAnimeList => myanimelist::normalize(self.media_type, fields),
            Provider::AniList => anilist::normalize(self.media_type, fields),
        }
    }

    /// The account's own data inside a normalized record: the only part that makes a new version.
    pub fn compared_fields(self, normalized: &Fields) -> Fields {
        match self.provider {
            Provider::Anica => anica::compared(normalized),
            Provider::MyAnimeList => myanimelist::compared(self.media_type, normalized),
            Provider::AniList => anilist::compared(self.media_type, normalized),
        }
    }

    /// Where a standard list field sits inside a normalized record.
    pub fn path(self, field: ListField) -> Option<&'static str> {
        match self.provider {
            Provider::Anica => anica::path(field),
            Provider::MyAnimeList => myanimelist::path(self.media_type, field),
            Provider::AniList => anilist::path(self.media_type, field),
        }
    }

    /// Where each language's title sits inside a normalized record.
    pub const fn title_paths(self) -> TitlePaths {
        match self.provider {
            // Anica's own `title` is romaji, else English, else Japanese, so it stands for the romaji one.
            Provider::Anica => TitlePaths {
                romaji: None,
                english: Some("title_english"),
                japanese: Some("title_japanese"),
            },
            // MyAnimeList's main title is the romaji one.
            Provider::MyAnimeList => TitlePaths {
                romaji: None,
                english: Some("alternative_titles.en"),
                japanese: Some("alternative_titles.ja"),
            },
            Provider::AniList => TitlePaths {
                romaji: Some("titles.romaji"),
                english: Some("titles.english"),
                japanese: Some("titles.native"),
            },
        }
    }

    pub fn personal_details(self) -> DetailLabels {
        match self.provider {
            Provider::Anica => anica::PERSONAL_DETAILS,
            Provider::MyAnimeList => myanimelist::personal_details(self.media_type),
            Provider::AniList => anilist::personal_details(self.media_type),
        }
    }

    pub fn media_details(self) -> DetailLabels {
        match self.provider {
            Provider::Anica => anica::MEDIA_DETAILS,
            Provider::MyAnimeList => myanimelist::MEDIA_DETAILS,
            Provider::AniList => anilist::MEDIA_DETAILS,
        }
    }
}

/// Copies the listed keys of a normalized record, missing ones as `null`.
fn pick(normalized: &Fields, keys: &[&str]) -> Fields {
    keys.iter()
        .map(|key| ((*key).to_owned(), super::value::get(normalized, key).clone()))
        .collect()
}
