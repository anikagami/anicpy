/// Why an archive could not be written or read. The messages are fixed and safe to show: they end up in
/// `backup_runs.error` and in download responses, so they never hold paths or system error text (the cause
/// is logged where it happens).
#[derive(Clone, Copy, Debug, PartialEq, Eq, thiserror::Error)]
pub enum ArchiveError {
    #[error("The provider cannot be used to name an archive directory.")]
    InvalidProvider,
    #[error("An archive file already exists at this path and is never overwritten.")]
    AlreadyExists,
    #[error("The stored snapshot does not match what was written, so it was discarded.")]
    NotWrittenIntact,
    #[error("The snapshot could not be moved into place.")]
    NotMovedIntoPlace,
    #[error("The snapshot could not be written.")]
    NotWritten,
    #[error("The snapshot file is missing from the archive.")]
    Missing,
    #[error("The snapshot file could not be read.")]
    Unreadable,
    #[error("The snapshot file does not match its recorded checksum, so it was not used.")]
    ChecksumMismatch,
    #[error("The snapshot file could not be decompressed.")]
    NotDecompressible,
    #[error("The snapshot file is not a snapshot this version of the application understands.")]
    Unsupported,
    #[error("The snapshot file could not be read as a list.")]
    NotAList,
}

impl ArchiveError {
    /// A download of a missing file is a 404; every other failure means the file exists but is unusable (500).
    pub const fn is_missing(self) -> bool {
        matches!(self, Self::Missing)
    }
}
