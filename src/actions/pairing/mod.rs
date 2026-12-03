//! Turning an approved provider account into a connection. Spec: `docu/authentication/pairing-framework.md`.

mod authorization_code;
mod device;
mod saver;
mod view;

pub use authorization_code::{
    AuthorizationOutcome, AuthorizationState, Awaiting, PastedReturn, StartedAuthorization, abandon, awaiting,
    complete, complete_pasted, parse_pasted_address, start_authorization,
};
pub use device::{DeviceProgress, cancel_device, poll_device, prune_device_authorizations, start_device};
pub use saver::{PairedConnection, save_paired_connection};
pub use view::{PairingView, pairing_view};

use crate::support::ProviderError;

/// A pairing fails either for a reason worth showing (the provider refused, the wrong account was approved) or
/// because something broke here.
#[derive(Debug, thiserror::Error)]
pub enum PairingError {
    #[error("{0}")]
    Provider(#[from] ProviderError),
    #[error("{0}")]
    Internal(laravel::Error),
}

impl From<laravel::Error> for PairingError {
    fn from(error: laravel::Error) -> Self {
        Self::Internal(error)
    }
}
