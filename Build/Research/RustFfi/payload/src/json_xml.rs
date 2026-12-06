// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! A JSON array of flat objects to an XML document: one record element per
//! object, one child element per member.
//!
//! A string becomes escaped text, a number is copied with the digits of the
//! input, `true` and `false` become those words, `null` becomes an empty
//! element. An object or an array as a value is refused. Text is escaped as
//! libxml2's writer does (`&`, `<`, `>`, `"` and the carriage return), and
//! a character that XML 1.0 cannot hold is refused, so the result is always
//! well-formed.

use crate::emit::{Emit, Fail, Out};
use serde::de::{DeserializeSeed, Deserializer, MapAccess, SeqAccess, Visitor};
use serde_json::value::RawValue;
use std::fmt;

/// A conservative subset of the XML production `Name`: ASCII letters, digits,
/// `_`, `-` and `.`, not starting with a digit, `-` or `.`.
pub fn is_element_name(name: &str) -> bool {
    let mut bytes = name.bytes();
    bytes
        .next()
        .is_some_and(|first| first.is_ascii_alphabetic() || first == b'_')
        && bytes.all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-' | b'.'))
}

/// Writes `text` as character data. Returns `Ok(false)` when it holds a
/// character that XML 1.0 does not allow.
fn xml_text(out: &mut impl Emit, text: &str) -> Result<bool, Fail> {
    let bytes = text.as_bytes();
    let mut start = 0;
    for (index, &byte) in bytes.iter().enumerate() {
        let replacement: &[u8] = match byte {
            b'&' => b"&amp;",
            b'<' => b"&lt;",
            b'>' => b"&gt;",
            b'"' => b"&quot;",
            b'\r' => b"&#13;",
            b'\t' | b'\n' => continue,
            0x00..=0x1F => return Ok(false),
            // U+FFFE and U+FFFF are EF BF BE and EF BF BF.
            0xEF if bytes[index..].starts_with(&[0xEF, 0xBF, 0xBE])
                || bytes[index..].starts_with(&[0xEF, 0xBF, 0xBF]) =>
            {
                return Ok(false)
            }
            _ => continue,
        };
        if start < index {
            out.put(&bytes[start..index])?;
        }
        out.put(replacement)?;
        start = index + 1;
    }
    out.put(&bytes[start..])?;
    Ok(true)
}

struct Shared<'o> {
    out: &'o mut Out,
    record: &'o str,
    rows: u64,
    name: String,
    failure: Option<Fail>,
}

impl Shared<'_> {
    fn fail<E: serde::de::Error>(&mut self, fail: Fail) -> E {
        self.failure = Some(fail);
        E::custom("the object cannot be written as XML")
    }

    fn element(&mut self, value: &str) -> Result<(), Fail> {
        let out = &mut *self.out;
        let name = self.name.as_bytes();
        if value == "null" {
            out.byte(b'<')?;
            out.put(name)?;
            return out.put(b"/>");
        }
        out.byte(b'<')?;
        out.put(name)?;
        out.byte(b'>')?;
        match value.as_bytes().first() {
            Some(b'"') => {
                let inner = &value[1..value.len() - 1];
                let well_formed = if inner.contains('\\') {
                    let decoded: String = serde_json::from_str(value).map_err(Fail::malformed)?;
                    xml_text(out, &decoded)?
                } else {
                    xml_text(out, inner)?
                };
                if !well_formed {
                    return Err(Fail::Malformed(format!(
                        "member `{}` holds a character that XML 1.0 does not allow",
                        self.name
                    )));
                }
            }
            Some(b'{' | b'[') => {
                return Err(Fail::Malformed(format!(
                    "member `{}` is not a scalar; only flat objects are converted",
                    self.name
                )));
            }
            // A number, `true` or `false`: none of them needs escaping.
            _ => out.put(value.as_bytes())?,
        }
        out.put(b"</")?;
        out.put(name)?;
        out.byte(b'>')
    }
}

/// Copies a member name into the shared buffer.
struct Name<'s>(&'s mut String);

impl<'de> DeserializeSeed<'de> for Name<'_> {
    type Value = ();

    fn deserialize<D: Deserializer<'de>>(self, deserializer: D) -> Result<(), D::Error> {
        deserializer.deserialize_str(self)
    }
}

impl Visitor<'_> for Name<'_> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("a member name")
    }

    fn visit_str<E>(self, name: &str) -> Result<(), E> {
        self.0.clear();
        self.0.push_str(name);
        Ok(())
    }
}

struct Row<'s, 'o>(&'s mut Shared<'o>);

impl<'de> DeserializeSeed<'de> for Row<'_, '_> {
    type Value = ();

