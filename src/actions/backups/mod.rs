//! The backup engine: asking for backups, running one, promoting its result, and cleaning up after one that
//! died. Spec: `docu/functionality/backup-lifecycle.md` and `docu/functionality/recovery-and-concurrency.md`.

mod due;
mod failure;
mod health;
mod limit;
mod promotion;
mod recovery;
mod service;

pub use due::dispatch_due_backups;
pub use failure::BackupFailure;
pub use health::{ConnectionHealth, HealthColor, connection_health, derive_health, latest_runs};
pub use limit::{ManualLimit, Requested, account_label, enabled_lists, manual_limit, request_backups};
pub use promotion::{Promotion, promote};
pub use recovery::{Recovered, recover, recover_all, recover_while_locked};
pub use service::{BackupError, run_backup};
