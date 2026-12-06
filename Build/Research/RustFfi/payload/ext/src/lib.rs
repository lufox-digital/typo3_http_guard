// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! ADR-0020 research: the XML and CSV readers of the payload prototype as a
//! PHP extension that builds PHP arrays directly, without JSON text in
//! between. It is loaded with `php -d extension=<path>` for the comparison
//! and is not part of the extension `nr_http_guard`.
//!
//! The readers are the same code as behind the C ABI; only the receiver of
//! the records differs. Key strings are created once per document and
//! shared between the rows, values are created per field.
//!
//! Limits of this vehicle:
//!
//! * The arrays are allocated by PHP's allocator and count against
//!   `memory_limit`. When the limit is reached PHP leaves through `longjmp`
//!   across the Rust frames; nothing here guards against that.
//! * The bindings are generated from the PHP headers of the build machine;
//!   the binary fits one PHP minor version and one thread model.

#![forbid(unsafe_code)]

use ext_php_rs::binary_slice::BinarySlice;
use ext_php_rs::boxed::ZBox;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr};
use http_guard_payload::csv_json::csv_records;
use http_guard_payload::emit::{Fail, Records};
use http_guard_payload::xml_rows::xml_records;
use std::collections::HashMap;
use std::panic::{catch_unwind, AssertUnwindSafe};

/// A PHP array key. PHP stores a key that is a canonical decimal integer as
/// an integer; an array with the string key "7" could not be read from PHP.
enum Key {
    Index(i64),
    Name(ZBox<ZendStr>),
}

fn key(name: &str) -> Key {
    match name.parse::<i64>() {
        Ok(index) if index.to_string() == name => Key::Index(index),
        _ => Key::Name(ZendStr::new(name, false)),
    }
}

fn building(error: impl std::fmt::Display) -> Fail {
    Fail::Limit(format!("cannot build the PHP array: {error}"))
}

/// Builds a list of string maps.
struct PhpRows {
    rows: ZBox<ZendHashTable>,
    row: Option<ZBox<ZendHashTable>>,
    known: Vec<Key>,
    named: HashMap<Box<str>, Key>,
    /// Size of the largest row so far: the next row is created with room for
    /// as many fields.
    width: u32,
}

impl PhpRows {
    fn new() -> Self {
        PhpRows {
            rows: ZendHashTable::new(),
            row: None,
            known: Vec::new(),
            named: HashMap::new(),
            width: 8,
        }
    }
}

fn set(row: Option<&mut ZBox<ZendHashTable>>, key: Option<&Key>, value: &str) -> Result<(), Fail> {
    let (Some(row), Some(key)) = (row, key) else {
        return Err(Fail::Argument("a field outside a record".into()));
    };
    match key {
        Key::Index(index) => row.insert_at_index(*index, value),
        Key::Name(name) => row.insert(name, value),
    }
    .map_err(building)
}

impl Records for PhpRows {
    fn keys(&mut self, known: &[&str]) -> Result<(), Fail> {
        self.known = known.iter().map(|name| key(name)).collect();
        Ok(())
    }

    fn start(&mut self) -> Result<(), Fail> {
        self.row = Some(ZendHashTable::with_capacity(self.width));
        Ok(())
    }

    fn known(&mut self, slot: usize, value: &str) -> Result<(), Fail> {
        set(self.row.as_mut(), self.known.get(slot), value)
    }

    fn named(&mut self, name: &str, value: &str) -> Result<(), Fail> {
        if !self.named.contains_key(name) {
            self.named.insert(name.into(), key(name));
        }
        set(self.row.as_mut(), self.named.get(name), value)
    }

    fn end(&mut self) -> Result<(), Fail> {
        let Some(row) = self.row.take() else {
            return Err(Fail::Argument("a record ends that never started".into()));
        };
        self.width = self.width.max(u32::try_from(row.len()).unwrap_or(u32::MAX));
        self.rows.push(row).map_err(building)
    }

    fn finish(&mut self) -> Result<(), Fail> {
        Ok(())
    }
}

/// Runs a reader and turns a refusal or a panic into a PHP exception; no
/// panic may unwind into PHP.
fn rows(read: impl FnOnce(&mut PhpRows) -> Result<u64, Fail>) -> PhpResult<ZBox<ZendHashTable>> {
    let outcome = catch_unwind(AssertUnwindSafe(|| {
        let mut rows = PhpRows::new();
        read(&mut rows).map(|_| rows.rows)
    }));
    match outcome {
        Ok(Ok(rows)) => Ok(rows),
        Ok(Err(fail)) => Err(PhpException::from_message(fail.message().to_owned())),
        Err(_) => Err(PhpException::from_message(
            "internal error in the payload extension".to_owned(),
        )),
    }
}

/// One array per element named `$record`; see `xml_rows` of the prototype.
///
/// @param string $xml     the document, UTF-8
/// @param string $record  name of the record element
/// @param string $inherit comma separated `element@attribute` and `element/child` items
///
/// @return list<array<string, string>>
#[php_function]
pub fn hgp_ext_xml_rows(
    xml: BinarySlice<u8>,
    record: &str,
    inherit: &str,
) -> PhpResult<ZBox<ZendHashTable>> {
    rows(|out| xml_records(*xml, record, inherit, out))
}

/// One array per CSV record after the header line; see `csv_json` of the
/// prototype.
///
/// @param string $csv       the table, UTF-8
/// @param string $delimiter one ASCII character
///
/// @return list<array<string, string>>
#[php_function]
pub fn hgp_ext_csv_rows(csv: BinarySlice<u8>, delimiter: &str) -> PhpResult<ZBox<ZendHashTable>> {
    let [delimiter] = delimiter.as_bytes() else {
        return Err(PhpException::from_message(
            "The delimiter must be one byte.".to_owned(),
        ));
    };
    rows(|out| csv_records(*csv, *delimiter, false, out))
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(hgp_ext_xml_rows))
        .function(wrap_function!(hgp_ext_csv_rows))
}
