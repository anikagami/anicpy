use std::collections::HashMap;

use laravel::session::Session;
use laravel::str;
use serde::{Deserialize, Serialize};

use super::{PairingError, save_paired_connection};
use crate::models::Connection;
use crate::services::providers::OAuthClient;
use crate::support::{Provider, ProviderError};

const SESSION_KEY: &str = "oauth.pending";
const STATE_LENGTH: usize = 40;
const VERIFIER_LENGTH: usize = 64;
const AWAITING_WINDOW_SECONDS: i64 = 15 * 60;
const NOT_VALID: &str = "This authorization is not valid any more. Add the account again.";

/// One authorization the administrator was sent off to approve. Only one is awaited at a time.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
struct Pending {
    provider: String,
    code_verifier: String,
    connection: Option<i64>,
    started_at: i64,
}

#[derive(Clone, Debug)]
pub struct StartedAuthorization {
    pub url: String,
    pub state: String,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum AuthorizationState {
    Completed,
    Denied,
    Failed,
}

#[derive(Clone, Debug)]
pub struct AuthorizationOutcome {
    pub state: AuthorizationState,
    pub message: String,
    pub connection: Option<Connection>,
    pub reconnected: bool,
}

impl AuthorizationOutcome {
    fn failed(message: impl Into<String>) -> Self {
        Self::ended(AuthorizationState::Failed, message)
    }

    fn ended(state: AuthorizationState, message: impl Into<String>) -> Self {
        Self {
            state,
            message: message.into(),
            connection: None,
            reconnected: false,
        }
    }
}

/// What the administrator has been sent off to approve, for offering the paste form.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Awaiting {
    pub provider: Provider,
    pub connection_id: Option<i64>,
}

/// Builds the provider's authorization address and remembers the pairing in the session, replacing any other.
pub async fn start_authorization(
    session: &Session,
    provider: Provider,
    reconnecting: Option<&Connection>,
) -> Result<StartedAuthorization, PairingError> {
    if provider == Provider::Anica {
        return Err(ProviderError::message(format!(
            "Provider [{}] does not pair by authorization code.",
            provider.identifier()
        ))
        .into());
    }

    if reconnecting.is_some_and(|connection| connection.provider != provider.identifier()) {
        return Err(ProviderError::message("The connection belongs to a different provider.").into());
    }

    let client = OAuthClient::load(provider).await?;
    let state = str::random(STATE_LENGTH);
    let code_verifier = str::random(VERIFIER_LENGTH);
    let url = client.authorization_url(&state, &code_verifier);

    let pending = Pending {
        provider: provider.identifier().to_owned(),
        code_verifier,
        connection: reconnecting.map(|connection| connection.id),
        started_at: laravel::now().timestamp().as_second(),
    };

    session.put(SESSION_KEY, HashMap::from([(state.clone(), pending)]));

    Ok(StartedAuthorization { url, state })
}

/// Finishes a pairing from what the provider sent back. The state is consumed first, whatever happens next, so
/// a returned address works once.
pub async fn complete(
    session: &Session,
    provider: Provider,
    state: &str,
    code: Option<&str>,
    error: Option<&str>,
) -> AuthorizationOutcome {
    let Some(pending) = take(session, state).filter(|pending| pending.provider == provider.identifier()) else {
        return AuthorizationOutcome::failed(NOT_VALID);
    };

    let hint = if pending.connection.is_some() {
        "Reconnect the account again."
    } else {
        "Add the account again."
    };
    let name = provider.name();

    if let Some(error) = error {
        return if error == "access_denied" {
            AuthorizationOutcome::ended(
                AuthorizationState::Denied,
                format!("The connection was denied in {name}. {hint}"),
            )
        } else {
            let code = if is_safe_code(error) { error } else { "unknown_error" };

            AuthorizationOutcome::failed(format!("{name} refused the connection ({code}). {hint}"))
        };
    }

    let reconnecting = match pending.connection {
        Some(id) => match Connection::find(id).await {
            Ok(Some(connection)) => Some(connection),
            Ok(None) => return AuthorizationOutcome::failed("That connection no longer exists."),
            Err(error) => return internal(error, hint),
        },
        None => None,
    };

    let Some(code) = code.filter(|code| !code.trim().is_empty()) else {
        return AuthorizationOutcome::failed(format!("{name} did not send an authorization code. {hint}"));
    };

    match exchange_and_save(provider, code, &pending, reconnecting.as_ref()).await {
        Ok(paired) => {
            let (verb, past) = if paired.reconnected {
                ("Reconnected", true)
            } else {
                ("Connected", false)
            };

            AuthorizationOutcome {
                state: AuthorizationState::Completed,
                message: format!("{verb} the {name} account {}.", paired.connection.username),
                connection: Some(paired.connection),
                reconnected: past,
            }
        }
        Err(PairingError::Provider(error)) => AuthorizationOutcome::failed(format!("{error} {hint}")),
        Err(PairingError::Internal(error)) => internal(error, hint),
    }
}

