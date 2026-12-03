use laravel::inertia;
use laravel::prelude::*;
use laravel::session::Session;
use laravel::validation::invalid;

use crate::actions::pairing::{AuthorizationState, abandon, complete_pasted};

#[laravel::input]
#[validate(anyone)]
pub struct Paste {
    #[validate(required, label = "address")]
    address: String,
}

/// `POST /connections/pending-pairing`: finish a pairing from the address the browser landed on, when the
/// provider's redirect could not reach this application.
pub async fn store(session: Session, Valid(form): Valid<Paste>) -> laravel::Result<Redirect> {
    let Some(outcome) = complete_pasted(&session, &form.address).await else {
        invalid!(address => "That is not the address the provider sent you back to. After approving, copy the whole address from the browser and paste it again.");
    };

    let key = match outcome.state {
        AuthorizationState::Completed => "pairingNotice",
        AuthorizationState::Denied | AuthorizationState::Failed => "pairingError",
    };

    inertia::flash(key, outcome.message)?;

    Ok(Redirect::to("/connections"))
}

/// `DELETE /connections/pending-pairing`
pub async fn destroy(session: Session) -> Redirect {
    abandon(&session);

    Redirect::to("/connections")
}
