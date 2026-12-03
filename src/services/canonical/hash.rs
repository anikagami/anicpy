use super::json::hash_form;
use super::value::Fields;
use crate::constants::HASH_FORMAT_VERSION;
use crate::support::sha256_hex;
use serde_json::{Map, Value};

/// SHA-256 of `{"fields": <compared, keys sorted>, "provider_anime_id": <id>}`. The id key is `provider_anime_id`
/// for manga too, so hashes written before manga existed stayed valid.
pub fn entry_hash(provider_media_id: &str, compared: &Fields) -> String {
    let mut keys: Vec<&String> = compared.keys().collect();
    keys.sort_unstable();

    let fields: Map<String, Value> = keys
        .into_iter()
        .map(|key| (key.clone(), compared[key].clone()))
        .collect();

    let mut hashed = Map::new();
    hashed.insert("fields".to_owned(), Value::Object(fields));
    hashed.insert(
        "provider_anime_id".to_owned(),
        Value::String(provider_media_id.to_owned()),
    );

    sha256_hex(hash_form(&Value::Object(hashed)).as_bytes())
}

/// SHA-256 of `{"entries": [[id, entry_hash], ...], "format_version": 3}`; `pairs` must already be sorted by id.
pub fn list_hash<'a>(pairs: impl Iterator<Item = (&'a str, &'a str)>) -> String {
    let entries = pairs
        .map(|(id, hash)| Value::Array(vec![Value::String(id.to_owned()), Value::String(hash.to_owned())]))
        .collect();

    let mut hashed = Map::new();
    hashed.insert("entries".to_owned(), Value::Array(entries));
    hashed.insert("format_version".to_owned(), Value::from(HASH_FORMAT_VERSION));

    sha256_hex(hash_form(&Value::Object(hashed)).as_bytes())
}
