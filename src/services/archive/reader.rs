use laravel::storage::{self, Bytes, Disk, NotFound, TooLarge};
use serde_json::Value;

use super::writer::failed;
use super::{ArchiveError, gzip};
use crate::constants::SNAPSHOT_SCHEMA_VERSION;
use crate::support::{MediaType, sha256_hex};

/// Hands out snapshot bytes only after they match the size and checksum the index row recorded.
#[derive(Clone, Debug)]
pub struct ArchiveReader {
    disk: Disk,
}

impl ArchiveReader {
    pub fn backups() -> laravel::Result<Self> {
        Ok(Self {
            disk: storage::disk("backups")?,
        })
    }

    /// The stored gzip bytes, as for the `.json.gz` download.
    pub async fn read(&self, path: &str, size_bytes: u64, checksum: &str) -> Result<Bytes, ArchiveError> {
        let bytes = match self.disk.get_with_limit(path, size_bytes + 1).await {
            Ok(bytes) => bytes,
            Err(error) if error.is::<NotFound>() => return Err(ArchiveError::Missing),
            Err(error) if error.is::<TooLarge>() => return Err(ArchiveError::ChecksumMismatch),
            Err(error) => return Err(failed(ArchiveError::Unreadable, &error)),
        };

        let expected = checksum.to_owned();
        let intact = bytes.len() as u64 == size_bytes && {
            let bytes = bytes.clone();
            laravel::task::spawn_blocking(move || sha256_hex(&bytes) == expected)
                .await
                .unwrap_or(false)
        };

        intact.then_some(bytes).ok_or(ArchiveError::ChecksumMismatch)
    }

    /// The document text inside the archive, as for the `.json` download.
    pub async fn read_json(&self, path: &str, size_bytes: u64, checksum: &str) -> Result<Vec<u8>, ArchiveError> {
        let bytes = self.read(path, size_bytes, checksum).await?;

        laravel::task::spawn_blocking(move || gzip::decompress(&bytes))
            .await
            .ok()
            .flatten()
            .ok_or(ArchiveError::NotDecompressible)
    }

    /// The decoded document of a snapshot of `media_type`, checked to be schema version 3 with its list key.
    pub async fn read_document(
        &self,
        path: &str,
        size_bytes: u64,
        checksum: &str,
        media_type: MediaType,
    ) -> Result<Value, ArchiveError> {
        let json = self.read_json(path, size_bytes, checksum).await?;

        laravel::task::spawn_blocking(move || decode(&json, media_type))
            .await
            .unwrap_or(Err(ArchiveError::NotAList))
    }
}

fn decode(json: &[u8], media_type: MediaType) -> Result<Value, ArchiveError> {
    let document: Value = serde_json::from_slice(json).map_err(|_| ArchiveError::NotAList)?;

    let supported = document.get("schema_version").and_then(Value::as_u64) == Some(u64::from(SNAPSHOT_SCHEMA_VERSION))
        && document.get(media_type.list_key()).is_some_and(Value::is_array);

    supported.then_some(document).ok_or(ArchiveError::Unsupported)
}
