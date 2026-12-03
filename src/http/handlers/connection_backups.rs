use laravel::prelude::*;

use crate::actions::backups::{Requested, account_label, request_backups};
use crate::actions::connections::find_by_uuid;
use crate::support::{ToastKind, Trigger, flash_toast};

/// `POST /connections/{connection}/backups`: a person asks for a backup, so the manual limit applies.
pub async fn store(Params(id): Params<String>) -> laravel::Result<Redirect> {
    let Some(connection) = find_by_uuid(&id).await? else {
        flash_toast(ToastKind::Danger, "That connection no longer exists.")?;

        return Ok(Redirect::back());
    };

    let account = account_label(&connection);

    match request_backups(&connection, Trigger::Manual, true).await? {
        Requested::Queued(0) => flash_toast(ToastKind::Warning, format!("{account} has no list to back up."))?,
        Requested::Queued(_) => flash_toast(ToastKind::Success, format!("Backup of {account} queued."))?,
        Requested::NotConnected => flash_toast(
            ToastKind::Warning,
            format!("{account} is not connected, so it cannot be backed up. Reconnect it first."),
        )?,
        Requested::ChoosingLists => {
            flash_toast(
                ToastKind::Warning,
                format!("Choose which lists to back up for {account} first."),
            )?;

            return Ok(Redirect::to("/connections"));
        }
        Requested::Refused(message) => flash_toast(ToastKind::Warning, message)?,
    }

    Ok(Redirect::back())
}