    fn deserialize<D: Deserializer<'de>>(self, deserializer: D) -> Result<(), D::Error> {
        deserializer.deserialize_map(self)
    }
}

impl<'de> Visitor<'de> for Row<'_, '_> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("an object")
    }

    fn visit_map<A: MapAccess<'de>>(self, mut map: A) -> Result<(), A::Error> {
        let shared = self.0;
        let open = (|| {
            shared.out.byte(b'<')?;
            shared.out.put(shared.record.as_bytes())?;
            shared.out.byte(b'>')
        })();
        if let Err(fail) = open {
            return Err(shared.fail(fail));
        }
        while map.next_key_seed(Name(&mut shared.name))?.is_some() {
            if !is_element_name(&shared.name) {
                let fail = Fail::Malformed(format!(
                    "member name `{}` cannot be an element name",
                    shared.name
                ));
                return Err(shared.fail(fail));
            }
            let value: &'de RawValue = map.next_value()?;
            if let Err(fail) = shared.element(value.get()) {
                return Err(shared.fail(fail));
            }
        }
        let close = (|| {
            shared.out.put(b"</")?;
            shared.out.put(shared.record.as_bytes())?;
            shared.out.byte(b'>')
        })();
        if let Err(fail) = close {
            return Err(shared.fail(fail));
        }
        shared.rows += 1;
        Ok(())
    }
}

struct Rows<'s, 'o>(&'s mut Shared<'o>);

impl<'de> Visitor<'de> for Rows<'_, '_> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("an array of objects")
    }

    fn visit_seq<A: SeqAccess<'de>>(self, mut seq: A) -> Result<(), A::Error> {
        while seq.next_element_seed(Row(&mut *self.0))?.is_some() {}
        Ok(())
    }
}

/// Writes the XML document to `out` and returns the number of records.
pub fn json_to_xml(json: &[u8], root: &str, record: &str, out: &mut Out) -> Result<u64, Fail> {
    if !is_element_name(root) || !is_element_name(record) {
        return Err(Fail::Argument(
            "the root and record names must be ASCII element names".into(),
        ));
    }
    let text = std::str::from_utf8(json)
        .map_err(|error| Fail::Malformed(format!("the document is not UTF-8: {error}")))?;
    out.put(b"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<")?;
    out.put(root.as_bytes())?;
    out.byte(b'>')?;
    let mut shared = Shared {
        out,
        record,
        rows: 0,
        name: String::new(),
        failure: None,
    };
    let mut deserializer = serde_json::Deserializer::from_str(text);
    let parsed = deserializer
        .deserialize_seq(Rows(&mut shared))
        .and_then(|()| deserializer.end());
    if let Some(fail) = shared.failure.take() {
        return Err(fail);
    }
    parsed.map_err(Fail::malformed)?;
    let rows = shared.rows;
    out.put(b"</")?;
    out.put(root.as_bytes())?;
    out.put(b">\n")?;
    Ok(rows)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn convert(json: &str) -> Result<String, Fail> {
        let mut out = Out::new();
        json_to_xml(json.as_bytes(), "rows", "row", &mut out)?;
        Ok(String::from_utf8(out.into_bytes()).unwrap())
    }

    #[test]
    fn writes_escaped_text_numbers_and_empty_elements() {
        let json = r#"[{"id":7,"title":"Fish & \"Chips\" <b>","note":null,"price":12.50,"ok":true,"empty":"","cr":"a\r\nb","uni":"ä😀"}]"#;
        assert_eq!(
            convert(json).unwrap(),
            concat!(
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rows><row>",
                "<id>7</id><title>Fish &amp; &quot;Chips&quot; &lt;b&gt;</title><note/>",
                "<price>12.50</price><ok>true</ok><empty></empty><cr>a&#13;\nb</cr><uni>ä😀</uni>",
                "</row></rows>\n"
            )
        );
        assert_eq!(
            convert("[]").unwrap(),
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rows></rows>\n"
        );
    }

    #[test]
    fn refuses_what_would_not_be_well_formed() {
        for json in [
            r#"[{"a b":1}]"#,
            r#"[{"1a":1}]"#,
            r#"[{"a":{"b":1}}]"#,
            r#"[{"a":[1]}]"#,
            r#"[{"a":"\u0001"}]"#,
            r#"[{"a":"￿"}]"#,
            r#"[1]"#,
            r#"{"a":1}"#,
            r#"[{"a":1}] x"#,
        ] {
            assert!(matches!(convert(json), Err(Fail::Malformed(_))), "{json}");
        }
        let mut out = Out::new();
        assert!(matches!(
            json_to_xml(b"[]", "1", "row", &mut out),
            Err(Fail::Argument(_))
        ));
    }
}
