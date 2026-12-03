use laravel::auth::Auth;
use laravel::hash::Password;
use laravel::inertia::{self, Inertia, Page, props};
use laravel::model::update;
use laravel::prelude::*;
use laravel::validation::invalid;

use crate::actions::connections::Removal;
use crate::actions::eraser::{EraseError, Totals, erase_all};
use crate::models::User;
use crate::support::{ToastKind, flash_toast};

#[laravel::input]
#[validate(authenticated)]
pub struct UpdateProfile {
    #[validate(required, max_length(255))]
    name: String,
    #[transform(lowercase)]
    #[validate(required, email, max_length(255), unique(User::email, ignore = user))]
    email: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct DeleteAccount {
    #[validate(required, current_password)]
    password: Password,
}

pub async fn edit() -> laravel::Result<Page> {
    Ok(inertia::render(
        "Settings/Profile",
        props! { erasure => Totals::load().await? },
    ))
}

pub async fn update(auth: Auth<User>, Valid(form): Valid<UpdateProfile>) -> laravel::Result<Redirect> {
    let mut user = auth
        .user()
        .await?
        .ok_or_else(|| laravel::abort_with(401, "Not signed in."))?;

    update!(user {
        name: form.name,
        email: form.email
    })
    .await?;

    flash_toast(ToastKind::Success, "Profile updated.")?;

    Ok(Redirect::back())
}

/// Deletes the login and, first, everything the installation holds: afterwards registration opens again on an
/// empty installation, so nothing of the previous administrator's (client secrets included) is left for whoever
/// registers next. A backup that is running stops it before anything about the login changes.
pub async fn destroy(
    auth: Auth<User>,
    inertia: Inertia,
    Valid(_form): Valid<DeleteAccount>,
) -> laravel::Result<Redirect> {
    let user = auth
        .user()
        .await?
        .ok_or_else(|| laravel::abort_with(401, "Not signed in."))?;

    let removal = match erase_all().await {
        Ok(removal) => removal,
        Err(EraseError::InProgress(account)) => invalid!(
            erase => format!("A backup of {account} is running, so nothing more was deleted and your login is kept. Try again when it has finished.")
        ),
        Err(EraseError::Internal(error)) => return Err(error),
    };

    auth.logout().await?;
    inertia.clear_history();
    user.delete().await?;

    if removal == Removal::FilesRemain {
        flash_toast(
            ToastKind::Warning,
            "Your account was deleted, but some files could not be deleted from the backups storage.",
        )?;
    }

    Ok(Redirect::to("/"))
}
