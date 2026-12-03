use crate::models::{BackupRun, Connection};

/// An account was paired for the first time or reconnected. Dispatched once the saving transaction commits.
#[derive(Clone, Debug, laravel::event::Event)]
pub struct ConnectionPaired {
    pub connection: Connection,
    pub reconnected: bool,
}

/// A backup run ended, successfully or not. Dispatched after the connection's lock is released.
#[derive(Clone, Debug, laravel::event::Event)]
pub struct BackupFinished {
    pub connection: Connection,
    pub run: BackupRun,
}
