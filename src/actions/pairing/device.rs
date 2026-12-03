use laravel::cache;
use laravel::db::{self, values};
use laravel::model::{create, update};
use laravel::time::{Dates, Timestamp, ToSpan};

use super::{PairingError, save_paired_connection};
use crate::constants::{ANICA_CLIENT_ID, DEVICE_POLL_LOCK_LEASE, DEVICE_POLL_SLOW_DOWN};
use crate::models::{Connection, DeviceAuthorization, DeviceAuthorizationState};
use crate::services::providers::anica_oauth::{self, PollOutcome};
use crate::support::{Provider, ProviderError};

/// What the browser is told about a pairing session: where it stands and when it may ask again.
#[derive(Clone, Debug)]
pub struct DeviceProgress {
    pub state: DeviceAuthorizationState,
    pub next_poll_at: Option<Timestamp>,
    pub message: Option<String>,
    pub connection: Option<Connection>,
    pub reconnected: bool,
}

impl DeviceProgress {
    fn of(session: &DeviceAuthorization) -> Self {
        Self {
            state: session.state,
            next_poll_at: session.next_poll_at,
            message: None,
            connection: None,
            reconnected: false,
        }
    }

    fn with_message(mut self, message: impl Into<String>) -> Self {
        self.message = Some(message.into());
        self
    }
}

/// Asks Anica for a code and stores the session. The first poll is one interval away.
pub async fn start_device(
    provider: Provider,
    reconnecting: Option<&Connection>,
) -> Result<DeviceAuthorization, PairingError> {
    if provider != Provider::Anica {
        return Err(ProviderError::message(format!(
            "Provider [{}] does not pair by device authorization.",
            provider.identifier()
        ))
        .into());
    }

    if reconnecting.is_some_and(|connection| connection.provider != provider.identifier()) {
        return Err(ProviderError::message("The connection belongs to a different provider.").into());
    }

    let configuration_id = restore_configuration(provider).await?;

    let grant = anica_oauth::request_device_grant().await?;
    let now = laravel::now().timestamp();

    let session = create!(DeviceAuthorization {
        provider_configuration_id: configuration_id,
        connection_id: reconnecting.map(|connection| connection.id),
        device_code: grant.device_code,
        user_code: grant.user_code,
        verification_uri: grant.verification_uri,
        verification_uri_complete: grant.verification_uri_complete,
        expires_at: now.plus(i64::from(grant.expires_in).seconds()),
        polling_interval: grant.interval,
        next_poll_at: now.plus(i64::from(grant.interval).seconds()),
    })
    .await?;

    Ok(session)
}

/// The shared row is restored on every request, in case it was deleted or edited. It is written without being
/// read, so a secret that no longer decrypts cannot stand in the way.
async fn restore_configuration(provider: Provider) -> laravel::Result<i64> {
    let identifier = provider.identifier();
    let now = laravel::now();

    db::table("provider_configurations")
        .upsert(
            values! {
                provider: identifier,
                client_id: ANICA_CLIENT_ID,
                client_secret: None::<String>,
                callback_url: None::<String>,
                created_at: &now,
                updated_at: &now,
            },
            ["provider"],
            ["client_id", "client_secret", "callback_url", "updated_at"],
        )
        .await?;

    let id = db::query!("SELECT id FROM provider_configurations WHERE provider = {identifier}")
        .scalar::<i64>()
        .await?;

    id.ok_or_else(|| laravel::Error::msg("The shared configuration row was not saved."))
}

/// Checks the session once, if it is time to. The interval, the expiry and the one-poll-at-a-time rule are
/// enforced here, so any number of browser tabs asking cause at most one request to Anica per interval.
pub async fn poll_device(id: i64) -> Result<DeviceProgress, PairingError> {
    let lock = cache::lock(&format!("device-authorization:{id}"), DEVICE_POLL_LOCK_LEASE)?;

    match lock.get(|| poll_once(id)).await? {
        Some(progress) => progress,
        None => stored_progress(id).await,
    }
}

async fn poll_once(id: i64) -> laravel::Result<Result<DeviceProgress, PairingError>> {
    Ok(poll_under_lock(id).await)
}

