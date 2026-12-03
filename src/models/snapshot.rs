use laravel::model::{BelongsTo, Draft, Faker, Hooks, IntoCreate, create, factory, model};
use laravel::str::{Uuid, uuid7};
use laravel::time::Timestamp;

use crate::constants::HASH_FORMAT_VERSION;
use crate::models::Connection;
use crate::support::{ChangeSummary, MediaType};

#[model(route_key = "uuid", hooks)]
pub struct Snapshot {
    pub id: i64,
    pub uuid: Uuid,
    pub connection_id: i64,
    #[default]
    pub media_type: MediaType,
    pub version_number: u32,
    pub path: String,
    pub content_hash: String,
    pub hash_format_version: u16,
    pub file_checksum: String,
    pub size_bytes: u64,
    pub entry_count: u32,
    pub change_summary: Option<ChangeSummary>,
    pub created_at: Timestamp,
    #[belongs_to]
    pub connection: BelongsTo<Connection>,
}

impl Hooks for Snapshot {
    async fn creating(snapshot: &mut Draft<Self>) -> laravel::Result<()> {
        if snapshot.get(Snapshot::uuid).is_none() {
            snapshot.set(Snapshot::uuid, uuid7());
        }

        Ok(())
    }
}

#[factory(Snapshot)]
pub struct SnapshotFactory;

impl SnapshotFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<Snapshot> {
        create!(Snapshot {
            connection: Connection::factory(),
            version_number: 1,
            path: format!("anica/{}/20261202T000000Z-v0001.json.gz", fake.uuid()),
            content_hash: fake.alphanumeric(64),
            hash_format_version: HASH_FORMAT_VERSION as u16,
            file_checksum: fake.alphanumeric(64),
            size_bytes: 1024,
            entry_count: 0,
            created_at: laravel::now(),
        })
    }
}
