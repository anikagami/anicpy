use laravel::Enum;
use serde::{Deserialize, Serialize};

use crate::models::Connection;
use crate::support::Provider;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ConnectionStatus {
    Connected,
    ReauthorizationRequired,
    Disconnected,
}

/// Stored on credentials, so the persisted names never change.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
pub enum AuthenticationType {
    #[serde(rename = "device_oauth")]
    DeviceOauth,
    #[serde(rename = "authorization_code")]
    AuthorizationCode,
    #[serde(rename = "pat")]
    Pat,
}

/// How a page names an account: the provider's page slug, the username and the optional display name.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AccountLabel {
    pub provider: String,
    pub username: String,
    pub display_name: Option<String>,
}

impl From<&Connection> for AccountLabel {
    fn from(connection: &Connection) -> Self {
        Self {
            provider: Provider::from_identifier(&connection.provider)
                .map_or_else(|| connection.provider.clone(), |provider| provider.slug().to_owned()),
            username: connection.username.clone(),
            display_name: connection.display_name.clone(),
        }
    }
}
