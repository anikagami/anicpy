//! The HTTP rules every provider shares: how failures read to the user, `Retry-After`, and what a response
//! must look like. Messages are fixed text: they end up in `backup_runs.error`, so they never hold a URL,
//! a token, a response body or provider error text.

use std::time::Duration;

use laravel::http::client::{self, Response};
use laravel::time::fmt::rfc2822::DateTimeParser;
use serde_json::{Map, Value};

use crate::support::ProviderError;

#[derive(Clone, Copy, Debug)]
pub struct Api {
    name: &'static str,
}

impl Api {
    pub const fn new(name: &'static str) -> Self {
        Self { name }
    }

    pub fn unreachable(self) -> ProviderError {
        ProviderError::message(format!("{} could not be reached.", self.name))
    }

    pub fn unreadable_response(self) -> ProviderError {
        ProviderError::message(format!("{} returned a response that could not be read.", self.name))
    }

    pub fn status(self, status: u16) -> ProviderError {
        ProviderError::message(format!("{} responded with HTTP {status}.", self.name))
    }

    pub fn rejected_token(self) -> ProviderError {
        ProviderError::reauthorization_required(format!("{} rejected the access token.", self.name))
    }

    /// `<Name> returned <what>.`, such as "a list page that could not be read".
    pub fn returned(self, what: &str) -> ProviderError {
        ProviderError::message(format!("{} returned {what}.", self.name))
    }

    pub fn invalid_entry_field(self, field: &str) -> ProviderError {
        self.returned(&format!("a list entry with an invalid {field}"))
    }

    pub fn inconsistent_list(self, reason: &str) -> ProviderError {
        self.returned(&format!("an incomplete or inconsistent list: {reason}"))
    }

    /// The default reading of a failed request: no response means the network, a 401 a rejected token, and any
    /// other status is reported as it is.
    pub fn failure(self, error: &client::Error) -> ProviderError {
        match error.response() {
            None => self.unreachable(),
            Some(response) if response.status() == 401 => self.rejected_token(),
            Some(response) => self.status(response.status().as_u16()),
        }
    }

    /// The response body as a JSON object.
    pub fn object(self, response: &Response) -> Result<Map<String, Value>, ProviderError> {
        match response.json::<Value>() {
            Ok(Value::Object(object)) => Ok(object),
            _ => Err(self.unreadable_response()),
        }
    }
}

/// How long the `Retry-After` header asks for: seconds, or an HTTP date read against the application's clock.
pub fn retry_after(response: &Response) -> Option<Duration> {
    let value = response.header("retry-after")?.trim();

    if value.is_empty() {
        return None;
    }

    if value.bytes().all(|byte| byte.is_ascii_digit()) {
        return Some(Duration::from_secs(value.parse().unwrap_or(u64::MAX)));
    }

    let date = DateTimeParser::new().parse_timestamp(value).ok()?;
    let seconds = date.as_second() - laravel::now().timestamp().as_second();

    Some(Duration::from_secs(seconds.max(0) as u64))
}

/// Whether the response is a `429` that asks for longer than `limit`, so waiting for it isn't worth it.
pub fn asks_to_wait_longer_than(response: &Response, limit: Duration) -> bool {
    response.status() == 429 && retry_after(response).is_some_and(|wait| wait > limit)
}

/// An OAuth error code is only shown when it is a short lowercase word, so a provider cannot put anything
/// else in front of the user.
pub fn safe_oauth_error_code(value: &Value) -> Option<&str> {
    let code = value.as_str()?;

    let valid = (1..=40).contains(&code.len()) && code.bytes().all(|byte| byte.is_ascii_lowercase() || byte == b'_');

    valid.then_some(code)
}
