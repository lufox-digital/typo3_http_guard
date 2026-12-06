// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Keeps named fields of every object in a JSON array of objects.
//!
//! The array is the document itself or the value of one top-level key. Kept
//! values are copied as they are written in the input, so a number keeps its
//! digits. Fields that are not kept are skipped without being decoded. A
//! kept field keeps its position in the object; when a name repeats in an
//! object the last value wins, as in `json_decode()`.

use crate::emit::{json_member_prefix, Emit, Fail, Out};
use serde::de::{
    DeserializeSeed, Deserializer, Error as _, IgnoredAny, MapAccess, SeqAccess, Visitor,
};
use serde_json::value::RawValue;
use std::borrow::Cow;
use std::fmt;

struct Wanted {
    names: Vec<String>,
    prefixes: Vec<Vec<u8>>,
}

impl Wanted {
    fn index(&self, key: &str) -> Option<usize> {
        self.names.iter().position(|name| name == key)
    }
}

/// State shared by the visitors. A failed write cannot travel through the
/// error type of the JSON parser, so it is kept here.
struct Shared<'o> {
    out: &'o mut Out,
    wanted: &'o Wanted,
    rows: u64,
    failure: Option<Fail>,
}

impl Shared<'_> {
    fn write(&mut self, bytes: &[u8]) -> bool {
        match self.out.put(bytes) {
            Ok(()) => true,
            Err(fail) => {
                self.failure = Some(fail);
                false
            }
        }
    }
}

/// Resolves a member name to its position in the list of wanted fields.
struct Key<'w>(&'w Wanted);

impl<'de> DeserializeSeed<'de> for Key<'_> {
    type Value = Option<usize>;

    fn deserialize<D: Deserializer<'de>>(self, deserializer: D) -> Result<Self::Value, D::Error> {
        deserializer.deserialize_str(self)
    }
}

impl Visitor<'_> for Key<'_> {
    type Value = Option<usize>;

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("a member name")
    }

    fn visit_str<E>(self, key: &str) -> Result<Self::Value, E> {
        Ok(self.0.index(key))
    }
}

/// One object of the array.
struct Row<'s, 'o, 'de> {
    shared: &'s mut Shared<'o>,
    picked: &'s mut Vec<(usize, &'de RawValue)>,
}

impl<'de> DeserializeSeed<'de> for Row<'_, '_, 'de> {
    type Value = ();

    fn deserialize<D: Deserializer<'de>>(self, deserializer: D) -> Result<(), D::Error> {
        deserializer.deserialize_map(self)
    }
}

impl<'de> Visitor<'de> for Row<'_, '_, 'de> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("an object")
    }

    fn visit_map<A: MapAccess<'de>>(self, mut map: A) -> Result<(), A::Error> {
        self.picked.clear();
        while let Some(index) = map.next_key_seed(Key(self.shared.wanted))? {
            let Some(index) = index else {
                map.next_value::<IgnoredAny>()?;
                continue;
            };
            let value: &'de RawValue = map.next_value()?;
            match self.picked.iter_mut().find(|(seen, _)| *seen == index) {
                Some(entry) => entry.1 = value,
                None => self.picked.push((index, value)),
            }
        }
        let shared = self.shared;
        let mut written = shared.write(if shared.rows == 0 { b"{" } else { b",{" });
        for (position, (index, value)) in self.picked.iter().enumerate() {
            written = written
                && (position == 0 || shared.write(b","))
                && shared.write(&shared.wanted.prefixes[*index])
                && shared.write(value.get().as_bytes());
        }
        if !(written && shared.write(b"}")) {
            return Err(A::Error::custom("the result cannot be written"));
        }
        shared.rows += 1;
        Ok(())
    }
}

/// The array of objects.
struct Rows<'s, 'o>(&'s mut Shared<'o>);

impl<'de> DeserializeSeed<'de> for Rows<'_, '_> {
    type Value = ();

    fn deserialize<D: Deserializer<'de>>(self, deserializer: D) -> Result<(), D::Error> {
        deserializer.deserialize_seq(self)
    }
}

impl<'de> Visitor<'de> for Rows<'_, '_> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("an array of objects")
    }

    fn visit_seq<A: SeqAccess<'de>>(self, mut seq: A) -> Result<(), A::Error> {
        let mut picked = Vec::new();
        while seq
            .next_element_seed(Row {
                shared: &mut *self.0,
                picked: &mut picked,
            })?
            .is_some()
        {}
        Ok(())
    }
}

/// The top-level object that holds the array under `key`.
struct Envelope<'s, 'o> {
    shared: &'s mut Shared<'o>,
    key: &'s str,
    /// Length of the output before the first object.
    start: usize,
    found: &'s mut bool,
}

impl<'de> Visitor<'de> for Envelope<'_, '_> {
    type Value = ();

