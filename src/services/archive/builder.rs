use std::sync::Arc;

use laravel::time::{Dates, Timestamp};
use serde_json::{Map, Value};

use super::gzip;
use crate::constants::SNAPSHOT_SCHEMA_VERSION;
use crate::services::canonical::CanonicalList;
use crate::services::canonical::json::snapshot_form;
use crate::support::{ChangeSummary, MediaType, sha256_hex};

/// What a snapshot document says besides the list itself.
#[derive(Clone, Debug)]
pub struct ArchiveSource {
    pub list: Arc<CanonicalList>,
    pub account_id: String,
    pub username: String,
    pub version_number: u32,
    pub created_at: Timestamp,
    pub change_summary: ChangeSummary,
}

/// A snapshot as it will be stored: gzip bytes plus the checksum and size the index row records.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct BuiltArchive {
    pub bytes: Vec<u8>,
    pub checksum: String,
    pub size_bytes: u64,
    pub content_hash: String,
    pub entry_count: u32,
}

impl ArchiveSource {
    /// Serializes and compresses on the blocking pool; a large list takes long enough to stall the runtime.
    pub async fn build(self) -> laravel::Result<BuiltArchive> {
        Ok(laravel::task::spawn_blocking(move || self.build_blocking()).await?)
    }

    pub fn build_blocking(&self) -> BuiltArchive {
        let compressed = gzip::compress(self.document().as_bytes());

        BuiltArchive {
            checksum: sha256_hex(&compressed),
            size_bytes: compressed.len() as u64,
            bytes: compressed,
            content_hash: self.list.content_hash.clone(),
            entry_count: self.list.entries.len() as u32,
        }
    }

    /// The pretty-printed document. It holds the account's list and username but never a credential, a client
    /// secret or an application setting, so an archive can be shared.
    pub fn document(&self) -> String {
        let list = &self.list;
        let media_type = list.format.media_type();

        let mut document = Map::new();
        document.insert("schema_version".into(), SNAPSHOT_SCHEMA_VERSION.into());
        document.insert("provider".into(), list.format.provider().identifier().into());
        document.insert("media_type".into(), media_type_name(media_type).into());
        document.insert("account_id".into(), self.account_id.clone().into());
        document.insert("username".into(), self.username.clone().into());
        document.insert("backup_version".into(), self.version_number.into());
        document.insert("created_at".into(), self.created_at.format("%Y-%m-%dT%H:%M:%SZ").into());
        document.insert("content_hash".into(), list.content_hash.clone().into());
        document.insert("hash_format_version".into(), list.hash_format_version.into());
        document.insert("entry_count".into(), list.entries.len().into());
        document.insert(
            "change_summary".into(),
            serde_json::json!({
                "added": self.change_summary.added,
                "removed": self.change_summary.removed,
                "updated": self.change_summary.updated,
            }),
        );
        document.insert(
            media_type.list_key().into(),
            Value::Array(
                list.entries
                    .iter()
                    .map(|entry| entry.export(media_type.id_key()))
                    .collect(),
            ),
        );

        snapshot_form(&Value::Object(document))
    }
}

fn media_type_name(media_type: MediaType) -> &'static str {
    match media_type {
        MediaType::Anime => "anime",
        MediaType::Manga => "manga",
    }
}
