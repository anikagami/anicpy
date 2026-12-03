//! The two JSON encodings of the canonical form. Both write `/` and non-ASCII text as they are and whole
//! floats as integers (`85`, not `85.0`), which is what keeps hashes and snapshot files byte-compatible with
//! archives the PHP application wrote. `serde_json` alone prints `85.0`, so the encoders are written here.

use serde_json::Value;

/// Compact form: the input of every hash.
pub fn hash_form(value: &Value) -> String {
    let mut writer = Writer::new(false);
    writer.value(value, 0);
    writer.out
}

/// Pretty form (4-space indent, `": "`): the text of a snapshot file.
pub fn snapshot_form(value: &Value) -> String {
    let mut writer = Writer::new(true);
    writer.value(value, 0);
    writer.out
}

struct Writer {
    out: String,
    pretty: bool,
}

impl Writer {
    fn new(pretty: bool) -> Self {
        Self {
            out: String::new(),
            pretty,
        }
    }

    fn value(&mut self, value: &Value, depth: usize) {
        match value {
            Value::Null => self.out.push_str("null"),
            Value::Bool(flag) => self.out.push_str(if *flag { "true" } else { "false" }),
            Value::Number(number) => self.number(number),
            Value::String(text) => self.string(text),
            Value::Array(items) => self.container('[', ']', items.len(), depth, |writer, index| {
                writer.value(&items[index], depth + 1);
            }),
            Value::Object(map) => {
                let entries: Vec<_> = map.iter().collect();
                self.container('{', '}', entries.len(), depth, |writer, index| {
                    let (key, item) = entries[index];
                    writer.string(key);
                    writer.out.push_str(if writer.pretty { ": " } else { ":" });
                    writer.value(item, depth + 1);
                });
            }
        }
    }

    fn container(&mut self, open: char, close: char, len: usize, depth: usize, mut item: impl FnMut(&mut Self, usize)) {
        self.out.push(open);

        if len == 0 {
            self.out.push(close);
            return;
        }

        for index in 0..len {
            if index > 0 {
                self.out.push(',');
            }

            self.newline(depth + 1);
            item(self, index);
        }

        self.newline(depth);
        self.out.push(close);
    }

    fn newline(&mut self, depth: usize) {
        if self.pretty {
            self.out.push('\n');
            self.out.extend(std::iter::repeat_n(' ', depth * 4));
        }
    }

    fn number(&mut self, number: &serde_json::Number) {
        // Floats beyond 2^53 are not exact integers anyway; they keep the shortest round-trip form.
        match number.as_f64() {
            Some(float) if number.is_f64() && float.fract() == 0.0 && float.abs() < 1e15 => {
                // PHP writes negative zero as `-0`.
                if float == 0.0 && float.is_sign_negative() {
                    self.out.push('-');
                }

                self.out.push_str(&(float as i64).to_string());
            }
            _ => self.out.push_str(&number.to_string()),
        }
    }

    fn string(&mut self, text: &str) {
        self.out.push('"');

        for character in text.chars() {
            match character {
                '"' => self.out.push_str("\\\""),
                '\\' => self.out.push_str("\\\\"),
                '\u{8}' => self.out.push_str("\\b"),
                '\u{c}' => self.out.push_str("\\f"),
                '\n' => self.out.push_str("\\n"),
                '\r' => self.out.push_str("\\r"),
                '\t' => self.out.push_str("\\t"),
                // PHP still escapes the two line terminators when Unicode is otherwise written raw.
                '\u{2028}' | '\u{2029}' => self.out.push_str(&format!("\\u{:04x}", character as u32)),
                character if character < ' ' => self.out.push_str(&format!("\\u{:04x}", character as u32)),
                character => self.out.push(character),
            }
        }

        self.out.push('"');
    }
}
