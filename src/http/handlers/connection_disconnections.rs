use laravel::inertia;
use laravel::prelude::*;

use crate::actions::connections::{disconnect, find_by_uuid};
use crate::services::providers::display_name;
use crate::support::{ToastKind, flash_toast};

/// `POST /connections/{connection}/disconnection`: stop using the account, keeping what was backed up.
pub async fn store(Params(id): Params<String>) -> laravel::Result<Redirect> {
    let Some(connection) = find_by_uuid(&id).await? else {
        flash_toast(ToastKind::Danger, "That connection no longer exists.")?;

        return Ok(Redirect::to("/connections"));
    };

    disconnect(connection.id).await?;

    inertia::flash(
        "pairingNotice",
        format!(
            "Disconnected the {} account {}. Its backups were kept.",
            display_name(&connection.provider),
            connection.username
        ),
    )?;

    Ok(Redirect::to("/connections"))
}
