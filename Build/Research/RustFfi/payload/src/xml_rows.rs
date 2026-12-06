// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! One pass over an XML document: every element with the record name becomes
//! one flat JSON object.
//!
//! Fields of a record, in this order:
//!
//! 1. inherited values, in the order of the `inherit` list. An item is
//!    `element@attribute` (an attribute of the nearest open ancestor with
//!    that name) or `element/child` (the text of a direct child of that
//!    ancestor that was closed before the record started). The key is the
//!    item itself. An item without a value is left out.
//! 2. the attributes of the record element as `@name`, in document order,
//!    without namespace declarations.
//! 3. its direct child elements as `name`, with the text of the child and of
//!    everything below it. When a name repeats, the last value wins and the
//!    key keeps its first position.
//!
//! Text directly inside the record element is ignored. All values are
//! strings. Names are compared as written (`x:unit` is not `unit`); no
//! namespace is resolved.

use crate::emit::{json_member_prefix, json_string, Emit, Fail};
use quick_xml::events::attributes::Attributes;
use quick_xml::events::{BytesRef, BytesStart, Event};
use quick_xml::{Reader, XmlVersion};

/// Where an inherited value comes from.
enum Source {
    Attribute(String),
    Child(String),
}

struct Inherited {
    element: String,
    source: Source,
    prefix: Vec<u8>,
    /// One entry per open element with the name `element`: its depth and the
    /// value seen so far.
    open: Vec<(usize, Option<String>)>,
}

/// A field of the record that is being read. The ranges point into `arena`.
struct Field {
    name: (usize, usize),
    value: (usize, usize),
}

fn parse_inherit(list: &str) -> Result<Vec<Inherited>, Fail> {
    let mut items = Vec::new();
    for item in list.split(',').filter(|item| !item.is_empty()) {
        let (element, source) = if let Some((element, attribute)) = item.split_once('@') {
            (element, Source::Attribute(attribute.to_owned()))
        } else if let Some((element, child)) = item.split_once('/') {
            (element, Source::Child(child.to_owned()))
        } else {
            return Err(Fail::Argument(format!(
                "inherit item `{item}` is neither element@attribute nor element/child"
            )));
        };
        let name = match &source {
            Source::Attribute(name) | Source::Child(name) => name,
        };
        if element.is_empty() || name.is_empty() {
            return Err(Fail::Argument(format!(
                "inherit item `{item}` has an empty name"
            )));
        }
        items.push(Inherited {
            element: element.to_owned(),
            source,
            prefix: json_member_prefix(item)?,
            open: Vec::new(),
        });
    }
    Ok(items)
}

/// XML 1.0 production `Char`; a character reference may name no other.
fn is_xml_char(character: char) -> bool {
    matches!(character, '\t' | '\n' | '\r' | '\u{20}'..='\u{D7FF}' | '\u{E000}'..='\u{FFFD}' | '\u{10000}'..='\u{10FFFF}')
}

fn resolve(reference: &BytesRef) -> Result<char, Fail> {
    match reference.resolve_char_ref() {
        Ok(Some(character)) if is_xml_char(character) => Ok(character),
        Ok(Some(_)) | Err(_) => Err(Fail::Malformed(format!(
            "character reference &{};` names no XML character",
            &**reference
        ))),
        Ok(None) => match &**reference {
            "amp" => Ok('&'),
            "lt" => Ok('<'),
            "gt" => Ok('>'),
            "quot" => Ok('"'),
            "apos" => Ok('\''),
            name => Err(Fail::Unsupported(format!(
                "entity &{name}; is not predefined; entities of a DTD are not expanded"
            ))),
        },
    }
}

fn attributes<'a>(start: &'a BytesStart<'a>) -> Attributes<'a> {
    start.attributes()
}

