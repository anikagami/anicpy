use laravel::inertia;
use laravel::prelude::*;
use laravel::session::Session;

use crate::actions::pairing::{self, AuthorizationState};
use crate::support::Provider;

/// What the provider appended to the address it sent the browser back to.
#[laravel::query]
pub struct Return {
    state: Option<String>,
    code: Option<String>,
    error: Option<String>,
}

/// `GET /oauth/{provider}/callback`: the provider's answer, which always ends back on the connections page.
pub async fn show(
    Params(identifier): Params<String>,
    session: Session,
    Query(returned): Query<Return>,
) -> laravel::Result<Redirect> {
    let provider = Provider::from_identifier(&identifier)
        .filter(|provider| *provider != Provider::Anica)
        .ok_or_else(|| laravel::abort_with(404, "No such provider."))?;

    let outcome = pairing::complete(
        &session,
        provider,
        returned.state.as_deref().unwrap_or_default(),
        returned.code.as_deref(),
        returned.error.as_deref(),
    )
    .await;

    let key = match outcome.state {
        AuthorizationState::Completed => "pairingNotice",
        AuthorizationState::Denied | AuthorizationState::Failed => "pairingError",
    };

    inertia::flash(key, outcome.message)?;

    Ok(Redirect::to("/connections"))
}
