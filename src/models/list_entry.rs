use laravel::model::{BelongsTo, Faker, IntoCreate, create, factory, model, row};
use laravel::stream::TryStreamExt;

use crate::models::ListVersion;

const INSERT_CHUNK: usize = 80;
const READ_CHUNK: u64 = 500;

#[model]
pub struct ListEntry {
    pub id: i64,
    pub list_version_id: i64,
    pub provider_media_id: String,
    pub title: String,
    pub entry_hash: String,
    pub data: serde_json::Value,
    #[belongs_to]
    pub list_version: BelongsTo<ListVersion>,
}

pub struct NewListEntry {
    pub provider_media_id: String,
    pub title: String,
    pub entry_hash: String,
    pub data: serde_json::Value,
}

impl ListEntry {
    pub async fn insert_all(version: &ListVersion, entries: Vec<NewListEntry>) -> laravel::Result<()> {
        for chunk in entries.chunks(INSERT_CHUNK) {
            let rows = chunk.iter().map(|entry| {
                row!(ListEntry {
                    list_version_id: version.id,
                    provider_media_id: &entry.provider_media_id,
                    title: &entry.title,
                    entry_hash: &entry.entry_hash,
                    data: &entry.data,
                })
            });

            ListEntry::insert(rows).await?;
        }

        Ok(())
    }

    pub async fn of_version(version: &ListVersion) -> laravel::Result<Vec<ListEntry>> {
        let mut entries = Vec::new();
        let mut pages = ListEntry::query()
            .filter(ListEntry::list_version_id.eq(version.id))
            .chunk_by_id(READ_CHUNK);

        while let Some(page) = pages.try_next().await? {
            entries.extend(page);
        }

        Ok(entries)
    }
}

#[factory(ListEntry)]
pub struct ListEntryFactory;

impl ListEntryFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<ListEntry> {
        create!(ListEntry {
            list_version: ListVersion::factory(),
            provider_media_id: fake.unique().number(1..=999_999).to_string(),
            title: fake.sentence(),
            entry_hash: fake.alphanumeric(64),
            data: serde_json::json!({ "status": "watching" }),
        })
    }
}
