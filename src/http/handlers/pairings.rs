use laravel::inertia;
use laravel::prelude::*;
use laravel::session::Session;

use crate::actions::connections::find_by_uuid;
use crate::actions::pairing::{PairingError, cancel_device, start_authorization, start_device};
use crate::models::ProviderConfiguration;
use crate::support::Provider;

#[laravel::input]
#[validate(anyone)]
pub struct Start {
    provider: String,
    /// The account being reconnected.
    connection: Option<String>,
}

/// `POST /connections/pairings`. Anica shows a code on the page; MyAnimeList and AniList send the browser to
/// the provider, or to the setup page first when there is no app to send it with.
pub async fn store(session: Session, Valid(form): Valid<Start>) -> laravel::Result<Response> {
    let provider = [Provider::Anica, Provider::MyAnimeList, Provider::AniList]
        .into_iter()
        .find(|provider| provider.slug() == form.provider);

    let Some(provider) = provider else {
        return failed("That provider cannot be added.");
    };

    let reconnecting = match form.connection.as_deref() {
        Some(id) => match find_by_uuid(id).await? {
            Some(connection) => Some(connection),
            None => return failed("That connection no longer exists."),
        },
        None => None,
    };

    if provider == Provider::Anica {
        return match start_device(provider, reconnecting.as_ref()).await {
            Ok(session) => Ok(Redirect::to(format!("/connections?pairing={}", session.id)).into_response()),
            Err(error) => failed_with(error),
        };
    }

    let apps = ProviderConfiguration::saved_apps().await?;
    let saved = match provider {
        Provider::MyAnimeList => apps.myanimelist,
        _ => apps.anilist,
    };

    if !saved {
        let setup = match &reconnecting {
            Some(connection) => format!("/connections/{}?connection={}", provider.slug(), connection.uuid),
            None => format!("/connections/{}", provider.slug()),
        };

        return Ok(Redirect::to(setup).into_response());
    }

    match start_authorization(&session, provider, reconnecting.as_ref()).await {
        Ok(started) => Ok(inertia::location(&started.url)?.into_response()),
        Err(error) => failed_with(error),
    }
}

/// `DELETE /connections/pairings/{pairing}`: give up on a code that was shown.
pub async fn destroy(Params(id): Params<i64>) -> laravel::Result<Redirect> {
    cancel_device(id).await?;

    Ok(Redirect::to("/connections"))
}

fn failed_with(error: PairingError) -> laravel::Result<Response> {
    match error {
        PairingError::Provider(error) => failed(&error.to_string()),
        PairingError::Internal(error) => Err(error),
    }
}

fn failed(message: &str) -> laravel::Result<Response> {
    inertia::flash("pairingError", message)?;

    Ok(Redirect::to("/connections").into_response())
}
