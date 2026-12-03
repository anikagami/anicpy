use laravel::http::{Next, Request, Response, middleware};

use crate::models::User;

/// Registration closes for good once the administrator exists.
#[middleware]
pub async fn registration_is_open(request: Request, next: Next) -> laravel::Result<Response> {
    laravel::abort_if(!User::registration_open().await?, 404)?;

    Ok(next.run(request).await)
}
