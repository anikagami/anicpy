use laravel::time::Timestamp;
use serde::Serialize;

use super::{PairingError, poll_device};
use crate::models::{Connection, DeviceAuthorization, DeviceAuthorizationState};
use crate::support::Provider;

/// A device pairing as the browser sees it: the code to show, when to ask again, and how it ended.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PairingView {
    pub id: i64,
    pub state: DeviceAuthorizationState,
    pub user_code: Option<String>,
    pub verification_uri: Option<String>,
    pub verification_uri_complete: Option<String>,
    pub expires_at: Option<Timestamp>,
    /// Seconds between checks; it grows when the provider asks for a slower pace.
    pub interval: u16,
    /// The username being reconnected, when this is a reconnection.
    pub reconnecting: Option<String>,
    /// Why it ended, or a passing problem while still waiting.
    pub message: Option<String>,
}

/// Checks the session (the server decides whether Anica may be asked yet) and describes it.
pub async fn pairing_view(id: i64) -> Result<PairingView, PairingError> {
    let progress = poll_device(id).await?;
    let session = DeviceAuthorization::find(id).await?;
    let reconnecting = match session.as_ref().and_then(|session| session.connection_id) {
        Some(connection_id) => Connection::find(connection_id).await?,
        None => None,
    };
    let reconnect = reconnecting.is_some();
    let hint = if reconnect {
        "Reconnect the account again."
    } else {
        "Add the account again."
    };
    let name = Provider::Anica.name();

    let message = match progress.state {
        DeviceAuthorizationState::Completed => connected_message(session.as_ref(), reconnecting.as_ref()),
        DeviceAuthorizationState::Denied => Some(format!("The connection was denied in {name}. {hint}")),
        DeviceAuthorizationState::Expired => Some(
            progress
                .message
                .clone()
                .unwrap_or_else(|| format!("The code expired before it was approved. {hint}")),
        ),
        DeviceAuthorizationState::Failed => Some(format!(
            "{} {hint}",
            progress
                .message
                .clone()
                .unwrap_or_else(|| "The connection failed.".to_owned())
        )),
        DeviceAuthorizationState::Pending => progress.message.clone(),
    };

    // The code is shown only while it can still be used.
    let waiting = progress.state == DeviceAuthorizationState::Pending;
    let shown = session.as_ref().filter(|_| waiting);

    Ok(PairingView {
        id,
        state: progress.state,
        user_code: shown.map(|session| session.user_code.clone()),
        verification_uri: shown.map(|session| session.verification_uri.clone()),
        verification_uri_complete: shown.and_then(|session| session.verification_uri_complete.clone()),
        expires_at: shown.map(|session| session.expires_at),
        interval: session.as_ref().map_or(5, |session| session.polling_interval),
        reconnecting: reconnecting.map(|connection| connection.username),
        message,
    })
}

/// Built from what is stored, not from the request that completed the pairing: another request may have
/// approved it, and the page asking now must still be told which account was connected.
fn connected_message(session: Option<&DeviceAuthorization>, connection: Option<&Connection>) -> Option<String> {
    let (session, connection) = session.zip(connection)?;
    let verb = if connection.created_at < session.created_at {
        "Reconnected"
    } else {
        "Connected"
    };

    Some(format!(
        "{verb} the {} account {}.",
        Provider::Anica.name(),
        connection.username
    ))
}
