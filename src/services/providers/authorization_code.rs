//! The authorization code grant of MyAnimeList (with `plain` PKCE) and AniList (no PKCE, no renewal), using
//! the administrator's own client saved in `provider_configurations`. Token requests are sent once.
//! Spec: `docu/authentication/myanimelist-oauth.md`, `docu/authentication/anilist-oauth.md`.

use laravel::{crypt, db};
use serde_json::json;

use super::credentials::ProviderCredentials;
use super::http::Api;
use super::oauth::{
    NoAnswer, Token, failure_label, interrupted_renewal, is_oauth_error, percent_encode, post_form, post_json,
    rejected_refresh_token, unreadable_renewal,
};
use crate::support::{Provider, ProviderError};

const MAL_AUTHORIZE: &str = "https://myanimelist.net/v1/oauth2/authorize";
const MAL_TOKEN: &str = "https://myanimelist.net/v1/oauth2/token";
const ANILIST_AUTHORIZE: &str = "https://anilist.co/api/v2/oauth/authorize";
const ANILIST_TOKEN: &str = "https://anilist.co/api/v2/oauth/token";

/// The saved client of one provider. A secret that can no longer be decrypted counts as missing, so a
/// confidential client is never silently used as a public one.
#[derive(Clone)]
pub struct OAuthClient {
    provider: Provider,
    client_id: String,
    client_secret: Option<String>,
    callback_url: String,
}

impl OAuthClient {
    pub async fn load(provider: Provider) -> Result<Self, ProviderError> {
        let identifier = provider.identifier();
        let row = db::query!(
            "SELECT client_id, callback_url, client_secret FROM provider_configurations WHERE provider = {identifier}"
        )
        .select()
        .await
        .map_err(|error| {
            tracing::error!(%error, provider = provider.identifier(), "The saved provider app could not be read");

            ProviderError::message(format!("The saved {} app could not be read.", provider.name()))
        })?
        .into_iter()
        .next();

        let not_set_up = || {
            ProviderError::message(format!(
                "The {} app is not set up: enter its details on the Connections page.",
                provider.name()
            ))
        };

        let row = row.ok_or_else(not_set_up)?;
        let filled = |column: &str| {
            row.try_get::<Option<String>>(column)
                .ok()
                .flatten()
                .filter(|value| !value.trim().is_empty())
        };

        let client_id = filled("client_id").ok_or_else(not_set_up)?;
        let callback_url = filled("callback_url").ok_or_else(not_set_up)?;

        let stored_secret = row.try_get::<Option<String>>("client_secret").ok().flatten();
        let client_secret = match stored_secret {
            None => None,
            Some(payload) => Some(crypt::decrypt_string(&payload).map_err(|_| not_set_up())?),
        };
        let client_secret = client_secret.filter(|secret| !secret.is_empty());

        if provider == Provider::AniList && client_secret.is_none() {
            return Err(not_set_up());
        }

        Ok(Self {
            provider,
            client_id,
            client_secret,
            callback_url,
        })
    }

    /// Where the browser is sent. `state` is what protects the round trip; only MyAnimeList has a verifier,
    /// which it takes as its own `plain` challenge.
    pub fn authorization_url(&self, state: &str, code_verifier: &str) -> String {
        let mut parameters = vec![
            ("client_id", self.client_id.as_str()),
            ("redirect_uri", self.callback_url.as_str()),
            ("response_type", "code"),
            ("state", state),
        ];

        let base = match self.provider {
            Provider::MyAnimeList => {
                parameters.push(("code_challenge", code_verifier));
                parameters.push(("code_challenge_method", "plain"));

                MAL_AUTHORIZE
            }
            _ => ANILIST_AUTHORIZE,
        };

        let query: Vec<_> = parameters
            .into_iter()
            .map(|(name, value)| format!("{name}={}", percent_encode(value)))
            .collect();

        format!("{base}?{}", query.join("&"))
    }

    pub async fn exchange_code(&self, code: &str, code_verifier: &str) -> Result<ProviderCredentials, ProviderError> {
        let api = self.api();

        let result = match self.provider {
            Provider::MyAnimeList => {
                let mut fields = vec![
                    ("client_id", self.client_id.as_str()),
                    ("grant_type", "authorization_code"),
                    ("code", code),
                    ("code_verifier", code_verifier),
                    ("redirect_uri", self.callback_url.as_str()),
                ];

                if let Some(secret) = &self.client_secret {
                    fields.push(("client_secret", secret));
                }

                post_form(MAL_TOKEN, &fields).await
            }
            _ => {
                let body = json!({
                    "grant_type": "authorization_code",
                    "client_id": self.client_id,
                    "client_secret": self.client_secret,
                    "redirect_uri": self.callback_url,
                    "code": code,
                });

                post_json(ANILIST_TOKEN, body).await
            }
        };

        let response = result.map_err(|_| api.unreachable())?;

        if !response.successful() {
            return Err(ProviderError::message(format!(
                "{} refused the authorization code ({}).",
                self.provider.name(),
                failure_label(&response)
            )));
        }

        let needs_refresh_token = self.provider == Provider::MyAnimeList;
        let token = Token::read(&response, needs_refresh_token).ok_or_else(|| {
            ProviderError::message(format!(
                "{} returned an incomplete token response.",
                self.provider.name()
            ))
        })?;

        // Any refresh token AniList sends is ignored: it never renews...
        Ok(token.into_credentials(Vec::new()))
    }

    fn api(&self) -> Api {
        match self.provider {
            Provider::MyAnimeList => Api::new("MyAnimeList"),
            _ => Api::new("AniList"),
        }
    }
}

/// Renews MyAnimeList credentials. The refresh token rotates, so it is never presented twice.
pub async fn renew_myanimelist(credentials: &ProviderCredentials) -> Result<ProviderCredentials, ProviderError> {
    const NAME: &str = "MyAnimeList";

    let refresh_token = credentials
        .refresh_token
        .as_deref()
        .ok_or_else(|| rejected_refresh_token(NAME))?;
    let client = OAuthClient::load(Provider::MyAnimeList).await?;

    let mut fields = vec![
        ("client_id", client.client_id.as_str()),
        ("grant_type", "refresh_token"),
        ("refresh_token", refresh_token),
    ];

    if let Some(secret) = &client.client_secret {
        fields.push(("client_secret", secret));
    }

    let response = post_form(MAL_TOKEN, &fields)
        .await
        .map_err(|no_answer| match no_answer {
            NoAnswer::NotDelivered => client.api().unreachable(),
            NoAnswer::Interrupted => interrupted_renewal(NAME),
        })?;

    if matches!(response.status().as_u16(), 400 | 401) && is_oauth_error(&response, "invalid_grant") {
        return Err(rejected_refresh_token(NAME));
    }

    if !response.successful() {
        return Err(ProviderError::message(format!(
            "{NAME} could not renew the credentials ({}).",
            failure_label(&response)
        )));
    }

    let token = Token::read(&response, true).ok_or_else(|| unreadable_renewal(NAME))?;
    let mut renewed = token.into_credentials(Vec::new());
    renewed.metadata = credentials.metadata.clone();

    Ok(renewed)
}
