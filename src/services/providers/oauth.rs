//! What the token endpoints of all three providers share: one POST that is never repeated, how a request
//! that got no answer is read, and the shape a token response must have. Messages are fixed text, so no
//! provider text reaches a user except an OAuth error code that passed `safe_oauth_error_code`.

use std::error::Error as StdError;

use laravel::http::client::{self, Error, Response};
use laravel::time::{Timestamp, ToSpan};
use serde_json::{Map, Value};

use super::credentials::ProviderCredentials;
use super::http::safe_oauth_error_code;
use crate::support::ProviderError;

/// A token request that got no answer. Whether the request can have reached the provider decides what a
/// renewal may assume: a request that never connected changed nothing, any other failure may have.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NoAnswer {
    NotDelivered,
    Interrupted,
}

pub async fn post_form(url: &str, fields: &[(&str, &str)]) -> Result<Response, NoAnswer> {
    settle(client::post(url).accept_json().form(fields).timeout(15.seconds()).await)
}

pub async fn post_json(url: &str, body: Value) -> Result<Response, NoAnswer> {
    settle(client::post(url).accept_json().json(body).timeout(15.seconds()).await)
}

fn settle(result: Result<Response, Error>) -> Result<Response, NoAnswer> {
    result.map_err(|error| match &error {
        Error::Connection(_) if failed_to_connect(&error) => NoAnswer::NotDelivered,
        _ => NoAnswer::Interrupted,
    })
}

/// Whether the connection was never established (refused, unresolved host, connect timeout), as opposed to
/// failing after the request was on its way.
fn failed_to_connect(error: &Error) -> bool {
    let mut cause: Option<&(dyn StdError + 'static)> = Some(error);

    while let Some(current) = cause {
        if current.to_string().contains("(Connect)") {
            return true;
        }

        cause = current.source();
    }

    false
}

/// The `error` of an OAuth error body when it is a short lowercase word.
pub fn error_code(response: &Response) -> Option<String> {
    let Ok(Value::Object(body)) = response.json::<Value>() else {
        return None;
    };

    safe_oauth_error_code(body.get("error")?).map(str::to_owned)
}

/// `<code>` when the response names one, otherwise `HTTP <status>`.
pub fn failure_label(response: &Response) -> String {
    error_code(response).unwrap_or_else(|| format!("HTTP {}", response.status().as_u16()))
}

pub fn is_oauth_error(response: &Response, code: &str) -> bool {
    error_code(response).as_deref() == Some(code)
}

/// A token response that passed the contract: `Bearer`, a non-blank access token, a positive lifetime and,
/// when the provider renews, a non-blank refresh token. Anything else reads as `None`.
pub struct Token {
    pub access_token: String,
    pub refresh_token: Option<String>,
    pub expires_at: Timestamp,
    pub scope: Option<String>,
}

impl Token {
    pub fn read(response: &Response, needs_refresh_token: bool) -> Option<Self> {
        let Ok(Value::Object(body)) = response.json::<Value>() else {
            return None;
        };

        Self::from_body(&body, needs_refresh_token)
    }

    fn from_body(body: &Map<String, Value>, needs_refresh_token: bool) -> Option<Self> {
        let token_type = body.get("token_type")?.as_str()?;

        if !token_type.eq_ignore_ascii_case("bearer") {
            return None;
        }

        let access_token = non_blank(body.get("access_token"))?;
        let refresh_token = if needs_refresh_token {
            Some(non_blank(body.get("refresh_token"))?)
        } else {
            None
        };

        let lifetime = body.get("expires_in")?.as_i64().filter(|seconds| *seconds >= 1)?;
        let now = laravel::now().timestamp().as_second();
        let expires_at = Timestamp::from_second(now.checked_add(lifetime)?).ok()?;

        let scope = body
            .get("scope")
            .and_then(Value::as_str)
            .filter(|scope| !scope.trim().is_empty())
            .map(str::to_owned);

        Some(Self {
            access_token,
            refresh_token,
            expires_at,
            scope,
        })
    }

    pub fn into_credentials(self, scopes: Vec<String>) -> ProviderCredentials {
        ProviderCredentials {
            token: self.access_token,
            refresh_token: self.refresh_token,
            expires_at: Some(self.expires_at),
            scopes,
            metadata: Value::Null,
        }
    }
}

fn non_blank(value: Option<&Value>) -> Option<String> {
    let text = value?.as_str()?;

    (!text.trim().is_empty()).then(|| text.to_owned())
}

pub fn split_scopes(scope: &str) -> Vec<String> {
    scope.split_whitespace().map(str::to_owned).collect()
}

/// RFC 3986 percent-encoding: only unreserved characters stay as they are, so a space is `%20`.
pub fn percent_encode(value: &str) -> String {
    let mut encoded = String::with_capacity(value.len());

    for byte in value.bytes() {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'.' | b'_' | b'~') {
            encoded.push(char::from(byte));
        } else {
            encoded.push_str(&format!("%{byte:02X}"));
        }
    }

    encoded
}

/// The fixed message of a renewal whose outcome the provider never confirmed.
pub fn interrupted_renewal(name: &str) -> ProviderError {
    ProviderError::reauthorization_required(format!(
        "The renewal of the credentials was interrupted, so it is unknown whether {name} replaced them. Authorize the account again."
    ))
}

pub fn unreadable_renewal(name: &str) -> ProviderError {
    ProviderError::reauthorization_required(format!(
        "{name} answered the renewal in a way that could not be read, so it is unknown whether it replaced the credentials. Authorize the account again."
    ))
}

pub fn rejected_refresh_token(name: &str) -> ProviderError {
    ProviderError::reauthorization_required(format!(
        "{name} rejected the refresh token. Authorize the account again."
    ))
}
