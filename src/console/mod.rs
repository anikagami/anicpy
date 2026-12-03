mod accounts;
mod backups;

use laravel::schedule::{self, Schedule};
use laravel::time::ToSpan;

use crate::actions::backups::{dispatch_due_backups, recover_all};
use crate::actions::pairing::prune_device_authorizations;
use crate::actions::sync_history::prune_history;
use crate::services::scheduling::SchedulerHeartbeat;

/// Due tasks run concurrently, so none of these rely on another having run first. The heartbeat is a task of
/// its own so it still beats when a later task is slow or fails.
#[schedule::tasks]
fn schedule(schedule: &mut Schedule) {
    schedule
        .call(scheduler_heartbeat)
        .name("scheduler-heartbeat")
        .every_minute();
    schedule
        .call(dispatch_due)
        .name("dispatch-due-backups")
        .every_minute()
        .without_overlapping_for(5.minutes());
    schedule
        .call(recover_interrupted_backups)
        .name("recover-interrupted-backups")
        .hourly()
        .without_overlapping_for(30.minutes());
    schedule
        .call(prune_sync_history)
        .name("prune-sync-history")
        .weekly()
        .without_overlapping_for(30.minutes());
}

pub async fn scheduler_heartbeat() -> laravel::Result<()> {
    SchedulerHeartbeat::beat().await
}

pub async fn dispatch_due() -> laravel::Result<()> {
    let queued = dispatch_due_backups().await?;

    if queued > 0 {
        tracing::info!(queued, "Queued scheduled backups");
    }

    Ok(())
}

/// Also drops device sessions that finished more than a day ago.
pub async fn recover_interrupted_backups() -> laravel::Result<()> {
    for (connection, recovered) in recover_all().await? {
        if recovered.failed_runs + recovered.archives as u64 + recovered.temporary_files as u64 > 0 {
            tracing::info!(connection = %connection.uuid, ?recovered, "Recovered an interrupted backup");
        }
    }

    prune_device_authorizations().await?;

    Ok(())
}

pub async fn prune_sync_history() -> laravel::Result<()> {
    let pruned = prune_history().await?;

    if pruned > 0 {
        tracing::info!(pruned, "Pruned old synchronization history");
    }

    Ok(())
}
