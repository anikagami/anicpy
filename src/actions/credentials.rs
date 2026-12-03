//! Supplies a provider call with credentials that are valid now, renewing them first when they are about to
//! lapse. Spec: `docu/authentication/credential-lifecycle.md`.

use std::time::Duration;

use laravel::cache::{self, LockTimeout};
use laravel::db;
use laravel::{crypt, task};

use crate::actions::connections::require_reauthorization;
use crate::constants::{MUST_RENEW_WITHIN, RENEWAL_LOCK_LEASE, RENEWAL_LOCK_WAIT};
use crate::models::{Connection, Credential};
use crate::services::providers::ProviderCredentials;
use crate::support::{ConnectionStatus, Provider, ProviderError, write_transaction};

const SAVE_ATTEMPTS: u32 = 3;
const SAVE_PAUSE: Duration = Duration::from_millis(100);

const UNREADABLE: &str = "The stored credentials of this account can no longer be read, which happens when the application key changes. Authorize the account again.";
const STILL_RENEWING: &str = "The credentials of this account are still being renewed. Try again shortly.";
const NOT_SAVED: &str = "The renewed credentials could not be saved, so the previous ones can no longer be used. Authorize the account again.";
const CANNOT_RENEW: &str = "The credentials of this account have expired and cannot be renewed.";

/// Called before every provider request. The state is read from the database each time, never from a model
/// that may be stale, because another worker may have renewed or flagged the account in the meantime.
pub async fn usable_credentials(connection_id: i64) -> Result<ProviderCredentials, ProviderError> {
    let state = read_state(connection_id).await?;

    if !state.credentials.expires_within(state.renewal_lead()) {
        return Ok(state.credentials);
    }

    let lock = cache::lock(&format!("credentials:renew:{connection_id}"), RENEWAL_LOCK_LEASE).map_err(internal)?;

    let renewed = lock.block(RENEWAL_LOCK_WAIT).get(|| renew(connection_id)).await;

    match renewed {
        Ok(result) => result,
        Err(error) if error.is::<LockTimeout>() => Err(ProviderError::message(STILL_RENEWING)),
        Err(error) => Err(internal(error)),
    }
}

/// Runs with the renewal lock held, so what another caller already renewed is picked up by the re-read.
async fn renew(connection_id: i64) -> laravel::Result<Result<ProviderCredentials, ProviderError>> {
    let state = match read_state(connection_id).await {
        Ok(state) => state,
        Err(error) => return Ok(Err(error)),
    };

    if !state.credentials.expires_within(state.renewal_lead()) {
        return Ok(Ok(state.credentials));
    }

    let current = state.credentials;
    let renewable = state
        .provider
        .is_some_and(|provider| provider.capabilities().renews_credentials());

    let (Some(provider), true, true) = (state.provider, renewable, current.refresh_token.is_some()) else {
        flag(connection_id).await;

        return Ok(Err(ProviderError::reauthorization_required(CANNOT_RENEW)));
    };

    let renewed = match provider.renew(&current).await {
        Ok(renewed) => renewed,
        Err(error) if error.requires_reauthorization() => {
            flag(connection_id).await;

            return Ok(Err(error));
        }
        Err(error) if current.expires_within(MUST_RENEW_WITHIN) => return Ok(Err(error)),
        Err(error) => {
            tracing::warn!(connection_id, %error, "Renewing credentials early failed, so the current token is used");

            return Ok(Ok(current));
        }
    };

    if let Err(error) = save(state.credential_id, &renewed).await {
        tracing::error!(connection_id, %error, "Renewed credentials could not be saved");
        flag(connection_id).await;

        return Ok(Err(ProviderError::reauthorization_required(NOT_SAVED)));
    }

    Ok(Ok(renewed))
}

struct State {
    provider: Option<Provider>,
    credential_id: i64,
    credentials: ProviderCredentials,
}

impl State {
    /// Providers that renew ask for it early, but never later than shortly before the token lapses.
    fn renewal_lead(&self) -> Duration {
        let preferred = match self.provider {
            Some(provider) if provider.capabilities().renews_credentials() => provider.renew_before_expiry(),
            _ => Duration::ZERO,
        };

        preferred.max(MUST_RENEW_WITHIN)
    }
}

