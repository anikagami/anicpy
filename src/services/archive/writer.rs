use std::fs;
use std::os::unix::fs::PermissionsExt;
use std::path::PathBuf;

use laravel::config::filesystems::DiskConfig;
use laravel::storage::{self, Disk};
use laravel::stream::TryStreamExt;

use super::{ArchiveError, ArchiveLocation, BuiltArchive};
use crate::support::sha256_hex;

const PRIVATE_DIRECTORY: u32 = 0o700;

/// Stores snapshot files on the `backups` disk so that a file at a final path is always complete, exactly the
/// bytes meant, and never replaces another file. Callers serialize writers per connection with the backup lock.
#[derive(Clone, Debug)]
pub struct ArchiveWriter {
    disk: Disk,
    /// The real directory behind the disk, when there is one, so directories can be made owner-only.
    root: Option<PathBuf>,
}

impl ArchiveWriter {
    pub fn backups() -> laravel::Result<Self> {
        let root = match laravel::config().filesystems.disks.get("backups") {
            Some(DiskConfig::Local(disk)) => Some(disk.root.clone()),
            _ => None,
        };

        Ok(Self {
            disk: storage::disk("backups")?,
            root,
        })
    }

    /// Writes `archive` to `location`. Any failure leaves the final path untouched and removes the staged file.
    pub async fn write(&self, location: &ArchiveLocation, archive: &BuiltArchive) -> Result<(), ArchiveError> {
        // An existing archive may be the only copy of a version, whatever it holds.
        if self.exists(location.path()).await? {
            return Err(ArchiveError::AlreadyExists);
        }

        let staged = location.temporary_path();
        let result = self.stage_and_move(location, archive, &staged).await;

        if let Err(error) = self.disk.delete(&staged).await {
            tracing::warn!(%error, "Could not remove a staged snapshot file");
        }

        result
    }

    async fn stage_and_move(
        &self,
        location: &ArchiveLocation,
        archive: &BuiltArchive,
        staged: &str,
    ) -> Result<(), ArchiveError> {
        self.disk
            .put(staged, archive.bytes.as_slice())
            .await
            .map_err(|error| failed(ArchiveError::NotWritten, &error))?;
        self.make_private(staged).await;

        self.verify(staged, archive).await?;

        // The path was free at the start, but the staging took time.
        if self.exists(location.path()).await? {
            return Err(ArchiveError::AlreadyExists);
        }

        if let Some((parent, _)) = location.path().rsplit_once('/') {
            self.disk
                .make_directory(parent)
                .await
                .map_err(|error| failed(ArchiveError::NotMovedIntoPlace, &error))?;
        }

        self.disk
            .move_to(staged, location.path())
            .await
            .map_err(|error| failed(ArchiveError::NotMovedIntoPlace, &error))?;
        self.make_private(location.path()).await;

        Ok(())
    }

    /// Reads the staged file back: what is on disk must be exactly what was meant to be written.
    async fn verify(&self, staged: &str, archive: &BuiltArchive) -> Result<(), ArchiveError> {
        let stored = self
            .disk
            .get_with_limit(staged, archive.size_bytes + 1)
            .await
            .map_err(|error| failed(ArchiveError::NotWritten, &error))?;

        let expected = archive.checksum.clone();
        let matches = stored.len() as u64 == archive.size_bytes
            && laravel::task::spawn_blocking(move || sha256_hex(&stored) == expected)
                .await
                .unwrap_or(false);

        matches.then_some(()).ok_or(ArchiveError::NotWrittenIntact)
    }

    /// Whether a file is at `path`, as the promotion checks before it indexes one.
    pub async fn contains(&self, path: &str) -> Result<bool, ArchiveError> {
        self.exists(path).await
    }

    /// Every file under `directory`, as paths relative to the disk root.
    pub async fn files_under(&self, directory: &str) -> Result<Vec<String>, ArchiveError> {
        self.disk
            .all_files(directory)
            .try_collect()
            .await
            .map_err(|error| failed(ArchiveError::Unreadable, &error))
    }

    /// Removes a file. A failure is logged and reported as `false`, so a caller can go on and say what remains.
    pub async fn discard(&self, path: &str) -> bool {
        match self.disk.delete(path).await {
            Ok(()) => true,
            Err(error) => {
                tracing::warn!(%error, "Could not remove an archive file");

                false
            }
        }
    }

    /// Removes a directory and everything in it. A failure is logged and reported as `false`.
    pub async fn discard_directory(&self, directory: &str) -> bool {
        match self.disk.delete_directory(directory).await {
            Ok(()) => true,
            Err(error) => {
                tracing::warn!(%error, "Could not remove an archive directory");

                false
            }
        }
    }

    /// Removes every top-level directory of the disk, leftovers of earlier failed deletions included. Reports
    /// whether all of them went.
    pub async fn discard_everything(&self) -> bool {
        let directories: Result<Vec<String>, _> = self.disk.directories("").try_collect().await;

        let Ok(directories) = directories else {
            tracing::warn!("Could not list the archive directories");

            return false;
        };

        let mut all = true;

        for directory in directories {
            all &= self.discard_directory(&directory).await;
        }

        all
    }

    async fn exists(&self, path: &str) -> Result<bool, ArchiveError> {
        self.disk
            .exists(path)
            .await
            .map_err(|error| failed(ArchiveError::NotWritten, &error))
    }

    /// The framework makes files owner-only but creates directories with the process umask, so every directory
    /// from the disk root down to `path` is set to `0700`. Best effort: it only touches directories that exist.
    async fn make_private(&self, path: &str) {
        let Some(root) = self.root.clone() else {
            return;
        };

        let mut directories = vec![root.clone()];
        let mut current = root;

        for segment in path.split('/').filter(|segment| !segment.is_empty()).map(str::to_owned) {
            current = current.join(segment);
            directories.push(current.clone());
        }

        let outcome = laravel::task::spawn_blocking(move || {
            for directory in directories {
                let Ok(metadata) = fs::metadata(&directory) else {
                    continue;
                };

                if metadata.is_dir() && metadata.permissions().mode() & 0o777 != PRIVATE_DIRECTORY {
                    fs::set_permissions(&directory, fs::Permissions::from_mode(PRIVATE_DIRECTORY))?;
                }
            }

            Ok::<(), std::io::Error>(())
        })
        .await;

        if let Ok(Err(error)) = outcome {
            tracing::warn!(%error, "Could not restrict an archive directory");
        }
    }
}

pub(super) fn failed(error: ArchiveError, cause: &laravel::Error) -> ArchiveError {
    tracing::warn!(%cause, "{error}");

    error
}
