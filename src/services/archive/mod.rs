//! Snapshot archives: one gzip-compressed JSON document per list version on the private `backups` disk.
//! Spec: `docu/data/snapshot-format.md` and `docu/data/storage.md`.

mod builder;
mod error;
pub mod gzip;
mod location;
mod reader;
mod writer;

pub use builder::{ArchiveSource, BuiltArchive};
pub use error::ArchiveError;
pub use location::ArchiveLocation;
pub use reader::ArchiveReader;
pub use writer::ArchiveWriter;
