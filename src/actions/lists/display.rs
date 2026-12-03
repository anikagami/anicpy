//! How stored values read on screen. Spec: `docu/functionality/change-detection.md` §7.

use serde_json::Value;

const MONTHS: [&str; 12] = [
    "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
];

/// `null` is `—`, booleans `Yes`/`No`, lists `[a, b]`, maps `key: value; …`, everything else its text.
pub fn display_value(value: &Value) -> String {
    match value {
        Value::Null => "—".to_owned(),
        Value::Bool(true) => "Yes".to_owned(),
        Value::Bool(false) => "No".to_owned(),
        Value::String(text) => text.clone(),
        Value::Number(number) => number.to_string(),
        Value::Array(items) => format!("[{}]", items.iter().map(display_value).collect::<Vec<_>>().join(", ")),
        Value::Object(map) => map
            .iter()
            .map(|(key, value)| format!("{key}: {}", display_value(value)))
            .collect::<Vec<_>>()
            .join("; "),
    }
}

/// The part after the last dot, with underscores as spaces and a capital first letter.
pub fn field_label(path: &str) -> String {
    let name = path.rsplit('.').next().unwrap_or(path).replace('_', " ");
    let name = name.trim();
    let mut characters = name.chars();

    match characters.next() {
        Some(first) => first.to_uppercase().chain(characters).collect(),
        None => String::new(),
    }
}

/// `2026-11-01` as `Nov 1, 2026`, `2026-11` as `Nov 2026`, `2026` as it is. Anything else is shown as stored.
pub fn display_date(text: &str) -> String {
    let parts: Vec<&str> = text.split('-').collect();
    let number = |part: &str| part.parse::<u32>().ok();
    let month = |part: &str| number(part).and_then(|month| MONTHS.get(month.checked_sub(1)? as usize));

    match parts.as_slice() {
        [year, month_part, day] if year.len() == 4 => match (month(month_part), number(day)) {
            (Some(name), Some(day)) => format!("{name} {day}, {year}"),
            _ => text.to_owned(),
        },
        [year, month_part] if year.len() == 4 => match month(month_part) {
            Some(name) => format!("{name} {year}"),
            None => text.to_owned(),
        },
        _ => text.to_owned(),
    }
}
