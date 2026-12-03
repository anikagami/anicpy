use laravel::console::{Console, command};
use laravel::hash::Password;
use laravel::model::update;
use laravel::validation::{Validate, ValidationError};

use crate::actions::administrator;
use crate::models::User;

#[derive(Validate)]
struct NewAdministrator {
    #[validate(required, max_length(255))]
    name: String,
    #[validate(required, email, max_length(255), unique(User::email))]
    email: String,
    #[validate(required, password, confirmed)]
    password: Password,
    password_confirmation: Password,
}

#[derive(Validate)]
struct NewPassword {
    #[validate(required, password, confirmed)]
    password: Password,
    password_confirmation: Password,
}

/// Create the administrator without the registration page.
#[command("admin:provision")]
pub async fn provision_administrator(
    /// The administrator's name.
    #[arg(long)]
    name: Option<String>,
    /// The administrator's email address.
    #[arg(long)]
    email: Option<String>,
    console: &mut Console,
) -> laravel::Result<u8> {
    if !User::registration_open().await? {
        console.error("An administrator already exists, so no further account can be created.");

        return Ok(1);
    }

    let name = match name {
        Some(name) => name,
        None => console.ask("Name").await?,
    };
    let email = match email {
        Some(email) => email,
        None => console.ask("Email address").await?,
    };
    let password = console.password("Password").await?;
    let password_confirmation = console.password("Confirm password").await?;

    let administrator = NewAdministrator {
        name: name.trim().to_owned(),
        email: email.trim().to_lowercase(),
        password: password.into(),
        password_confirmation: password_confirmation.into(),
    };

    if !passes(&administrator, console).await? {
        return Ok(1);
    }

    let user = administrator::register(&administrator.name, &administrator.email, &administrator.password).await?;

    console.success(format!("Administrator [{}] created. You can now log in.", user.email));

    Ok(0)
}

/// Set a new password for the administrator.
#[command("password:reset")]
pub async fn reset_password(
    /// The email address of the account.
    #[arg(long)]
    email: Option<String>,
    console: &mut Console,
) -> laravel::Result<u8> {
    let Some(mut user) = choose_account(email, console).await? else {
        return Ok(1);
    };

    console.info(format!("Setting a new password for {} <{}>.", user.name, user.email));

    let password = console.password("New password").await?;
    let password_confirmation = console.password("Confirm new password").await?;

    let new_password = NewPassword {
        password: password.into(),
        password_confirmation: password_confirmation.into(),
    };

    if !passes(&new_password, console).await? {
        return Ok(1);
    }

    update!(user {
        password: &new_password.password
    })
    .await?;

    console.success("The password was changed. You can now log in with it.");

    Ok(0)
}

async fn choose_account(email: Option<String>, console: &mut Console) -> laravel::Result<Option<User>> {
    let accounts = User::query().order_by(User::id).get().await?;

    if accounts.is_empty() {
        console.error("There is no account yet. Create the administrator in the browser, or with admin:provision.");

        return Ok(None);
    }

    let email = match email {
        Some(email) => email,
        None if accounts.len() == 1 => return Ok(accounts.into_iter().next()),
        None => console.ask("Email address").await?,
    };
    let email = email.trim().to_lowercase();

    let account = accounts.into_iter().find(|account| account.email == email);

    if account.is_none() {
        console.error(format!("No account has the email address [{email}]."));
    }

    Ok(account)
}

/// Prints each failed rule as an error line; `false` when any rule failed.
async fn passes(input: &(impl Validate + Sync), console: &mut Console) -> laravel::Result<bool> {
    match input.validate().await {
        Ok(()) => Ok(true),
        Err(ValidationError::Invalid(invalid)) => {
            for message in invalid.errors().values().flatten() {
                console.error(message);
            }

            Ok(false)
        }
        Err(ValidationError::Failed(error)) => Err(error),
    }
}
