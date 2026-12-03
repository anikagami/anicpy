use serde_json::Value;

use super::entry::{CanonicalEntry, CanonicalError, MediaEntry};
use super::format::EntryFormat;
use super::hash::{entry_hash, list_hash};
use super::value::Fields;
use crate::constants::{HASH_FORMAT_VERSION, SNAPSHOT_SCHEMA_VERSION};
use crate::models::{ListEntry, ListVersion};

/// A complete list in canonical form: entries sorted by provider id (binary string order), each hashed, and
/// the list hash over all of them.
#[derive(Clone, Debug, PartialEq)]
pub struct CanonicalList {
    pub format: EntryFormat,
    pub entries: Vec<CanonicalEntry>,
    pub content_hash: String,
    pub hash_format_version: u32,
}

impl CanonicalList {
    /// Normalizes, sorts and hashes `entries`. CPU-bound: from async code use [`CanonicalList::canonicalize`].
    pub fn build(format: EntryFormat, entries: Vec<MediaEntry>) -> Result<Self, CanonicalError> {
        let mut canonical = entries
            .into_iter()
            .map(|entry| {
                let fields = format.normalize(&entry.fields)?;
                let compared = format.compared_fields(&fields);
                let hash = entry_hash(&entry.provider_media_id, &compared);

                Ok(CanonicalEntry {
                    provider_media_id: entry.provider_media_id,
                    title: entry.title,
                    fields,
                    compared,
                    hash,
                })
            })
            .collect::<Result<Vec<_>, CanonicalError>>()?;

        canonical.sort_unstable_by(|left, right| left.provider_media_id.cmp(&right.provider_media_id));

        if let Some(pair) = canonical
            .windows(2)
            .find(|pair| pair[0].provider_media_id == pair[1].provider_media_id)
        {
            return Err(CanonicalError::DuplicateId(pair[0].provider_media_id.clone()));
        }

        let content_hash = list_hash(
            canonical
                .iter()
                .map(|entry| (entry.provider_media_id.as_str(), entry.hash.as_str())),
        );

        Ok(Self {
            format,
            entries: canonical,
            content_hash,
            hash_format_version: HASH_FORMAT_VERSION,
        })
    }

    pub async fn canonicalize(format: EntryFormat, entries: Vec<MediaEntry>) -> laravel::Result<Self> {
        Ok(laravel::task::spawn_blocking(move || Self::build(format, entries)).await??)
    }

    pub fn empty(format: EntryFormat) -> Self {
        Self::build(format, Vec::new()).expect("an empty list is always valid")
    }

    /// A stored version, re-normalized with the format of its connection's provider and re-hashed under the
    /// current format, so changing normalization rules needs no data migration.
    pub async fn of_version(format: EntryFormat, version: &ListVersion) -> laravel::Result<Self> {
        let entries = ListEntry::of_version(version)
            .await?
            .into_iter()
            .map(|row| {
                let Value::Object(fields) = row.data else {
                    return Err(CanonicalError::invalid("A stored list entry could not be read."));
                };

                Ok(MediaEntry {
                    provider_media_id: row.provider_media_id,
                    title: row.title,
                    fields,
                })
            })
            .collect::<Result<Vec<_>, CanonicalError>>()?;

        Self::canonicalize(format, entries).await
    }

    /// A decoded snapshot document, normalized and hashed the same way.
    pub fn from_snapshot(format: EntryFormat, document: &Value) -> Result<Self, CanonicalError> {
        let media_type = format.media_type();

        let supported =
            document.get("schema_version").and_then(Value::as_u64) == Some(u64::from(SNAPSHOT_SCHEMA_VERSION));
        let Some(items) = document
            .get(media_type.list_key())
            .and_then(Value::as_array)
            .filter(|_| supported)
        else {
            return Err(CanonicalError::invalid(
                "The snapshot file is not a snapshot this version of the application understands.",
            ));
        };

        let unreadable = || CanonicalError::invalid("The snapshot file holds an entry that cannot be read.");

        let entries = items
            .iter()
            .map(|item| {
                let object = item.as_object().ok_or_else(unreadable)?;
                let id = object
                    .get(media_type.id_key())
                    .and_then(Value::as_str)
                    .ok_or_else(unreadable)?;
                let title = object.get("title").and_then(Value::as_str).ok_or_else(unreadable)?;

                let fields: Fields = object
                    .iter()
                    .filter(|(key, _)| *key != media_type.id_key() && *key != "title")
                    .map(|(key, value)| (key.clone(), value.clone()))
                    .collect();

                Ok(MediaEntry {
                    provider_media_id: id.to_owned(),
                    title: title.to_owned(),
                    fields,
                })
            })
            .collect::<Result<Vec<_>, CanonicalError>>()?;

        // Whatever fails after the shape checks, it is the file that cannot be read as a list.
        Self::build(format, entries)
            .map_err(|_| CanonicalError::invalid("The snapshot file could not be read as a list."))
    }

    pub async fn of_snapshot(format: EntryFormat, document: Value) -> laravel::Result<Self> {
        Ok(laravel::task::spawn_blocking(move || Self::from_snapshot(format, &document)).await??)
    }
}
