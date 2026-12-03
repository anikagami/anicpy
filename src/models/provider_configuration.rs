use laravel::crypt::Encrypted;
use laravel::db;
use laravel::model::{Faker, HasMany, IntoCreate, create, factory, model};
use laravel::time::Timestamp;
use serde::Serialize;

use crate::models::DeviceAuthorization;

#[model]
pub struct ProviderConfiguration {
    pub id: i64,
    pub provider: String,
    pub client_id: Option<String>,
    #[serde(skip)]
    pub client_secret: Option<Encrypted<String>>,
    pub callback_url: Option<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
    #[has_many]
    pub device_authorizations: HasMany<DeviceAuthorization>,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct ProviderApps {
    pub myanimelist: bool,
    pub anilist: bool,
}

impl ProviderConfiguration {
    /// Which OAuth apps are saved, read without decrypting any secret so that a changed application key
    /// cannot break every page. MyAnimeList needs a client id and a redirect URL; AniList also a secret...
    pub async fn saved_apps() -> laravel::Result<ProviderApps> {
        let rows = db::query!(
            "SELECT provider, client_id, callback_url, client_secret IS NOT NULL AS has_secret \
             FROM provider_configurations WHERE provider IN ('mal', 'anilist')"
        )
        .select()
        .await?;

        let mut apps = ProviderApps::default();

        for row in rows {
            let provider: String = row.try_get("provider")?;
            let client_id: Option<String> = row.try_get("client_id")?;
            let callback_url: Option<String> = row.try_get("callback_url")?;
            let has_secret: i64 = row.try_get("has_secret")?;
            let filled = |value: &Option<String>| value.as_deref().is_some_and(|value| !value.trim().is_empty());
            let complete = filled(&client_id) && filled(&callback_url);

            match provider.as_str() {
                "mal" => apps.myanimelist = complete,
                "anilist" => apps.anilist = complete && has_secret == 1,
                _ => {}
            }
        }

        Ok(apps)
    }
}

#[factory(ProviderConfiguration)]
pub struct ProviderConfigurationFactory;

impl ProviderConfigurationFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<ProviderConfiguration> {
        create!(ProviderConfiguration {
            provider: fake.unique().word(),
            client_id: fake.alphanumeric(32),
            client_secret: fake.alphanumeric(64),
            callback_url: "http://localhost:8000/oauth/example/callback",
        })
    }
}
