use laravel::Enum;
use laravel::crypt::Encrypted;
use laravel::model::{BelongsTo, Faker, IntoCreate, create, factory, model};
use laravel::time::{Timestamp, ToSpan};
use serde::{Deserialize, Serialize};

use crate::models::{Connection, ProviderConfiguration};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum DeviceAuthorizationState {
    Pending,
    Completed,
    Denied,
    Expired,
    Failed,
}

#[model]
pub struct DeviceAuthorization {
    pub id: i64,
    pub provider_configuration_id: i64,
    pub connection_id: Option<i64>,
    #[serde(skip)]
    pub device_code: Encrypted<String>,
    pub user_code: String,
    pub verification_uri: String,
    pub verification_uri_complete: Option<String>,
    pub expires_at: Timestamp,
    #[default]
    pub polling_interval: u16,
    pub next_poll_at: Option<Timestamp>,
    #[default]
    pub state: DeviceAuthorizationState,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
    #[belongs_to]
    pub provider_configuration: BelongsTo<ProviderConfiguration>,
    #[belongs_to]
    pub connection: BelongsTo<Option<Connection>>,
}

#[factory(DeviceAuthorization)]
pub struct DeviceAuthorizationFactory;

impl DeviceAuthorizationFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<DeviceAuthorization> {
        create!(DeviceAuthorization {
            provider_configuration: ProviderConfiguration::factory(),
            device_code: fake.alphanumeric(40),
            user_code: fake.alphanumeric(8),
            verification_uri: "https://anica.jp/device",
            expires_at: laravel::now() + 10.minutes(),
        })
    }
}