    fn expecting(&self, formatter: &mut fmt::Formatter) -> fmt::Result {
        formatter.write_str("an object")
    }

    fn visit_map<A: MapAccess<'de>>(self, mut map: A) -> Result<(), A::Error> {
        while let Some(name) = map.next_key::<Cow<'de, str>>()? {
            if name != self.key {
                map.next_value::<IgnoredAny>()?;
                continue;
            }
            // A repeated key: the last array wins, as in `json_decode()`.
            self.shared.out.truncate(self.start);
            self.shared.rows = 0;
            *self.found = true;
            map.next_value_seed(Rows(&mut *self.shared))?;
        }
        Ok(())
    }
}

fn parse_fields(fields: &str) -> Result<Wanted, Fail> {
    let names: Vec<String> = serde_json::from_str(fields).map_err(|error| {
        Fail::Argument(format!(
            "the field list is not a JSON array of strings: {error}"
        ))
    })?;
    let mut unique: Vec<String> = Vec::with_capacity(names.len());
    for name in names {
        if !unique.contains(&name) {
            unique.push(name);
        }
    }
    let mut prefixes = Vec::with_capacity(unique.len());
    for name in &unique {
        prefixes.push(json_member_prefix(name)?);
    }
    Ok(Wanted {
        names: unique,
        prefixes,
    })
}

/// Writes the projected array to `out` and returns the number of objects.
///
/// `key` is empty when the document is the array itself. `fields` is a JSON
/// array of the names to keep.
pub fn json_project(json: &[u8], key: &str, fields: &str, out: &mut Out) -> Result<u64, Fail> {
    let wanted = parse_fields(fields)?;
    // Checked once for the whole document: the parser then need not check
    // the parts it skips, and `json_decode()` refuses such a document too.
    let text = std::str::from_utf8(json)
        .map_err(|error| Fail::Malformed(format!("the document is not UTF-8: {error}")))?;
    let start = out.len();
    out.byte(b'[')?;
    let mut shared = Shared {
        out,
        wanted: &wanted,
        rows: 0,
        failure: None,
    };
    let mut deserializer = serde_json::Deserializer::from_str(text);
    let mut found = key.is_empty();
    let parsed = if key.is_empty() {
        Rows(&mut shared).deserialize(&mut deserializer)
    } else {
        deserializer.deserialize_map(Envelope {
            shared: &mut shared,
            key,
            start: start + 1,
            found: &mut found,
        })
    };
    let parsed = parsed.and_then(|()| deserializer.end());
    if let Some(fail) = shared.failure.take() {
        return Err(fail);
    }
    parsed.map_err(Fail::malformed)?;
    if !found {
        return Err(Fail::Malformed(format!(
            "the document has no member `{key}`"
        )));
    }
    let rows = shared.rows;
    out.byte(b']')?;
    Ok(rows)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn project(json: &str, key: &str, fields: &str) -> Result<String, Fail> {
        let mut out = Out::new();
        json_project(json.as_bytes(), key, fields, &mut out)?;
        Ok(String::from_utf8(out.into_bytes()).unwrap())
    }

    #[test]
    fn keeps_named_fields_in_document_order() {
        let json = r#"[{"id":1,"skip":{"deep":[1,2,{"x":"😀"}]},"title":"A \"quoted\" title","price":1.50},
            {"price":2e3,"id":2,"id":3},{}]"#;
        assert_eq!(
            project(json, "", r#"["id","title","price","id"]"#).unwrap(),
            r#"[{"id":1,"title":"A \"quoted\" title","price":1.50},{"price":2e3,"id":3},{}]"#
        );
    }

    #[test]
    fn reads_the_array_under_a_key() {
        let json =
            r#"{"total":2,"items":[{"a":1,"b":2}],"items":[{"a":3,"b":4},{"b":5}],"next":null}"#;
        assert_eq!(
            project(json, "items", r#"["a"]"#).unwrap(),
            r#"[{"a":3},{}]"#
        );
        assert_eq!(
            project(r#"{"items":[]}"#, "items", r#"["a"]"#).unwrap(),
            "[]"
        );
    }

    #[test]
    fn refuses_other_shapes() {
        for (json, key) in [
            ("", ""),
            ("{}", ""),
            ("[1]", ""),
            ("[{}] x", ""),
            ("[{\"a\":}]", ""),
            ("{\"other\":[]}", "items"),
            ("{\"items\":{}}", "items"),
            ("[]", "items"),
        ] {
            assert!(
                matches!(project(json, key, r#"["a"]"#), Err(Fail::Malformed(_))),
                "{json}"
            );
        }
        let mut out = Out::new();
        assert!(matches!(
            json_project(b"[{\"skipped\":\"\xff\"}]", "", "[\"a\"]", &mut out),
            Err(Fail::Malformed(_))
        ));
        assert!(matches!(project("[]", "", "a"), Err(Fail::Argument(_))));
    }
}
