use laravel::model::{BelongsTo, Draft, Faker, HasMany, Hooks, IntoCreate, create, factory, model};
use laravel::str::{Uuid, uuid7};
use laravel::time::Timestamp;

use crate::constants::HASH_FORMAT_VERSION;
use crate::models::{Connection, ListEntry};
use crate::support::{ChangeSummary, MediaType};

#[model(hooks)]
pub struct ListVersion {
    pub id: i64,
    pub uuid: Uuid,
    pub connection_id: i64,
    #[default]
    pub media_type: MediaType,
    pub version_number: u32,
    pub content_hash: String,
    pub hash_format_version: u16,
    pub entry_count: u32,
    pub change_summary: Option<ChangeSummary>,
    pub created_at: Timestamp,
    #[belongs_to]
    pub connection: BelongsTo<Connection>,
    #[has_many]
    pub entries: HasMany<ListEntry>,
}

impl Hooks for ListVersion {
    async fn creating(version: &mut Draft<Self>) -> laravel::Result<()> {
        if version.get(ListVersion::uuid).is_none() {
            version.set(ListVersion::uuid, uuid7());
        }

        Ok(())
    }
}

#[factory(ListVersion)]
pub struct ListVersionFactory;

impl ListVersionFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<ListVersion> {
        create!(ListVersion {
            connection: Connection::factory(),
            version_number: 1,
            content_hash: fake.alphanumeric(64),
            hash_format_version: HASH_FORMAT_VERSION as u16,
            entry_count: 0,
            created_at: laravel::now(),
        })
    }
}