async fn read_state(connection_id: i64) -> Result<State, ProviderError> {
    let connection = Connection::find(connection_id).await.map_err(internal)?;

    let Some(connection) = connection.filter(|connection| connection.status != ConnectionStatus::Disconnected) else {
        return Err(ProviderError::reauthorization_required("This account is disconnected."));
    };

    if connection.status == ConnectionStatus::ReauthorizationRequired {
        return Err(ProviderError::reauthorization_required(
            "This account must be authorized again before it can be used.",
        ));
    }

    let credential = match Credential::query()
        .filter(Credential::connection_id.eq(connection_id))
        .first()
        .await
    {
        Ok(Some(credential)) => credential,
        Ok(None) => {
            return Err(ProviderError::reauthorization_required(
                "This account has no stored credentials.",
            ));
        }
        Err(error) if secrets_unreadable(connection_id).await => {
            tracing::error!(connection_id, %error, "Stored credentials cannot be decrypted");

            return Err(ProviderError::reauthorization_required(UNREADABLE));
        }
        Err(error) => return Err(internal(error)),
    };

    Ok(State {
        provider: Provider::from_identifier(&connection.provider),
        credential_id: credential.id,
        credentials: ProviderCredentials {
            token: credential.token.to_string(),
            refresh_token: credential.refresh_token.as_ref().map(|token| token.to_string()),
            expires_at: credential.expires_at,
            scopes: credential
                .scopes
                .as_ref()
                .map(|scopes| scopes.to_vec())
                .unwrap_or_default(),
            metadata: credential
                .metadata
                .as_ref()
                .map_or(serde_json::Value::Null, |metadata| (**metadata).clone()),
        },
    })
}

/// Whether a stored secret fails to decrypt with the current and previous keys, as after a key change.
async fn secrets_unreadable(connection_id: i64) -> bool {
    let rows =
        db::query!("SELECT token, refresh_token, metadata FROM credentials WHERE connection_id = {connection_id}")
            .select()
            .await
            .unwrap_or_default();

    rows.iter().any(|row| {
        ["token", "refresh_token", "metadata"].into_iter().any(|column| {
            row.try_get::<Option<String>>(column)
                .ok()
                .flatten()
                .is_some_and(|payload| crypt::decrypt_string(&payload).is_err())
        })
    })
}

/// Writes the renewed token pair, retrying a failed write: the provider already consumed the old refresh
/// token, so losing the new one costs the account its authorization.
async fn save(credential_id: i64, renewed: &ProviderCredentials) -> laravel::Result<()> {
    let mut attempt = 1;

    loop {
        match write(credential_id, renewed).await {
            Ok(()) => return Ok(()),
            Err(error) if attempt >= SAVE_ATTEMPTS => return Err(error),
            Err(_) => {
                attempt += 1;
                task::sleep(SAVE_PAUSE).await;
            }
        }
    }
}

async fn write(credential_id: i64, renewed: &ProviderCredentials) -> laravel::Result<()> {
    write_transaction(async |_| {
        let mut credential = Credential::find_or_fail(credential_id).await?;
        let scopes = (!renewed.scopes.is_empty()).then(|| laravel::db::Json(renewed.scopes.clone()));

        credential
            .update()
            .token(&renewed.token)
            .refresh_token(renewed.refresh_token.as_deref())
            .expires_at(renewed.expires_at)
            .scopes(scopes)
            .await?;

        Ok(())
    })
    .await
}

async fn flag(connection_id: i64) {
    if let Err(error) = require_reauthorization(connection_id).await {
        tracing::error!(connection_id, %error, "The account could not be flagged for reauthorization");
    }
}

/// An unexpected failure is logged in full and shown as a fixed sentence.
fn internal(error: impl std::fmt::Display) -> ProviderError {
    tracing::error!(%error, "Credentials could not be supplied");

    ProviderError::message("The credentials of this account could not be read.")
}
