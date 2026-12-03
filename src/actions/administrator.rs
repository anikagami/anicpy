use laravel::hash::Password;
use laravel::model::create;

use crate::models::User;
use crate::support::write_transaction;

/// Create the one administrator. Callers only look beforehand, so the check is repeated inside the transaction
/// that creates the user: the loser of a race gets a 404.
pub async fn register(name: &str, email: &str, password: &Password) -> laravel::Result<User> {
    write_transaction(async |_| {
        if !User::registration_open().await? {
            return Err(laravel::abort_with(
                404,
                "An administrator already exists, so no further account can be created.",
            ));
        }

        create!(User {
            name: name,
            email: email,
            password: password
        })
        .await
    })
    .await
}