async fn poll_under_lock(id: i64) -> Result<DeviceProgress, PairingError> {
    let Some(mut session) = DeviceAuthorization::find(id).await? else {
        return Ok(gone());
    };

    if session.state != DeviceAuthorizationState::Pending {
        return Ok(DeviceProgress::of(&session));
    }

    let now = laravel::now().timestamp();

    if session.expires_at <= now {
        update!(session {
            state: DeviceAuthorizationState::Expired
        })
        .await?;

        return Ok(DeviceProgress::of(&session));
    }

    if session.next_poll_at.is_some_and(|next| next > now) {
        return Ok(DeviceProgress::of(&session));
    }

    // Claimed before asking, so a request that times out cannot be followed by an early retry...
    let interval = i64::from(session.polling_interval);
    update!(session {
        next_poll_at: now.plus(interval.seconds())
    })
    .await?;

    let outcome = match anica_oauth::poll_device_code(&session.device_code).await {
        Ok(outcome) => outcome,
        Err(error) => return Ok(DeviceProgress::of(&session).with_message(error.to_string())),
    };

    match outcome {
        PollOutcome::Pending => {}
        PollOutcome::SlowDown => {
            let slower = session.polling_interval + DEVICE_POLL_SLOW_DOWN.as_secs() as u16;

            update!(session {
                polling_interval: slower,
                next_poll_at: now.plus(i64::from(slower).seconds()),
            })
            .await?;
        }
        PollOutcome::Denied => {
            update!(session {
                state: DeviceAuthorizationState::Denied
            })
            .await?
        }
        PollOutcome::Expired => {
            update!(session {
                state: DeviceAuthorizationState::Expired
            })
            .await?
        }
        PollOutcome::Approved(credentials) => return approve(session, credentials).await,
    }

    Ok(DeviceProgress::of(&session))
}

async fn approve(
    mut session: DeviceAuthorization,
    credentials: crate::services::providers::ProviderCredentials,
) -> Result<DeviceProgress, PairingError> {
    let reconnecting = match session.connection_id {
        Some(id) => Connection::find(id).await?,
        None => None,
    };

    match save_paired_connection(Provider::Anica, credentials, reconnecting.as_ref(), Some(session.id)).await {
        Ok(paired) => {
            session.refresh().await?;

            Ok(DeviceProgress {
                connection: Some(paired.connection),
                reconnected: paired.reconnected,
                ..DeviceProgress::of(&session)
            })
        }
        Err(PairingError::Provider(error)) => {
            update!(session {
                state: DeviceAuthorizationState::Failed,
                next_poll_at: None::<Timestamp>
            })
            .await?;

            Ok(DeviceProgress::of(&session).with_message(error.to_string()))
        }
        Err(error) => Err(error),
    }
}

async fn stored_progress(id: i64) -> Result<DeviceProgress, PairingError> {
    Ok(match DeviceAuthorization::find(id).await? {
        Some(session) => DeviceProgress::of(&session),
        None => gone(),
    })
}

fn gone() -> DeviceProgress {
    DeviceProgress {
        state: DeviceAuthorizationState::Expired,
        next_poll_at: None,
        message: Some("The pairing session no longer exists.".to_owned()),
        connection: None,
        reconnected: false,
    }
}

/// Drops a session that is still waiting. One that has finished stays until it is pruned.
pub async fn cancel_device(id: i64) -> laravel::Result<()> {
    DeviceAuthorization::query()
        .filter(DeviceAuthorization::id.eq(id))
        .filter(DeviceAuthorization::state.eq(DeviceAuthorizationState::Pending))
        .delete()
        .await?;

    Ok(())
}

/// Deletes sessions that finished, or ran out of time without anyone polling them, more than a day ago: they
/// keep an encrypted device code that is of no use any more. Returns how many went.
pub async fn prune_device_authorizations() -> laravel::Result<u64> {
    let cutoff = laravel::now().timestamp().minus(1.day());
    let finished =
        DeviceAuthorization::state.ne(DeviceAuthorizationState::Pending) & DeviceAuthorization::updated_at.lt(cutoff);
    let abandoned = DeviceAuthorization::expires_at.lt(cutoff);

    DeviceAuthorization::query().filter(finished | abandoned).delete().await
}
