use laravel::console::{Console, command};
use laravel::str::Uuid;

use crate::actions::backups::{Requested, dispatch_due_backups, recover_all, request_backups};
use crate::models::Connection;
use crate::support::{ConnectionStatus, Trigger};

/// Queue backups; a queue worker performs them.
#[command("backup:run")]
pub async fn run_backups(
    /// Back up only the connection with this UUID.
    #[arg(long)]
    connection: Option<String>,
    /// Back up only the connections whose scheduled backup is due.
    #[arg(long)]
    due: bool,
    console: &mut Console,
) -> laravel::Result<u8> {
    match (due, connection) {
        (true, Some(_)) => {
            console.error("Choose either --due or --connection, not both.");

            Ok(1)
        }
        (true, None) => queue_due(console).await,
        (false, Some(uuid)) => queue_connection(&uuid, console).await,
        (false, None) => queue_all(console).await,
    }
}

/// Clean up after backups that were interrupted.
#[command("backup:recover")]
pub async fn recover_backups(console: &mut Console) -> laravel::Result<u8> {
    let recovered = recover_all().await?;
    let total = Connection::query().count().await? as usize;

    let (mut runs, mut files, mut archives, mut not_removed) = (0, 0, 0, 0);

    for (_, result) in &recovered {
        runs += result.failed_runs;
        files += result.temporary_files;
        archives += result.archives;
        not_removed += result.not_removed;
    }

    console.info(format!(
        "Failed {runs} interrupted run(s), removed {files} temporary file(s) and {archives} unindexed archive file(s)."
    ));

    if let skipped @ 1.. = total - recovered.len() {
        console.warn(format!("Skipped {skipped} with a backup running."));
    }

    if not_removed > 0 {
        console.error(format!(
            "Could not recover {not_removed}. The details are in the application log."
        ));

        return Ok(1);
    }

    Ok(0)
}

async fn queue_due(console: &mut Console) -> laravel::Result<u8> {
    match dispatch_due_backups().await? {
        0 => console.info("No due backups to queue."),
        queued => console.info(format!("Queued {queued} due backup(s).")),
    }

    Ok(0)
}

async fn queue_connection(uuid: &str, console: &mut Console) -> laravel::Result<u8> {
    let connection = match uuid.parse::<Uuid>() {
        Ok(uuid) => Connection::query().filter(Connection::uuid.eq(uuid)).first().await?,
        Err(_) => None,
    };

    let Some(connection) = connection else {
        console.error(format!("There is no connection with the UUID {uuid}."));

        return Ok(1);
    };

    match request_backups(&connection, Trigger::Manual, true).await? {
        Requested::Queued(_) => {
            console.info(format!("Queued a backup of {}.", connection.username));

            Ok(0)
        }
        Requested::NotConnected => {
            console.error(not_connected(&connection));

            Ok(1)
        }
        Requested::ChoosingLists => {
            console.error(format!(
                "{} cannot be backed up yet: choose which lists to back up in the web interface first.",
                connection.username
            ));

            Ok(1)
        }
        Requested::Refused(message) => {
            console.error(message);

            Ok(1)
        }
    }
}

async fn queue_all(console: &mut Console) -> laravel::Result<u8> {
    let connections = Connection::query()
        .filter(Connection::status.eq(ConnectionStatus::Connected))
        .order_by(Connection::id)
        .get()
        .await?;

    let (mut queued, mut skipped) = (0, 0);

    for connection in &connections {
        match request_backups(connection, Trigger::Manual, true).await? {
            Requested::Queued(_) => queued += 1,
            Requested::NotConnected | Requested::ChoosingLists | Requested::Refused(_) => skipped += 1,
        }
    }

    match queued {
        0 => console.info("No backups to queue."),
        queued => console.info(format!("Queued {queued} backup(s).")),
    }

    if skipped > 0 {
        console.warn(format!(
            "Skipped {skipped} account(s): backed up less than 24 hours ago, the last backup failed less than 5 minutes ago, or its lists are not chosen yet."
        ));
    }

    Ok(0)
}

fn not_connected(connection: &Connection) -> String {
    let reason = match connection.status {
        ConnectionStatus::ReauthorizationRequired => "waiting to be authorized again",
        _ => "the account is disconnected",
    };

    format!("{} cannot be backed up: {reason}.", connection.username)
}
