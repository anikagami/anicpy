/// A failure of a provider call, written to be shown: it ends up in `backup_runs.error`, so it never holds
/// credentials, URLs, response bodies or provider error text.
#[derive(Debug, Clone, PartialEq, Eq, thiserror::Error)]
pub enum ProviderError {
    #[error("{0}")]
    Message(String),
    #[error("{0}")]
    ReauthorizationRequired(String),
}

impl ProviderError {
    pub fn message(message: impl Into<String>) -> Self {
        Self::Message(message.into())
    }

    pub fn reauthorization_required(message: impl Into<String>) -> Self {
        Self::ReauthorizationRequired(message.into())
    }

    pub const fn requires_reauthorization(&self) -> bool {
        matches!(self, Self::ReauthorizationRequired(_))
    }
}
