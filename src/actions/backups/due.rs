use laravel::model::update;

use super::{Requested, request_backups};
use crate::models::Connection;
use crate::services::scheduling::SchedulePlan;
use crate::support::{BackupSchedule, ConnectionStatus, Trigger, write_transaction};

/// Queues a backup of every enabled list of each account whose scheduled time has come, and returns how many
/// accounts that was. Run every minute, possibly by several processes at once: moving `next_backup_at` on to
/// the following occurrence is the claim, so an occurrence is queued exactly once. A missed occurrence is
/// never made up.
pub async fn dispatch_due_backups() -> laravel::Result<usize> {
    let now = laravel::now().timestamp();
    let due = Connection::query()
        .filter(Connection::status.eq(ConnectionStatus::Connected))
        .filter(Connection::schedule.ne(BackupSchedule::Manual))
        .filter(Connection::next_backup_at.le(now))
        .order_by(Connection::id)
        .get()
        .await?;

    let mut queued = 0;

    for connection in due {
        let Some(claimed) = connection.next_backup_at else {
            continue;
        };
        let Some(next) = SchedulePlan::of(&connection)
            .await?
            .and_then(|plan| plan.following(claimed, now))
        else {
            continue;
        };

        match claim_and_queue(&connection, claimed, next).await {
            Ok(true) => queued += 1,
            Ok(false) => {}
            Err(error) => {
                tracing::error!(connection = %connection.uuid, %error, "Queueing a scheduled backup failed");
                restore_claim(&connection, claimed, next).await?;
            }
        }
    }

    Ok(queued)
}

/// The claim and the jobs commit together: the framework pushes jobs when the transaction commits and drops
/// them if it rolls back. `false` means another tick got there first.
async fn claim_and_queue(
    connection: &Connection,
    claimed: laravel::time::Timestamp,
    next: laravel::time::Timestamp,
) -> laravel::Result<bool> {
    write_transaction(async |_| {
        let claims = update!(Connection::query()
            .filter(Connection::id.eq(connection.id))
            .filter(Connection::status.eq(ConnectionStatus::Connected))
            .filter(Connection::next_backup_at.eq(claimed)) {
            next_backup_at: next,
        })
        .await?;

        if claims != 1 {
            return Ok(false);
        }

        let requested = request_backups(connection, Trigger::Scheduled, false).await?;

        Ok(matches!(requested, Requested::Queued(_)))
    })
    .await
}

/// The transaction committed but pushing its jobs failed: give the occurrence back so the next tick retries,
/// unless something moved it meanwhile.
async fn restore_claim(
    connection: &Connection,
    claimed: laravel::time::Timestamp,
    next: laravel::time::Timestamp,
) -> laravel::Result<()> {
    update!(Connection::query()
        .filter(Connection::id.eq(connection.id))
        .filter(Connection::next_backup_at.eq(next)) {
        next_backup_at: claimed,
    })
    .await?;

    Ok(())
}
