use serde_json::Value;

use super::value::Fields;

/// What a provider returns for one list item: its media id, a display title and its own record fields.
#[derive(Clone, Debug, PartialEq)]
pub struct MediaEntry {
    pub provider_media_id: String,
    pub title: String,
    pub fields: Fields,
}

/// An entry after normalization: `fields` are exported as they are, `compared` is the part that takes part
/// in change detection, and `hash` covers `compared` and the id.
#[derive(Clone, Debug, PartialEq)]
pub struct CanonicalEntry {
    pub provider_media_id: String,
    pub title: String,
    pub fields: Fields,
    pub compared: Fields,
    pub hash: String,
}

impl CanonicalEntry {
    /// The entry as a snapshot file writes it: the id key, the title, then every normalized field.
    pub fn export(&self, id_key: &str) -> Value {
        let mut entry = Fields::new();
        entry.insert(id_key.to_owned(), Value::String(self.provider_media_id.clone()));
        entry.insert("title".to_owned(), Value::String(self.title.clone()));
        entry.extend(self.fields.clone());

        Value::Object(entry)
    }
}

/// The standard list fields the list browser reads out of a provider's record.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ListField {
    Status,
    Score,
    EpisodesWatched,
    EpisodesTotal,
    ChaptersRead,
    ChaptersTotal,
    VolumesRead,
    VolumesTotal,
    StartedAt,
    CompletedAt,
    Notes,
}

/// A dotted path in a record and the label the entry detail view shows for it.
pub type DetailLabels = &'static [(&'static str, &'static str)];

#[derive(Debug, Clone, PartialEq, Eq, thiserror::Error)]
pub enum CanonicalError {
    #[error("The list contains provider ID [{0}] more than once.")]
    DuplicateId(String),
    #[error("{0}")]
    Invalid(String),
}

impl CanonicalError {
    pub fn invalid(message: &str) -> Self {
        Self::Invalid(message.to_owned())
    }
}
