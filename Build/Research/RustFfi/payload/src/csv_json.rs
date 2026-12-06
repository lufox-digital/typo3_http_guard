// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! RFC 4180 CSV with a header line to JSON: one object per record, as one
//! array or as one object per line (NDJSON).
//!
//! All values are strings. Every record must have as many fields as the
//! header. When a header name repeats, the last column with that name wins
//! and the key keeps the position of the first, as `array_combine()` does.

use crate::emit::{Emit, Fail, JsonRecords, Records};
use csv::{ByteRecord, ReaderBuilder};
use std::borrow::Cow;
use std::io::Read;

/// Output as one object per line instead of one array.
pub const FLAG_NDJSON: u32 = 1;
/// Replace invalid UTF-8 by U+FFFD instead of refusing the input.
pub const FLAG_LOSSY_UTF8: u32 = 2;

const KNOWN_FLAGS: u32 = FLAG_NDJSON | FLAG_LOSSY_UTF8;

fn text(field: &[u8], lossy: bool) -> Result<Cow<'_, str>, Fail> {
    match std::str::from_utf8(field) {
        Ok(text) => Ok(Cow::Borrowed(text)),
        Err(_) if lossy => Ok(String::from_utf8_lossy(field)),
        Err(error) => Err(Fail::Malformed(format!("a field is not UTF-8: {error}"))),
    }
}

/// Reads CSV from `input` and writes JSON to `out`; returns the number of
/// records after the header.
pub fn csv_json(
    input: impl Read,
    delimiter: u8,
    flags: u32,
    out: &mut impl Emit,
) -> Result<u64, Fail> {
    if flags & !KNOWN_FLAGS != 0 {
        return Err(Fail::Argument("unknown flag".into()));
    }
    csv_records(
        input,
        delimiter,
        flags & FLAG_LOSSY_UTF8 != 0,
        &mut JsonRecords::new(out, flags & FLAG_NDJSON != 0),
    )
}

/// Reads CSV from `input` and hands its records to `out`; returns the number
/// of records after the header.
pub fn csv_records(
    input: impl Read,
    delimiter: u8,
    lossy: bool,
    out: &mut impl Records,
) -> Result<u64, Fail> {
    if matches!(delimiter, b'"' | b'\r' | b'\n') || !delimiter.is_ascii() {
        return Err(Fail::Argument(
            "the delimiter must be an ASCII character other than a quote or a line break".into(),
        ));
    }
    let mut reader = ReaderBuilder::new()
        .has_headers(false)
        .delimiter(delimiter)
        .buffer_capacity(1 << 16)
        .from_reader(input);
    let mut record = ByteRecord::new();
    let mut rows = 0u64;
    let next = |reader: &mut csv::Reader<_>, record: &mut ByteRecord| {
        reader
            .read_byte_record(record)
            .map_err(|error| match error.kind() {
                csv::ErrorKind::Io(io) => Fail::Io(format!("cannot read the CSV input: {io}")),
                _ => Fail::malformed(error),
            })
    };
    // The header: for every key the column that supplies its value.
    let mut plan: Vec<usize> = Vec::new();
    if next(&mut reader, &mut record)? {
        let mut names: Vec<String> = Vec::with_capacity(record.len());
        for field in &record {
            names.push(text(field, lossy)?.into_owned());
        }
        let mut keys: Vec<&str> = Vec::with_capacity(names.len());
        for (column, name) in names.iter().enumerate() {
            if names[..column].contains(name) {
                continue;
            }
            let source = names
                .iter()
                .rposition(|other| other == name)
                .unwrap_or(column);
            keys.push(name);
            plan.push(source);
        }
        out.keys(&keys)?;
    }
    while next(&mut reader, &mut record)? {
        out.start()?;
        for (slot, source) in plan.iter().enumerate() {
            let field = record.get(*source).unwrap_or_default();
            out.known(slot, &text(field, lossy)?)?;
        }
        out.end()?;
        rows += 1;
    }
    out.finish()?;
    Ok(rows)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::emit::Out;

    fn convert(csv: &[u8], flags: u32) -> Result<String, Fail> {
        let mut out = Out::new();
        csv_json(csv, b',', flags, &mut out)?;
        Ok(String::from_utf8(out.into_bytes()).unwrap())
    }

    #[test]
    fn quoted_fields_keep_separators_quotes_and_line_breaks() {
        let csv = b"id,name,note\r\n1,\"Doe, Jane\",\"said \"\"hi\"\"\"\n2,plain,\"two\nlines\"\n";
        assert_eq!(
            convert(csv, 0).unwrap(),
            r#"[{"id":"1","name":"Doe, Jane","note":"said \"hi\""},{"id":"2","name":"plain","note":"two\nlines"}]"#
        );
        assert_eq!(
            convert(csv, FLAG_NDJSON).unwrap(),
            "{\"id\":\"1\",\"name\":\"Doe, Jane\",\"note\":\"said \\\"hi\\\"\"}\n{\"id\":\"2\",\"name\":\"plain\",\"note\":\"two\\nlines\"}\n"
        );
    }

    #[test]
    fn header_only_empty_input_and_repeated_names() {
        assert_eq!(convert(b"", 0).unwrap(), "[]");
        assert_eq!(convert(b"", FLAG_NDJSON).unwrap(), "");
        assert_eq!(convert(b"a,b\n", 0).unwrap(), "[]");
        assert_eq!(
            convert(b"a,b,a\n1,2,3\n", 0).unwrap(),
            r#"[{"a":"3","b":"2"}]"#
        );
        assert_eq!(
            convert(b"\xEF\xBB\xBFa\n1\n\n2\n", 0).unwrap(),
            r#"[{"a":"1"},{"a":"2"}]"#
        );
    }

    #[test]
    fn refuses_ragged_records_and_invalid_utf8() {
        assert!(matches!(convert(b"a,b\n1\n", 0), Err(Fail::Malformed(_))));
        assert!(matches!(convert(b"a\n\xff\n", 0), Err(Fail::Malformed(_))));
        assert_eq!(
            convert(b"a\n\xff\n", FLAG_LOSSY_UTF8).unwrap(),
            "[{\"a\":\"\u{fffd}\"}]"
        );
        assert!(matches!(convert(b"a\n", 4), Err(Fail::Argument(_))));
        let mut out = Out::new();
        assert!(matches!(
            csv_json(&b"a\n"[..], b'"', 0, &mut out),
            Err(Fail::Argument(_))
        ));
    }
}
