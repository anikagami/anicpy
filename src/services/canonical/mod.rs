//! Change detection: the canonical form of a list, its hashes, and the planner that decides whether a
//! fetched list is a new version. Spec: `docu/functionality/change-detection.md`.

mod compare;
mod entry;
mod format;
mod hash;
pub mod json;
mod list;
mod planner;
pub mod value;

pub use compare::{FieldChange, ListChanges, UpdatedEntry, compare};
pub use entry::{CanonicalEntry, CanonicalError, DetailLabels, ListField, MediaEntry};
pub use format::{EntryFormat, TitlePaths};
pub use hash::{entry_hash, list_hash};
pub use list::CanonicalList;
pub use planner::{BackupPlan, Decision, plan_backup};
