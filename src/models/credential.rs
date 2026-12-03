use laravel::crypt::Encrypted;
use laravel::db::Json;
use laravel::model::{BelongsTo, Faker, IntoCreate, create, factory, model};
use laravel::time::{Timestamp, ToSpan};

use crate::models::Connection;
use crate::support::AuthenticationType;

#[model]
pub struct Credential {
    pub id: i64,
    pub connection_id: i64,
    pub authentication_type: AuthenticationType,
    #[serde(skip)]
    pub token: Encrypted<String>,
    #[serde(skip)]
    pub refresh_token: Option<Encrypted<String>>,
    pub expires_at: Option<Timestamp>,
    pub scopes: Option<Json<Vec<String>>>,
    #[serde(skip)]
    pub metadata: Option<Encrypted<serde_json::Value>>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
    #[belongs_to]
    pub connection: BelongsTo<Connection>,
}

#[factory(Credential)]
pub struct CredentialFactory;

impl CredentialFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<Credential> {
        create!(Credential {
            connection: Connection::factory(),
            authentication_type: AuthenticationType::DeviceOauth,
            token: fake.alphanumeric(48),
            refresh_token: fake.alphanumeric(48),
            expires_at: fake.future(1.hour()),
        })
    }
}