struct Rows<'o, O: Emit> {
    out: &'o mut O,
    record: &'o str,
    inherited: Vec<Inherited>,
    depth: usize,
    root_closed: bool,
    /// Depth of the open record element, if any.
    record_depth: Option<usize>,
    /// Depth of the open direct child of the record, if any.
    field_depth: Option<usize>,
    /// The inherited child that is being read: index and depth.
    capture: Option<(usize, usize)>,
    captured: String,
    arena: String,
    fields: Vec<Field>,
    rows: u64,
}

impl<O: Emit> Rows<'_, O> {
    fn start(&mut self, start: &BytesStart, empty: bool) -> Result<(), Fail> {
        if self.depth == 0 && self.root_closed {
            return Err(Fail::malformed("a second root element"));
        }
        self.depth += 1;
        let name = start.name().0;
        match self.record_depth {
            None if name == self.record => self.start_record(start)?,
            None => self.start_ancestor(name, start)?,
            Some(record_depth) if self.depth == record_depth + 1 => {
                let begin = self.arena.len();
                self.arena.push_str(name);
                let end = self.arena.len();
                self.fields.push(Field {
                    name: (begin, end),
                    value: (end, end),
                });
                self.field_depth = Some(self.depth);
            }
            Some(_) => {}
        }
        if empty {
            self.end()?;
        }
        Ok(())
    }

    fn start_record(&mut self, start: &BytesStart) -> Result<(), Fail> {
        self.record_depth = Some(self.depth);
        self.arena.clear();
        self.fields.clear();
        for attribute in attributes(start) {
            let attribute = attribute.map_err(Fail::malformed)?;
            let key = attribute.key.0;
            if key == "xmlns" || key.starts_with("xmlns:") {
                continue;
            }
            let value = attribute
                .normalized_value(XmlVersion::Implicit1_0)
                .map_err(Fail::malformed)?;
            let begin = self.arena.len();
            self.arena.push('@');
            self.arena.push_str(key);
            let middle = self.arena.len();
            self.arena.push_str(&value);
            self.fields.push(Field {
                name: (begin, middle),
                value: (middle, self.arena.len()),
            });
        }
        Ok(())
    }

    fn start_ancestor(&mut self, name: &str, start: &BytesStart) -> Result<(), Fail> {
        let depth = self.depth;
        for (index, item) in self.inherited.iter_mut().enumerate() {
            if let Source::Child(child) = &item.source {
                let parent_is_open = item.open.last().is_some_and(|(open, _)| open + 1 == depth);
                if parent_is_open && child == name && self.capture.is_none() {
                    self.capture = Some((index, depth));
                    self.captured.clear();
                }
            }
            if item.element != name {
                continue;
            }
            let mut value = None;
            if let Source::Attribute(wanted) = &item.source {
                for attribute in attributes(start) {
                    let attribute = attribute.map_err(Fail::malformed)?;
                    if attribute.key.0 == wanted {
                        let text = attribute
                            .normalized_value(XmlVersion::Implicit1_0)
                            .map_err(Fail::malformed)?;
                        value = Some(text.into_owned());
                    }
                }
            }
            item.open.push((depth, value));
        }
        Ok(())
    }

    fn text(&mut self, text: &str) {
        if self.record_depth.is_some() {
            if self.field_depth.is_some() {
                if let Some(field) = self.fields.last_mut() {
                    self.arena.push_str(text);
                    field.value.1 = self.arena.len();
                }
            }
        } else if self.capture.is_some() {
            self.captured.push_str(text);
        }
    }

    fn end(&mut self) -> Result<(), Fail> {
        let depth = self.depth;
        if depth == 0 {
            return Err(Fail::malformed("an end tag without a start tag"));
        }
        if self.field_depth == Some(depth) {
            self.field_depth = None;
            self.merge_repeated_field();
        } else if self.record_depth == Some(depth) {
            self.record_depth = None;
            self.write_record()?;
        } else if self.record_depth.is_none() {
            if let Some((index, capture_depth)) = self.capture {
                if capture_depth == depth {
                    self.capture = None;
                    if let Some((_, value)) = self.inherited[index].open.last_mut() {
                        *value = Some(std::mem::take(&mut self.captured));
                    }
                }
            }
            for item in &mut self.inherited {
                if item.open.last().is_some_and(|(open, _)| *open == depth) {
                    item.open.pop();
                }
            }
        }
        self.depth -= 1;
        if self.depth == 0 {
            self.root_closed = true;
        }
        Ok(())
    }

    /// The last value of a repeated child name wins; the key stays where the
    /// name appeared first, as in a PHP array.
    fn merge_repeated_field(&mut self) {
        let Some(last) = self.fields.last() else {
            return;
        };
        let name = &self.arena[last.name.0..last.name.1];
        let value = last.value;
        let earlier = self.fields[..self.fields.len() - 1]
            .iter()
            .position(|field| &self.arena[field.name.0..field.name.1] == name);
        if let Some(index) = earlier {
            self.fields[index].value = value;
            self.fields.pop();
        }
    }

    fn write_record(&mut self) -> Result<(), Fail> {
        self.out.byte(if self.rows == 0 { b'[' } else { b',' })?;
        self.out.byte(b'{')?;
        let mut first = true;
        for item in &self.inherited {
            if let Some((_, Some(value))) = item.open.last() {
                if !first {
                    self.out.byte(b',')?;
                }
                first = false;
                self.out.put(&item.prefix)?;
                json_string(self.out, value)?;
            }
        }
        for field in &self.fields {
            if !first {
                self.out.byte(b',')?;
            }
            first = false;
            json_string(self.out, &self.arena[field.name.0..field.name.1])?;
            self.out.byte(b':')?;
            json_string(self.out, &self.arena[field.value.0..field.value.1])?;
        }
        self.out.byte(b'}')?;
        self.rows += 1;
        Ok(())
    }
}

