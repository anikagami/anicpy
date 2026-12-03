use crate::services::canonical::{EntryFormat, ListField};
use crate::support::{AuthenticationType, MediaType, Provider};

/// Authentication features a provider reports to the UI.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum AuthFeature {
    CredentialRenewal,
    ExpiryReporting,
}

#[derive(Clone, Copy, Debug)]
pub struct Capabilities {
    pub media_types: &'static [MediaType],
    pub list_fields: &'static [ListField],
    pub features: &'static [AuthFeature],
    /// Shown with the provider's connections.
    pub retrieval_note: Option<&'static str>,
}

impl Capabilities {
    pub fn renews_credentials(&self) -> bool {
        self.features.contains(&AuthFeature::CredentialRenewal)
    }
}

const ANICA_NOTE: &str = "Backups reflect the account's mature-content setting on Anica. Turning it off hides mature (NSFW) entries from Anica's API, so they are missing from the next backup and can appear as removed in the comparison. Keep the setting the same between backups to avoid that.";

const ALL_FIELDS: &[ListField] = &[
    ListField::Status,
    ListField::Score,
    ListField::EpisodesWatched,
    ListField::EpisodesTotal,
    ListField::ChaptersRead,
    ListField::ChaptersTotal,
    ListField::VolumesRead,
    ListField::VolumesTotal,
    ListField::StartedAt,
    ListField::CompletedAt,
    ListField::Notes,
];

impl Provider {
    pub const fn name(self) -> &'static str {
        match self {
            Self::Anica => "Anica",
            Self::MyAnimeList => "MyAnimeList",
            Self::AniList => "AniList",
        }
    }

    pub const fn authentication_type(self) -> AuthenticationType {
        match self {
            Self::Anica => AuthenticationType::DeviceOauth,
            Self::MyAnimeList | Self::AniList => AuthenticationType::AuthorizationCode,
        }
    }

    pub const fn capabilities(self) -> Capabilities {
        match self {
            Self::Anica => Capabilities {
                media_types: &[MediaType::Anime],
                list_fields: &[
                    ListField::Status,
                    ListField::EpisodesWatched,
                    ListField::EpisodesTotal,
                    ListField::StartedAt,
                    ListField::CompletedAt,
                    ListField::Notes,
                ],
                features: &[AuthFeature::CredentialRenewal, AuthFeature::ExpiryReporting],
                retrieval_note: Some(ANICA_NOTE),
            },
            Self::MyAnimeList => Capabilities {
                media_types: &MediaType::ALL,
                list_fields: ALL_FIELDS,
                features: &[AuthFeature::CredentialRenewal, AuthFeature::ExpiryReporting],
                retrieval_note: None,
            },
            Self::AniList => Capabilities {
                media_types: &MediaType::ALL,
                list_fields: ALL_FIELDS,
                features: &[AuthFeature::ExpiryReporting],
                retrieval_note: None,
            },
        }
    }

    /// The entry format for a media type, or `None` when the provider has no such list.
    pub fn entry_format(self, media_type: MediaType) -> Option<EntryFormat> {
        EntryFormat::new(self, media_type)
    }

    pub fn supports(self, media_type: MediaType) -> bool {
        self.capabilities().media_types.contains(&media_type)
    }
}

/// The name shown for a stored provider identifier. A connection whose provider is no longer known keeps
/// its identifier as the label.
pub fn display_name(identifier: &str) -> String {
    Provider::from_identifier(identifier).map_or_else(|| identifier.to_owned(), |provider| provider.name().to_owned())
}

/// `/{identifier}.png` when `public/{identifier}.png` exists and the identifier is a safe file name.
pub fn logo(identifier: &str) -> Option<String> {
    let safe = !identifier.is_empty()
        && identifier
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_' || c == '-');

    (safe && laravel::config().app.public_path(format!("{identifier}.png")).is_file())
        .then(|| format!("/{identifier}.png"))
}
