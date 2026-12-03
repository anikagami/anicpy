//! The three providers Anicpy reads from. All access is read-only: nothing here changes an account.
//! Spec: `docu/integrations/`.

mod anica;
pub mod anica_oauth;
pub mod anica_status;
mod anilist;
mod authorization_code;
mod capabilities;
mod credentials;
mod http;
mod myanimelist;
mod oauth;

pub use anilist::fetch_list_paced;
pub use authorization_code::OAuthClient;
pub use capabilities::{AuthFeature, Capabilities, display_name, logo};
pub use credentials::{ProviderCredentials, RemoteAccount};
pub use http::{Api, retry_after, safe_oauth_error_code};

use std::time::Duration;

use crate::services::canonical::MediaEntry;
use crate::support::{MediaType, Provider, ProviderError};

impl Provider {
    /// Validates the credentials and returns the account they belong to; rejected credentials need
    /// reauthorization.
    pub async fn fetch_account(self, credentials: &ProviderCredentials) -> Result<RemoteAccount, ProviderError> {
        match self {
            Self::Anica => anica::fetch_account(credentials).await,
            Self::MyAnimeList => myanimelist::fetch_account(credentials).await,
            Self::AniList => anilist::fetch_account(credentials).await,
        }
    }

    /// The account's complete list of one media type, or an error: a partial or inconsistent retrieval is
    /// never returned. An empty list is valid.
    pub async fn fetch_list(
        self,
        credentials: &ProviderCredentials,
        media_type: MediaType,
    ) -> Result<Vec<MediaEntry>, ProviderError> {
        match self {
            Self::Anica => anica::fetch_list(credentials, media_type).await,
            Self::MyAnimeList => myanimelist::fetch_list(credentials, media_type).await,
            Self::AniList => anilist::fetch_list(credentials, media_type).await,
        }
    }

    /// How long before expiry the credentials are renewed, for providers that can renew them.
    pub const fn renew_before_expiry(self) -> Duration {
        match self {
            Self::Anica | Self::AniList => Duration::ZERO,
            Self::MyAnimeList => Duration::from_secs(7 * 24 * 60 * 60),
        }
    }

    /// Exchanges the refresh token for new credentials. A provider without renewal reports that the account
    /// must be authorized again.
    pub async fn renew(self, credentials: &ProviderCredentials) -> Result<ProviderCredentials, ProviderError> {
        match self {
            Self::Anica => anica_oauth::refresh(credentials).await,
            Self::MyAnimeList => authorization_code::renew_myanimelist(credentials).await,
            Self::AniList => Err(ProviderError::reauthorization_required(
                "The credentials of this account have expired and cannot be renewed.",
            )),
        }
    }
}
