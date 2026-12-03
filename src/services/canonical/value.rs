//! The shared normalization helpers every entry format builds on. Each takes the raw value (or `Null` when
//! the key is missing) and is idempotent: feeding its output back in returns it unchanged.

use serde_json::{Map, Number, Value};

use super::CanonicalError;

pub type Fields = Map<String, Value>;

static NULL: Value = Value::Null;

pub fn get<'a>(fields: &'a Fields, key: &str) -> &'a Value {
    fields.get(key).unwrap_or(&NULL)
}

/// `null` and `""` become `null`; anything else is cast to a string.
pub fn text(value: &Value) -> Option<String> {
    let text = match value {
        Value::String(text) => text.clone(),
        Value::Number(number) => number_text(number),
        Value::Bool(true) => "1".to_owned(),
        _ => return None,
    };

    (!text.is_empty()).then_some(text)
}

pub fn nullable_int(value: &Value) -> Option<i64> {
    (!value.is_null()).then(|| int(value))
}

pub fn int_or_zero(value: &Value) -> i64 {
    int(value)
}

pub fn nullable_bool(value: &Value) -> Option<bool> {
    (!value.is_null()).then(|| truthy(value))
}

pub fn truthy(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(flag) => *flag,
        Value::Number(number) => number.as_f64().is_some_and(|float| float != 0.0),
        Value::String(text) => !text.is_empty() && text != "0",
        Value::Array(items) => !items.is_empty(),
        Value::Object(map) => !map.is_empty(),
    }
}

/// PHP's `(int)` cast: numbers truncate, strings use their numeric prefix, anything else is 0 or 1.
fn int(value: &Value) -> i64 {
    match value {
        Value::Bool(flag) => i64::from(*flag),
        Value::Number(number) => number
            .as_i64()
            .or_else(|| number.as_f64().map(|float| float as i64))
            .unwrap_or(0),
        Value::String(text) => {
            let text = text.trim();
            text.parse::<i64>()
                .ok()
                .or_else(|| text.parse::<f64>().ok().map(|float| float as i64))
                .unwrap_or(0)
        }
        Value::Array(items) => i64::from(!items.is_empty()),
        Value::Object(map) => i64::from(!map.is_empty()),
        Value::Null => 0,
    }
}

fn number_text(number: &Number) -> String {
    match number.as_f64() {
        Some(float) if number.is_f64() && float.fract() == 0.0 && float.abs() < 1e15 => (float as i64).to_string(),
        _ => number.to_string(),
    }
}

pub fn string_value(value: Option<String>) -> Value {
    value.map_or(Value::Null, Value::String)
}

pub fn int_value(value: Option<i64>) -> Value {
    value.map_or(Value::Null, Value::from)
}

pub fn bool_value(value: Option<bool>) -> Value {
    value.map_or(Value::Null, Value::Bool)
}

/// A float as the JSON number a score is stored as; whole numbers still print as integers.
pub fn float_value(value: f64) -> Value {
    Number::from_f64(value).map_or(Value::Null, Value::Number)
}

/// Rounds half away from zero, like PHP's `round($value, 2)`.
pub fn round_two_decimals(value: f64) -> f64 {
    (value * 100.0).round() / 100.0
}

/// The finite number a value holds, accepting numeric strings.
pub fn finite_number(value: &Value) -> Option<f64> {
    let float = match value {
        Value::Number(number) => number.as_f64()?,
        Value::String(text) => text.trim().parse::<f64>().ok()?,
        _ => return None,
    };

    float.is_finite().then_some(float)
}

/// Strings in a JSON list, skipping empty ones, in the order given.
pub fn non_empty_strings(value: &Value) -> Vec<String> {
    value
        .as_array()
        .map(|items| items.iter().filter_map(text).collect())
        .unwrap_or_default()
}

pub fn string_list(items: Vec<String>) -> Value {
    Value::Array(items.into_iter().map(Value::String).collect())
}

/// `YYYY-MM-DD` as a real calendar date, or `null`.
pub fn calendar_date(value: &Value) -> Result<Value, CanonicalError> {
    match value {
        Value::Null => Ok(Value::Null),
        Value::String(text) if is_date(text, true) => Ok(value.clone()),
        _ => Err(CanonicalError::invalid("A date must be a calendar date.")),
    }
}

/// `YYYY`, `YYYY-MM` or `YYYY-MM-DD`, kept as written, or `null`.
pub fn partial_date(value: &Value) -> Result<Value, CanonicalError> {
    match value {
        Value::Null => Ok(Value::Null),
        Value::String(text) if is_date(text, false) => Ok(value.clone()),
        _ => Err(CanonicalError::invalid(
            "A date must be a year, a month or a calendar date.",
        )),
    }
}

fn is_date(text: &str, full_only: bool) -> bool {
    let parts: Vec<&str> = text.split('-').collect();
    let widths = [4, 2, 2];

    if parts.is_empty() || parts.len() > 3 || (full_only && parts.len() != 3) {
        return false;
    }

    let all_digits = parts
        .iter()
        .zip(widths)
        .all(|(part, width)| part.len() == width && part.bytes().all(|byte| byte.is_ascii_digit()));

    if !all_digits {
        return false;
    }

    let number = |index: usize| parts.get(index).and_then(|part| part.parse::<u32>().ok());
    let (Some(year), month, day) = (number(0), number(1), number(2)) else {
        return false;
    };

    if year == 0 {
        return false;
    }

    match (month, day) {
        (None, _) => true,
        (Some(month), None) => (1..=12).contains(&month),
        (Some(month), Some(day)) => (1..=days_in_month(year, month)).contains(&day),
    }
}

fn days_in_month(year: u32, month: u32) -> u32 {
    match month {
        1 | 3 | 5 | 7 | 8 | 10 | 12 => 31,
        4 | 6 | 9 | 11 => 30,
        2 if year.is_multiple_of(4) && (!year.is_multiple_of(100) || year.is_multiple_of(400)) => 29,
        2 => 28,
        _ => 0,
    }
}
