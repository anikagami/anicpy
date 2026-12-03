use laravel::str::{Uuid, uuid};
use laravel::time::{Dates, Timestamp};

use super::ArchiveError;
use crate::support::MediaType;

/// Where one snapshot lives on the `backups` disk:
/// `{provider}/{connection uuid}[/manga]/{YYYY}/{MM}/{YYYYMMDD}T{HHMMSS}Z-v{NNNN}.json.gz`, with writes staged
/// in `tmp/` beside it so the final rename stays on one filesystem.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ArchiveLocation {
    directory: String,
    path: String,
}

impl ArchiveLocation {
    pub fn new(
        provider: &str,
        connection: &Uuid,
        media_type: MediaType,
        created_at: Timestamp,
        version_number: u32,
    ) -> Result<Self, ArchiveError> {
        if !is_provider_segment(provider) {
            return Err(ArchiveError::InvalidProvider);
        }

        let mut directory = format!("{provider}/{connection}");

        if let Some(subdirectory) = media_type.archive_directory() {
            directory = format!("{directory}/{subdirectory}");
        }

        // Dates are UTC (a Timestamp formats in UTC), and names sort in creation order.
        let name = created_at.format("%Y/%m/%Y%m%dT%H%M%SZ");
        let path = format!("{directory}/{name}-v{version_number:04}.json.gz");

        Ok(Self { directory, path })
    }

    /// Everything stored for one connection, both lists included: `{provider}/{uuid}`.
    pub fn connection_directory(provider: &str, connection: &Uuid) -> Result<String, ArchiveError> {
        if !is_provider_segment(provider) {
            return Err(ArchiveError::InvalidProvider);
        }

        Ok(format!("{provider}/{connection}"))
    }

    /// The directory that holds one list's `tmp/` and date folders, without building a file's location.
    pub fn list_directory(provider: &str, connection: &Uuid, media_type: MediaType) -> Result<String, ArchiveError> {
        // Any real time will do: only the directory is wanted.
        Ok(Self::new(provider, connection, media_type, Timestamp::UNIX_EPOCH, 1)?.directory)
    }

    /// The path relative to the disk root, as `snapshots.path` stores it.
    pub fn path(&self) -> &str {
        &self.path
    }

    /// The media type's directory of the connection, which holds `tmp/` and the date folders.
    pub fn directory(&self) -> &str {
        &self.directory
    }

    pub fn temporary_path(&self) -> String {
        format!("{}/tmp/{}.part", self.directory, uuid())
    }
}

/// `^[a-z0-9][a-z0-9_-]*$`
fn is_provider_segment(provider: &str) -> bool {
    let mut characters = provider.chars();

    characters
        .next()
        .is_some_and(|first| first.is_ascii_lowercase() || first.is_ascii_digit())
        && characters.all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_' || c == '-')
}
