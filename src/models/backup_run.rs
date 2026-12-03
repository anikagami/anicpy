use laravel::model::{BelongsTo, Faker, IntoCreate, create, factory, model};
use laravel::time::Timestamp;

use crate::models::{Connection, Snapshot};
use crate::support::{MediaType, RunStatus, Trigger};

#[model]
pub struct BackupRun {
    pub id: i64,
    pub connection_id: i64,
    #[default]
    pub media_type: MediaType,
    pub trigger: Trigger,
    #[default]
    pub status: RunStatus,
    pub snapshot_id: Option<i64>,
    #[default]
    pub added_count: u32,
    #[default]
    pub removed_count: u32,
    #[default]
    pub updated_count: u32,
    pub started_at: Timestamp,
    pub finished_at: Option<Timestamp>,
    pub error: Option<String>,
    #[belongs_to]
    pub connection: BelongsTo<Connection>,
    #[belongs_to]
    pub snapshot: BelongsTo<Option<Snapshot>>,
}

#[factory(BackupRun)]
pub struct BackupRunFactory;

impl BackupRunFactory {
    fn definition(_fake: &mut Faker) -> impl IntoCreate<BackupRun> {
        create!(BackupRun {
            connection: Connection::factory(),
            trigger: Trigger::Manual,
            started_at: laravel::now(),
        })
    }
}