async fn exchange_and_save(
    provider: Provider,
    code: &str,
    pending: &Pending,
    reconnecting: Option<&Connection>,
) -> Result<super::PairedConnection, PairingError> {
    let client = OAuthClient::load(provider).await?;
    let credentials = client.exchange_code(code, &pending.code_verifier).await?;

    save_paired_connection(provider, credentials, reconnecting, None).await
}

fn internal(error: laravel::Error, hint: &str) -> AuthorizationOutcome {
    tracing::error!(%error, "An authorization could not be completed");

    AuthorizationOutcome::failed(format!("The account could not be saved. {hint}"))
}

/// What the administrator pasted from the address bar after the provider's page: only the query counts.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PastedReturn {
    pub state: String,
    pub code: Option<String>,
    pub error: Option<String>,
}

/// Reads a pasted address. Only text with a `?`, a non-empty `state` and a non-empty `code` or `error` is a
/// return; the provider's own authorization address carries a state but neither. A parameter given twice counts
/// as absent.
pub fn parse_pasted_address(text: &str) -> Option<PastedReturn> {
    let query = text.trim().split_once('?')?.1;
    let query = query.split('#').next().unwrap_or_default();

    let mut seen: HashMap<String, Option<String>> = HashMap::new();

    for pair in query.split('&').filter(|pair| !pair.is_empty()) {
        let (name, value) = pair.split_once('=').unwrap_or((pair, ""));
        let name = decode(name)?;

        match seen.get_mut(&name) {
            Some(existing) => *existing = None,
            None => {
                seen.insert(name, Some(decode(value)?));
            }
        }
    }

    let mut value = |name: &str| seen.remove(name).flatten().filter(|value| !value.is_empty());

    let state = value("state")?;
    let (code, error) = (value("code"), value("error"));

    (code.is_some() || error.is_some()).then_some(PastedReturn { state, code, error })
}

/// Completes a pairing from a pasted address, taking the provider from the pending entry the state matches.
/// `None` when the text isn't a return, so the administrator can paste again.
pub async fn complete_pasted(session: &Session, text: &str) -> Option<AuthorizationOutcome> {
    let returned = parse_pasted_address(text)?;

    let provider = pending(session)
        .remove(&returned.state)
        .and_then(|pending| Provider::from_identifier(&pending.provider));

    let Some(provider) = provider else {
        return Some(AuthorizationOutcome::failed(NOT_VALID));
    };

    Some(
        complete(
            session,
            provider,
            &returned.state,
            returned.code.as_deref(),
            returned.error.as_deref(),
        )
        .await,
    )
}

pub fn awaiting(session: &Session) -> Option<Awaiting> {
    let now = laravel::now().timestamp().as_second();

    pending(session)
        .into_values()
        .filter(|pending| now - pending.started_at <= AWAITING_WINDOW_SECONDS)
        .find_map(|pending| {
            Some(Awaiting {
                provider: Provider::from_identifier(&pending.provider)?,
                connection_id: pending.connection,
            })
        })
}

/// Forgets every pending authorization, so a later return is refused.
pub fn abandon(session: &Session) {
    session.forget(SESSION_KEY);
}

fn pending(session: &Session) -> HashMap<String, Pending> {
    session.get(SESSION_KEY).unwrap_or_default()
}

/// Removes and returns the entry for `state`, leaving the others. A state of the wrong shape matches nothing.
fn take(session: &Session, state: &str) -> Option<Pending> {
    if state.len() != STATE_LENGTH || !state.bytes().all(|byte| byte.is_ascii_alphanumeric()) {
        return None;
    }

    let mut entries = pending(session);
    let found = entries.remove(state);

    if found.is_some() {
        if entries.is_empty() {
            session.forget(SESSION_KEY);
        } else {
            session.put(SESSION_KEY, entries);
        }
    }

    found
}

fn is_safe_code(code: &str) -> bool {
    (1..=40).contains(&code.len()) && code.bytes().all(|byte| byte.is_ascii_lowercase() || byte == b'_')
}

/// Percent-decoding of a query component, with `+` as a space.
fn decode(component: &str) -> Option<String> {
    let bytes = component.as_bytes();
    let mut decoded = Vec::with_capacity(bytes.len());
    let mut index = 0;

    while index < bytes.len() {
        match bytes[index] {
            b'%' => {
                let hex = component.get(index + 1..index + 3)?;
                decoded.push(u8::from_str_radix(hex, 16).ok()?);
                index += 3;
            }
            b'+' => {
                decoded.push(b' ');
                index += 1;
            }
            byte => {
                decoded.push(byte);
                index += 1;
            }
        }
    }

    String::from_utf8(decoded).ok()
}