fn is_utf8_label(label: &str) -> bool {
    label.eq_ignore_ascii_case("utf-8") || label.eq_ignore_ascii_case("us-ascii")
}

/// Writes the records of `xml` as a JSON array and returns their number.
pub fn xml_rows(xml: &[u8], record: &str, inherit: &str, out: &mut impl Emit) -> Result<u64, Fail> {
    if record.is_empty() {
        return Err(Fail::Argument("the record element name is empty".into()));
    }
    let text = std::str::from_utf8(xml)
        .map_err(|error| Fail::Malformed(format!("the document is not UTF-8: {error}")))?;
    let mut reader = Reader::from_str(text);
    let mut state = Rows {
        out,
        record,
        inherited: parse_inherit(inherit)?,
        depth: 0,
        root_closed: false,
        record_depth: None,
        field_depth: None,
        capture: None,
        captured: String::new(),
        arena: String::new(),
        fields: Vec::new(),
        rows: 0,
    };
    loop {
        match reader.read_event().map_err(Fail::malformed)? {
            Event::Start(start) => state.start(&start, false)?,
            Event::Empty(start) => state.start(&start, true)?,
            Event::End(_) => state.end()?,
            Event::Text(content) => {
                if state.depth == 0 {
                    if !content.trim_matches([' ', '\t', '\r', '\n']).is_empty() {
                        return Err(Fail::malformed("text outside the root element"));
                    }
                } else {
                    state.text(&content.xml10_content());
                }
            }
            Event::CData(content) => {
                if state.depth == 0 {
                    return Err(Fail::malformed("a CDATA section outside the root element"));
                }
                state.text(&content.xml10_content());
            }
            Event::GeneralRef(reference) => {
                if state.depth == 0 {
                    return Err(Fail::malformed("a reference outside the root element"));
                }
                let character = resolve(&reference)?;
                state.text(character.encode_utf8(&mut [0; 4]));
            }
            Event::Decl(declaration) => {
                if let Some(encoding) = declaration.encoding() {
                    let label = encoding.map_err(Fail::malformed)?;
                    if !is_utf8_label(&label) {
                        return Err(Fail::Unsupported(format!(
                            "encoding {label}: only UTF-8 documents are read"
                        )));
                    }
                }
            }
            Event::Comment(_) | Event::PI(_) | Event::DocType(_) => {}
            Event::Eof => break,
        }
    }
    if state.depth != 0 {
        return Err(Fail::malformed("the document ends inside an element"));
    }
    if !state.root_closed {
        return Err(Fail::malformed("the document has no root element"));
    }
    if state.rows == 0 {
        state.out.byte(b'[')?;
    }
    state.out.byte(b']')?;
    Ok(state.rows)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::emit::Out;

    fn rows(xml: &str, record: &str, inherit: &str) -> Result<String, Fail> {
        let mut out = Out::new();
        xml_rows(xml.as_bytes(), record, inherit, &mut out)?;
        Ok(String::from_utf8(out.into_bytes()).unwrap())
    }

    #[test]
    fn reads_attributes_children_and_inherited_values() {
        let xml = r#"<?xml version="1.0" encoding="utf-8"?>
<extensions>
  <extension extensionkey="news">
    <downloadcounter>42</downloadcounter>
    <version version="1.0.0"><title>News &amp; more</title><state>stable</state></version>
    <version version="1.1.0"><title><![CDATA[<b>CDATA</b>]]></title><state/></version>
  </extension>
  <extension extensionkey="other">
    <version version="0.1.0"><title>&#228;&#x20AC;</title></version>
  </extension>
</extensions>"#;
        assert_eq!(
            rows(
                xml,
                "version",
                "extension@extensionkey,extension/downloadcounter"
            )
            .unwrap(),
            concat!(
                r#"[{"extension@extensionkey":"news","extension/downloadcounter":"42","@version":"1.0.0","title":"News & more","state":"stable"},"#,
                r#"{"extension@extensionkey":"news","extension/downloadcounter":"42","@version":"1.1.0","title":"<b>CDATA</b>","state":""},"#,
                r#"{"extension@extensionkey":"other","@version":"0.1.0","title":"ä€"}]"#
            )
        );
    }

    #[test]
    fn nested_text_repeated_names_and_empty_documents() {
        let xml = r#"<xliff><file><body>
<trans-unit id="a" xml:space="preserve"><source>One <g id="1">bold</g> word</source><target>Ein <g id="1">fettes</g> Wort</target></trans-unit>
<trans-unit id="b"><note>first</note><source>x</source><note>second</note></trans-unit>
</body></file></xliff>"#;
        assert_eq!(
            rows(xml, "trans-unit", "").unwrap(),
            concat!(
                r#"[{"@id":"a","@xml:space":"preserve","source":"One bold word","target":"Ein fettes Wort"},"#,
                r#"{"@id":"b","note":"second","source":"x"}]"#
            )
        );
        assert_eq!(rows("<a/>", "b", "").unwrap(), "[]");
        assert_eq!(rows("\u{feff}<a><b/></a>", "b", "").unwrap(), "[{}]");
    }

    #[test]
    fn refuses_what_it_cannot_represent() {
        let malformed = [
            "",
            "<a>",
            "<a></b>",
            "<a/><b/>",
            "<a/>text",
            "<a>&#1;</a>",
            "<a b='1' b='2'/>",
        ];
        for xml in malformed {
            assert!(
                matches!(rows(xml, "a", ""), Err(Fail::Malformed(_))),
                "{xml}"
            );
        }
        assert!(matches!(
            rows("<!DOCTYPE a [<!ENTITY e 'x'>]><a>&e;</a>", "a", ""),
            Err(Fail::Unsupported(_))
        ));
        assert!(matches!(
            rows("<?xml version='1.0' encoding='ISO-8859-1'?><a/>", "a", ""),
            Err(Fail::Unsupported(_))
        ));
        let mut out = Out::new();
        assert!(matches!(
            xml_rows(b"<a>\xff</a>", "a", "", &mut out),
            Err(Fail::Malformed(_))
        ));
        assert!(matches!(rows("<a/>", "", ""), Err(Fail::Argument(_))));
        assert!(matches!(rows("<a/>", "a", "x"), Err(Fail::Argument(_))));
    }
}
