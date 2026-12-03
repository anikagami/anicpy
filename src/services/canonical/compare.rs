use std::cmp::Ordering;

use serde_json::Value;

use super::entry::{CanonicalEntry, CanonicalError};
use super::list::CanonicalList;
use crate::support::ChangeSummary;

#[derive(Clone, Debug, PartialEq)]
pub struct FieldChange {
    pub field: String,
    pub before: Value,
    pub after: Value,
}

#[derive(Clone, Debug, PartialEq)]
pub struct UpdatedEntry {
    pub before: CanonicalEntry,
    pub after: CanonicalEntry,
    pub fields: Vec<FieldChange>,
}

/// The difference between two lists, every part ordered by provider id.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct ListChanges {
    pub added: Vec<CanonicalEntry>,
    pub removed: Vec<CanonicalEntry>,
    pub updated: Vec<UpdatedEntry>,
}

impl ListChanges {
    pub fn is_empty(&self) -> bool {
        self.added.is_empty() && self.removed.is_empty() && self.updated.is_empty()
    }

    pub fn summary(&self) -> ChangeSummary {
        ChangeSummary {
            added: self.added.len() as u32,
            removed: self.removed.len() as u32,
            updated: self.updated.len() as u32,
        }
    }
}

/// Matches entries by provider id only (never by title or position) and lists what was added, removed or
/// changed in the account's own data.
pub fn compare(before: &CanonicalList, after: &CanonicalList) -> Result<ListChanges, CanonicalError> {
    if before.hash_format_version != after.hash_format_version {
        return Err(CanonicalError::invalid(
            "Lists hashed under different format versions cannot be compared.",
        ));
    }

    let mut changes = ListChanges::default();
    let (mut older, mut newer) = (before.entries.iter().peekable(), after.entries.iter().peekable());

    loop {
        let ordering = match (older.peek(), newer.peek()) {
            (None, None) => break,
            (Some(_), None) => Ordering::Less,
            (None, Some(_)) => Ordering::Greater,
            (Some(old), Some(new)) => old.provider_media_id.cmp(&new.provider_media_id),
        };

        match ordering {
            Ordering::Less => changes.removed.extend(older.next().cloned()),
            Ordering::Greater => changes.added.extend(newer.next().cloned()),
            Ordering::Equal => {
                let (old, new) = (older.next().expect("peeked"), newer.next().expect("peeked"));

                if old.hash != new.hash {
                    changes.updated.push(UpdatedEntry {
                        before: old.clone(),
                        after: new.clone(),
                        fields: field_changes(old, new),
                    });
                }
            }
        }
    }

    Ok(changes)
}

/// Keys of both `compared` maps in byte order; a key missing on one side counts as `null`. Strict equality,
/// so `0` and `"0"` differ.
fn field_changes(before: &CanonicalEntry, after: &CanonicalEntry) -> Vec<FieldChange> {
    let mut keys: Vec<&String> = before.compared.keys().chain(after.compared.keys()).collect();
    keys.sort_unstable();
    keys.dedup();

    keys.into_iter()
        .filter_map(|key| {
            let (old, new) = (
                before.compared.get(key).unwrap_or(&Value::Null),
                after.compared.get(key).unwrap_or(&Value::Null),
            );

            (old != new).then(|| FieldChange {
                field: key.clone(),
                before: old.clone(),
                after: new.clone(),
            })
        })
        .collect()
}
