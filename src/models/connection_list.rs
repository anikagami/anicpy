use laravel::model::{BelongsTo, Faker, IntoCreate, create, factory, model};
use laravel::time::Timestamp;

use crate::models::{Connection, ListVersion};
use crate::support::MediaType;

#[model]
pub struct ConnectionList {
    pub id: i64,
    pub connection_id: i64,
    pub media_type: MediaType,
    #[default]
    pub enabled: bool,
    pub current_version_id: Option<i64>,
    pub previous_version_id: Option<i64>,
    pub last_synced_at: Option<Timestamp>,
    pub last_changed_at: Option<Timestamp>,
    #[belongs_to]
    pub connection: BelongsTo<Connection>,
    #[belongs_to]
    pub current_version: BelongsTo<Option<ListVersion>>,
    #[belongs_to]
    pub previous_version: BelongsTo<Option<ListVersion>>,
}

#[factory(ConnectionList)]
pub struct ConnectionListFactory;

impl ConnectionListFactory {
    fn definition(_fake: &mut Faker) -> impl IntoCreate<ConnectionList> {
        create!(ConnectionList {
            connection: Connection::factory(),
            media_type: MediaType::Manga,
        })
    }
}
