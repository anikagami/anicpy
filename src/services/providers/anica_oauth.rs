//! Anica's OAuth 2.0 device authorization grant. Anicpy is a public client with a pinned client id, so no
//! secret is ever sent. Every request goes to the issuer and is sent once: a repeated token request could
//! consume a code or a refresh token twice. Spec: `docu/authentication/anica-device-oauth.md`.

use serde_json::{Map, Value};

use super::credentials::ProviderCredentials;
use super::http::Api;
use super::oauth::{
    NoAnswer, Token, failure_label, interrupted_renewal, is_oauth_error, post_form, rejected_refresh_token,
    split_scopes, unreadable_renewal,
};
use crate::config::anicpy::Anicpy;
use crate::constants::ANICA_CLIENT_ID;
use crate::support::ProviderError;

const API: Api = Api::new("Anica");
const DEVICE_CODE_GRANT: &str = "urn:ietf:params:oauth:grant-type:device_code";

/// Always the identical full set: approving a code replaces the scopes of the person's Anica-side connection,
/// so asking for fewer would narrow it and make Anica revoke other installations' tokens.
pub const SCOPES: &str = "public:read account:read anicpy:status";
const DEFAULT_RENEWED_SCOPE: &str = "account:read";

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct DeviceGrant {
    pub device_code: String,
    pub user_code: String,
    pub verification_uri: String,
    pub verification_uri_complete: Option<String>,
    pub expires_in: u32,
    pub interval: u16,
}

#[derive(Clone, Debug, PartialEq)]
pub enum PollOutcome {
    Pending,
    SlowDown,
    Denied,
    Expired,
    Approved(ProviderCredentials),
}

pub async fn request_device_grant() -> Result<DeviceGrant, ProviderError> {
    let url = format!("{}/oauth2/device/code", issuer()?);

    let response = post_form(&url, &[("client_id", ANICA_CLIENT_ID), ("scope", SCOPES)])
        .await
        .map_err(|_| API.unreachable())?;

    if !response.successful() {
        return Err(ProviderError::message(format!(
            "Anica refused the device authorization request ({}).",
            failure_label(&response)
        )));
    }

    let incomplete = || ProviderError::message("Anica returned an incomplete device authorization.");
    let Ok(Value::Object(body)) = response.json::<Value>() else {
        return Err(incomplete());
    };

    let grant = read_grant(&body).ok_or_else(incomplete)?;

    let web_addresses = [Some(&grant.verification_uri), grant.verification_uri_complete.as_ref()];

    if web_addresses.into_iter().flatten().any(|link| !is_web_address(link)) {
        return Err(ProviderError::message(
            "The provider returned a verification link that is not a web address.",
        ));
    }

    Ok(grant)
}

fn read_grant(body: &Map<String, Value>) -> Option<DeviceGrant> {
    let text = |key: &str| {
        let value = body.get(key)?.as_str()?;

        (!value.trim().is_empty()).then(|| value.to_owned())
    };

    let verification_uri_complete = match body.get("verification_uri_complete") {
        None | Some(Value::Null) => None,
        Some(_) => Some(text("verification_uri_complete")?),
    };

    let seconds = |key: &str| body.get(key)?.as_i64().filter(|seconds| *seconds >= 1);

    Some(DeviceGrant {
        device_code: text("device_code")?,
        user_code: text("user_code")?,
        verification_uri: text("verification_uri")?,
        verification_uri_complete,
        expires_in: u32::try_from(seconds("expires_in")?).ok()?,
        interval: u16::try_from(seconds("interval")?).ok()?,
    })
}

fn is_web_address(link: &str) -> bool {
    let lowercase = link.to_ascii_lowercase();

    lowercase.starts_with("http://") || lowercase.starts_with("https://")
}

/// One check whether the administrator has approved the code.
pub async fn poll_device_code(device_code: &str) -> Result<PollOutcome, ProviderError> {
    let url = format!("{}/oauth2/token", issuer()?);

    let response = post_form(
        &url,
        &[
            ("grant_type", DEVICE_CODE_GRANT),
            ("client_id", ANICA_CLIENT_ID),
            ("device_code", device_code),
        ],
    )
    .await
    .map_err(|_| API.unreachable())?;

    if response.successful() {
        let token = Token::read(&response, true)
            .ok_or_else(|| ProviderError::message("Anica returned an incomplete token response."))?;
        let scopes = split_scopes(token.scope.as_deref().unwrap_or(SCOPES));

        return Ok(PollOutcome::Approved(token.into_credentials(scopes)));
    }

    if matches!(response.status().as_u16(), 400 | 401) {
        let known = [
            ("authorization_pending", PollOutcome::Pending),
            ("slow_down", PollOutcome::SlowDown),
            ("access_denied", PollOutcome::Denied),
            ("expired_token", PollOutcome::Expired),
            ("invalid_grant", PollOutcome::Expired),
        ];

        if let Some((_, outcome)) = known.into_iter().find(|(code, _)| is_oauth_error(&response, code)) {
            return Ok(outcome);
        }
    }

    Err(ProviderError::message(format!(
        "Anica could not complete the pairing check ({}).",
        failure_label(&response)
    )))
}

/// Exchanges the refresh token for a new pair. Refresh tokens are single use, so the only failures that leave
/// the credentials usable are the ones where Anica provably did not act.
pub async fn refresh(credentials: &ProviderCredentials) -> Result<ProviderCredentials, ProviderError> {
    let refresh_token = credentials
        .refresh_token
        .as_deref()
        .ok_or_else(|| rejected_refresh_token("Anica"))?;
    let url = format!("{}/oauth2/token", issuer()?);

    let response = post_form(
        &url,
        &[
            ("grant_type", "refresh_token"),
            ("client_id", ANICA_CLIENT_ID),
            ("refresh_token", refresh_token),
        ],
    )
    .await
    .map_err(|no_answer| match no_answer {
        NoAnswer::NotDelivered => API.unreachable(),
        NoAnswer::Interrupted => interrupted_renewal("Anica"),
    })?;

    if matches!(response.status().as_u16(), 400 | 401) && is_oauth_error(&response, "invalid_grant") {
        return Err(rejected_refresh_token("Anica"));
    }

    if !response.successful() {
        return Err(ProviderError::message(format!(
            "Anica could not renew the credentials ({}).",
            failure_label(&response)
        )));
    }

    let token = Token::read(&response, true).ok_or_else(|| unreadable_renewal("Anica"))?;

    let scopes = match token.scope.as_deref() {
        Some(scope) => split_scopes(scope),
        None if credentials.scopes.is_empty() => vec![DEFAULT_RENEWED_SCOPE.to_owned()],
        None => credentials.scopes.clone(),
    };

    let mut renewed = token.into_credentials(scopes);
    renewed.metadata = credentials.metadata.clone();

    Ok(renewed)
}

fn issuer() -> Result<String, ProviderError> {
    laravel::config()
        .section::<Anicpy>()
        .anica_issuer_url()
        .map_err(ProviderError::message)
}
