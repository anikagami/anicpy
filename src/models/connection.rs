use laravel::model::{Draft, Faker, HasMany, HasOne, Hooks, IntoCreate, create, factory, model};
use laravel::str::{Uuid, uuid7};
use laravel::time::Timestamp;

use crate::models::{ConnectionList, Credential};
use crate::support::{BackupSchedule, ConnectionStatus};

#[model(route_key = "uuid", hooks)]
pub struct Connection {
    pub id: i64,
    pub uuid: Uuid,
    pub provider: String,
    pub provider_user_id: String,
    pub username: String,
    pub display_name: Option<String>,
    #[default]
    pub status: ConnectionStatus,
    #[default]
    pub schedule: BackupSchedule,
    pub schedule_time: String,
    pub schedule_timezone: Option<String>,
    pub retention_keep_last: Option<u32>,
    pub retention_max_age_days: Option<u32>,
    /// When the administrator chose which lists to back up; empty until then, for an account that supplies more than one.
    pub lists_chosen_at: Option<Timestamp>,
    pub next_backup_at: Option<Timestamp>,
    pub last_synced_at: Option<Timestamp>,
    pub last_changed_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
    #[has_one]
    pub credential: HasOne<Option<Credential>>,
    #[has_many]
    pub lists: HasMany<ConnectionList>,
}

impl Hooks for Connection {
    async fn creating(connection: &mut Draft<Self>) -> laravel::Result<()> {
        if connection.get(Connection::uuid).is_none() {
            connection.set(Connection::uuid, uuid7());
        }

        Ok(())
    }
}

#[factory(Connection)]
pub struct ConnectionFactory;

impl ConnectionFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<Connection> {
        create!(Connection {
            provider: "anica",
            provider_user_id: fake.unique().alphanumeric(12),
            username: fake.user_name(),
            schedule_time: format!("{:02}:{:02}", fake.number(0..=23), fake.number(0..=59)),
            lists_chosen_at: laravel::now().timestamp(),
        })
    }
}
