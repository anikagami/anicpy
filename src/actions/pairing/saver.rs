use laravel::model::{create, update};
use laravel::time::Timestamp;
use serde_json::Value;

use super::PairingError;
use crate::events::ConnectionPaired;
use crate::models::{BackupSettings, Connection, Credential, DeviceAuthorization, DeviceAuthorizationState};
use crate::services::providers::ProviderCredentials;
use crate::services::scheduling::random_time;
use crate::support::{ConnectionStatus, Provider, ProviderError, write_transaction};

#[derive(Clone, Debug)]
pub struct PairedConnection {
    pub connection: Connection,
    pub reconnected: bool,
}

/// Saves the approved credentials as an account's connection. The account is identified first, so credentials
/// are never attached to another account's history. An account that already exists is treated as a reconnect
/// even when the administrator chose "add": its schedule, retention, lists and history stay as they were.
///
/// `device_session` is the device authorization to mark completed in the same transaction. The connection's
/// `ConnectionPaired` event is dispatched inside it, so it is delivered once the transaction commits.
pub async fn save_paired_connection(
    provider: Provider,
    credentials: ProviderCredentials,
    reconnecting: Option<&Connection>,
    device_session: Option<i64>,
) -> Result<PairedConnection, PairingError> {
    let account = provider
        .fetch_account(&credentials)
        .await
        .map_err(|error| ProviderError::message(format!("The approval could not be completed: {error}")))?;

    if let Some(connection) = reconnecting
        && connection.provider_user_id != account.id
    {
        return Err(ProviderError::message(format!(
            "The approval was for a different account ({}) than the one being reconnected ({}).",
            account.username, connection.username
        ))
        .into());
    }

    let identifier = provider.identifier();
    let (user_id, username) = (&account.id, &account.username);
    let credentials = &credentials;

    let paired = write_transaction(async |_| {
        let existing = Connection::query()
            .filter(Connection::provider.eq(identifier))
            .filter(Connection::provider_user_id.eq(user_id.as_str()))
            .first()
            .await?;

        let (mut connection, reconnected) = match existing {
            Some(connection) => (connection, true),
            None => (new_connection(identifier, user_id, username).await?, false),
        };

        if reconnected {
            update!(connection {
                username: username.as_str(),
                status: ConnectionStatus::Connected
            })
            .await?;
        }

        Credential::query()
            .filter(Credential::connection_id.eq(connection.id))
            .delete()
            .await?;

        store_credential(provider, &connection, credentials).await?;

        if let Some(id) = device_session {
            complete_device_session(id, connection.id).await?;
        }

        ConnectionPaired {
            connection: connection.clone(),
            reconnected,
        }
        .dispatch()
        .await?;

        Ok(PairedConnection {
            connection,
            reconnected,
        })
    })
    .await?;

    Ok(paired)
}

async fn new_connection(provider: &str, user_id: &str, username: &str) -> laravel::Result<Connection> {
    let defaults = BackupSettings::load().await?;
    let schedule_time = random_time(provider).await?;
    let lists_chosen_at = Provider::from_identifier(provider)
        .is_none_or(|provider| provider.capabilities().media_types.len() < 2)
        .then(|| laravel::now().timestamp());

    create!(Connection {
        provider: provider,
        provider_user_id: user_id,
        username: username,
        schedule: defaults.default_schedule,
        schedule_time: schedule_time,
        lists_chosen_at: lists_chosen_at,
        retention_keep_last: defaults.default_keep_last,
        retention_max_age_days: defaults.default_max_age_days,
    })
    .await
}

/// The old credentials are replaced without being read: they may be unreadable after an application key change.
async fn store_credential(
    provider: Provider,
    connection: &Connection,
    credentials: &ProviderCredentials,
) -> laravel::Result<()> {
    let scopes = (!credentials.scopes.is_empty()).then(|| laravel::db::Json(credentials.scopes.clone()));
    let metadata = match &credentials.metadata {
        Value::Null => None,
        Value::Array(items) if items.is_empty() => None,
        Value::Object(fields) if fields.is_empty() => None,
        metadata => Some(metadata.clone()),
    };

    create!(Credential {
        connection: connection,
        authentication_type: provider.authentication_type(),
        token: credentials.token.as_str(),
        refresh_token: credentials.refresh_token.clone(),
        expires_at: credentials.expires_at,
        scopes: scopes,
        metadata: metadata,
    })
    .await?;

    Ok(())
}

/// The account is recorded on the session so that any later check can say which one was connected, not only
/// the request that happened to complete it.
async fn complete_device_session(id: i64, connection_id: i64) -> laravel::Result<()> {
    update!(DeviceAuthorization::query().filter(DeviceAuthorization::id.eq(id)) {
        state: DeviceAuthorizationState::Completed,
        connection_id: Some(connection_id),
        next_poll_at: None::<Timestamp>,
    })
    .await?;

    Ok(())
}
