use laravel::auth::Auth;
use laravel::prelude::*;

use crate::models::User;

/// Only routed while accounts are enabled; without them `/` redirects straight to the dashboard.
pub async fn show(auth: Auth<User>) -> laravel::Result<Redirect> {
    Ok(Redirect::to(if auth.check().await? { "/dashboard" } else { "/login" }))
}
