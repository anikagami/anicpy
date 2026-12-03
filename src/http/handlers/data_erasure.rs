use laravel::prelude::*;

use crate::actions::connections::Removal;
use crate::actions::eraser::{EraseError, erase_all};
use crate::config::anicpy::Anicpy;
use crate::support::{ToastKind, flash_toast};

/// `DELETE /settings/data`: start over. Only an installation without accounts has this; with accounts the
/// equivalent is deleting the account, which asks for the password.
pub async fn destroy() -> laravel::Result<Redirect> {
    laravel::abort_if(laravel::config().section::<Anicpy>().accounts_enabled, 403)?;

    match erase_all().await {
        Ok(Removal::Removed) => flash_toast(ToastKind::Success, "All data was deleted.")?,
        Ok(Removal::FilesRemain) => flash_toast(
            ToastKind::Warning,
            "All data was deleted, but some files could not be deleted from the backups storage.",
        )?,
        Err(EraseError::InProgress(account)) => flash_toast(
            ToastKind::Danger,
            format!("A backup of {account} is running, so nothing more was deleted. Try again when it has finished."),
        )?,
        Err(EraseError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::back())
}
