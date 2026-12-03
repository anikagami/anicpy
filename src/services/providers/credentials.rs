use std::fmt;
use std::time::Duration;

use laravel::time::Timestamp;
use serde_json::Value;

/// What a provider call authenticates with. Every secret is redacted in `Debug` output so credentials never
/// reach a log line or a panic message.
#[derive(Clone, PartialEq)]
pub struct ProviderCredentials {
    pub token: String,
    pub refresh_token: Option<String>,
    pub expires_at: Option<Timestamp>,
    pub scopes: Vec<String>,
    pub metadata: Value,
}

impl ProviderCredentials {
    pub fn new(token: impl Into<String>) -> Self {
        Self {
            token: token.into(),
            refresh_token: None,
            expires_at: None,
            scopes: Vec::new(),
            metadata: Value::Null,
        }
    }

    /// Whether the token has expired or will within `window`. Credentials without an expiry never do.
    pub fn expires_within(&self, window: Duration) -> bool {
        let Some(expires_at) = self.expires_at else {
            return false;
        };

        let deadline = laravel::now()
            .timestamp()
            .as_second()
            .saturating_add_unsigned(window.as_secs());

        expires_at.as_second() <= deadline
    }
}

impl fmt::Debug for ProviderCredentials {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ProviderCredentials")
            .field("token", &"[redacted]")
            .field("refresh_token", &self.refresh_token.as_ref().map(|_| "[redacted]"))
            .field("expires_at", &self.expires_at)
            .field("scopes", &self.scopes)
            .field("metadata", &"[redacted]")
            .finish()
    }
}

/// The account a token belongs to. `id` is the provider's immutable user id and keys the connection; the
/// username can change and never does.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct RemoteAccount {
    pub id: String,
    pub username: String,
}
