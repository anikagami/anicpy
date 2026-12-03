use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::actions::connections::{connected_accounts, find_by_uuid};
use crate::actions::provider_apps::{self, AppDetails, AppType, SaveError};
use crate::support::{AccountLabel, Provider, ToastKind, flash_toast};

#[laravel::query]
pub struct SetupQuery {
    /// The account the page was opened to reconnect.
    connection: Option<String>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Reconnecting {
    id: String,
    username: String,
}

/// What the form is submitted with. `app_type` is MyAnimeList's; AniList's app is always confidential.
#[laravel::input]
#[validate(anyone)]
pub struct AppForm {
    app_type: Option<AppType>,
    #[validate(required, max_length(255), label = "client ID")]
    client_id: String,
    #[validate(max_length(512), label = "client secret")]
    client_secret: Option<String>,
    #[validate(required, url, max_length(2048), label = "redirect URL")]
    callback_url: String,
}

pub async fn myanimelist_show(Query(query): Query<SetupQuery>, request: Request) -> laravel::Result<Page> {
    show(Provider::MyAnimeList, &request, query).await
}

pub async fn anilist_show(Query(query): Query<SetupQuery>, request: Request) -> laravel::Result<Page> {
    show(Provider::AniList, &request, query).await
}

pub async fn myanimelist_update(Valid(form): Valid<AppForm>) -> laravel::Result<Redirect> {
    update(Provider::MyAnimeList, form).await
}

pub async fn anilist_update(Valid(form): Valid<AppForm>) -> laravel::Result<Redirect> {
    update(Provider::AniList, form).await
}

pub async fn myanimelist_destroy() -> laravel::Result<Redirect> {
    destroy(Provider::MyAnimeList).await
}

pub async fn anilist_destroy() -> laravel::Result<Redirect> {
    destroy(Provider::AniList).await
}

async fn show(provider: Provider, request: &Request, query: SetupQuery) -> laravel::Result<Page> {
    let saved = provider_apps::saved(provider).await?;
    let origin = request.origin();
    let default_callback_url = format!("{origin}/oauth/{}/callback", provider.identifier());

    let reconnecting = match query.connection.as_deref() {
        Some(id) => find_by_uuid(id)
            .await?
            .filter(|connection| connection.provider == provider.identifier())
            .map(|connection| Reconnecting {
                id: connection.uuid.to_string(),
                username: connection.username,
            }),
        None => None,
    };

    let affected: Vec<AccountLabel> = connected_accounts(provider.identifier())
        .await?
        .iter()
        .map(AccountLabel::from)
        .collect();

    let filled = |value: &Option<String>| value.as_deref().is_some_and(|value| !value.trim().is_empty());
    let complete =
        filled(&saved.client_id) && filled(&saved.callback_url) && (provider != Provider::AniList || saved.has_secret);

    Ok(inertia::render(
        match provider {
            Provider::MyAnimeList => "Connections/MyAnimeList",
            _ => "Connections/AniList",
        },
        props! {
            saved => complete,
            clientId => saved.client_id,
            hasSecret => saved.has_secret,
            appType => if saved.has_secret { AppType::Web } else { AppType::Other },
            callbackUrl => saved.callback_url.filter(|url| !url.trim().is_empty()).unwrap_or_else(|| default_callback_url.clone()),
            defaultCallbackUrl => default_callback_url,
            homepageUrl => format!("{origin}/"),
            affected,
            reconnecting,
        },
    ))
}

async fn update(provider: Provider, form: AppForm) -> laravel::Result<Redirect> {
    let app_type = match provider {
        Provider::MyAnimeList => match form.app_type {
            Some(app_type) => app_type,
            None => invalid!(app_type => "The app type field is required."),
        },
        _ => AppType::Web,
    };

    let saved = provider_apps::save(
        provider,
        AppDetails {
            app_type,
            client_id: form.client_id,
            client_secret: form.client_secret,
            callback_url: form.callback_url,
        },
    )
    .await;

    match saved {
        Ok(flagged) => flash_toast(
            ToastKind::Success,
            format!("Saved the {}.{}", subject(provider), reconnect_note(flagged)),
        )?,
        Err(SaveError::SecretRequired) => invalid!(client_secret => "The client secret field is required."),
        Err(SaveError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::back())
}

async fn destroy(provider: Provider) -> laravel::Result<Redirect> {
    let flagged = provider_apps::reset(provider).await?;

    flash_toast(
        ToastKind::Success,
        format!("Reset the {}.{}", subject(provider), reconnect_note(flagged)),
    )?;

    Ok(Redirect::back())
}

fn subject(provider: Provider) -> String {
    match provider {
        Provider::AniList => "AniList client".to_owned(),
        _ => format!("{} app", provider.name()),
    }
}

fn reconnect_note(flagged: u64) -> String {
    match flagged {
        0 => String::new(),
        1 => " 1 account has to be reconnected.".to_owned(),
        count => format!(" {count} accounts have to be reconnected."),
    }
}
