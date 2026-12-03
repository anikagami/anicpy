use laravel::prelude::*;
use laravel::validation::invalid;

use crate::actions::connection_settings::{self, SettingsError};
use crate::actions::connections::find_by_uuid;
use crate::support::{MediaType, ToastKind, flash_toast};

#[laravel::input]
#[validate(anyone)]
pub struct Update {
    #[serde(default)]
    lists: Vec<MediaType>,
}

/// `PUT /connections/{connection}/lists`: which lists a newly paired account backs up. Queues their first backup.
pub async fn update(Params(id): Params<String>, Valid(form): Valid<Update>) -> laravel::Result<Redirect> {
    let Some(connection) = find_by_uuid(&id).await? else {
        flash_toast(ToastKind::Danger, "That connection no longer exists.")?;

        return Ok(Redirect::to("/connections"));
    };

    match connection_settings::choose_lists(&connection, &form.lists).await {
        Ok(()) => flash_toast(
            ToastKind::Success,
            format!("Backing up {}. The first backup is on its way.", connection.username),
        )?,
        Err(SettingsError::NoList) => invalid!(lists => "Choose at least one list to back up."),
        Err(SettingsError::TimeTooClose(message)) => invalid!(lists => message),
        Err(SettingsError::Internal(error)) => return Err(error),
    }

    Ok(Redirect::back())
}
