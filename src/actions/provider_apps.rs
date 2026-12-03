//! The administrator's own MyAnimeList and AniList apps. Spec: `docu/routes/connections.md`.
//!
//! The saved secret is only ever written, never read back: pages learn that one exists, and a blank secret on
//! a later save keeps it. Everything here reads and writes the table directly so a secret that no longer
//! decrypts (after an application key change) cannot stand in the way of replacing it.

use laravel::crypt;
use laravel::db::{self, values};
use serde::{Deserialize, Serialize};

use crate::actions::connections::flag_connected;
use crate::support::{Provider, write_transaction};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
pub enum AppType {
    Web,
    Other,
}

/// What is saved, without the secret.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct SavedApp {
    pub client_id: Option<String>,
    pub callback_url: Option<String>,
    pub has_secret: bool,
}

/// What the administrator submitted. A blank `client_secret` keeps the saved one (`None`), and `Other` apps
/// have none.
#[derive(Clone, Debug)]
pub struct AppDetails {
    pub app_type: AppType,
    pub client_id: String,
    pub client_secret: Option<String>,
    pub callback_url: String,
}

#[derive(Debug, thiserror::Error)]
pub enum SaveError {
    #[error("The client secret field is required.")]
    SecretRequired,
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for SaveError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}

pub async fn saved(provider: Provider) -> laravel::Result<SavedApp> {
    let identifier = provider.identifier();
    let rows = db::query!(
        "SELECT client_id, callback_url, client_secret IS NOT NULL AS has_secret \
         FROM provider_configurations WHERE provider = {identifier}"
    )
    .select()
    .await?;

    let Some(row) = rows.into_iter().next() else {
        return Ok(SavedApp::default());
    };

    Ok(SavedApp {
        client_id: row.try_get("client_id")?,
        callback_url: row.try_get("callback_url")?,
        has_secret: row.try_get::<i64>("has_secret")? == 1,
    })
}

/// Saves the app. When the client id was replaced, every connected account of the provider is flagged in the
/// same transaction, since tokens belong to the client that issued them. Returns how many were flagged.
pub async fn save(provider: Provider, details: AppDetails) -> Result<u64, SaveError> {
    let before = saved(provider).await?;
    let client_id = details.client_id.trim().to_owned();
    let callback_url = details.callback_url.trim().to_owned();
    let secret = details
        .client_secret
        .as_deref()
        .map(str::trim)
        .filter(|secret| !secret.is_empty());

    // Web apps (and AniList, which is always confidential) need a secret: a new one, or the one already saved.
    let confidential = provider == Provider::AniList || details.app_type == AppType::Web;

    if confidential && secret.is_none() && !before.has_secret {
        return Err(SaveError::SecretRequired);
    }

    let replaced = before
        .client_id
        .as_deref()
        .is_some_and(|saved| !saved.is_empty() && saved != client_id);

    let now = laravel::now();
    let identifier = provider.identifier();
    let encrypted = secret
        .map(crypt::encrypt_string)
        .transpose()
        .map_err(|error| laravel::Error::msg(error.to_string()))?;

    let flagged = write_transaction(async |_| {
        let mut update = vec!["client_id", "callback_url", "updated_at"];
        let row = values! {
            provider: identifier,
            client_id: client_id.as_str(),
            callback_url: callback_url.as_str(),
            client_secret: encrypted.clone(),
            created_at: &now,
            updated_at: &now,
        };

        // An app that needs no secret drops a saved one; otherwise a blank field leaves it as it was.
        if !confidential || encrypted.is_some() {
            update.push("client_secret");
        }

        db::table("provider_configurations")
            .upsert(row, ["provider"], update)
            .await?;

        if replaced {
            flag_connected(identifier).await
        } else {
            Ok(0)
        }
    })
    .await?;

    Ok(flagged)
}

/// Deletes the saved app and flags every connected account of the provider. Returns how many were flagged.
pub async fn reset(provider: Provider) -> laravel::Result<u64> {
    let identifier = provider.identifier();

    write_transaction(async |_| {
        db::table("provider_configurations")
            .filter(db::col("provider").eq(identifier))
            .delete()
            .await?;

        flag_connected(identifier).await
    })
    .await
}
