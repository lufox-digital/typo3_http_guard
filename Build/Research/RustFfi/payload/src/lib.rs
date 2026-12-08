// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! ADR-0020 research prototype: payload transformations behind a C ABI.
//!
//! PHP reads the functions of this file through `FFI::cdef()`; see
//! `http_guard_payload.h` and `README.md`. The transformations themselves
//! are safe Rust in the other modules. This file is the only place that
//! touches memory PHP owns, and the only place with `unsafe`.
//!
//! Rules of the boundary, as in the first prototype:
//!
//! - every exported function returns a status and never unwinds into PHP;
//! - every input comes with its length; nothing is read past it and nothing
//!   is kept after the call returns;
//! - no memory is reserved from a size the caller merely states: a result
//!   grows with the input that was really read, up to a fixed limit, and a
//!   failed reservation is a status;
//! - a result stays in memory of this library behind a checked handle (an
//!   index and a generation, not an address) until the caller frees it.

#![forbid(unsafe_op_in_unsafe_fn)]
#![deny(clippy::undocumented_unsafe_blocks)]

pub mod csv_json;
pub mod emit;
pub mod html_extract;
pub mod json_project;
pub mod json_xml;
pub mod xml_rows;

use emit::{Emit, Fail, FileOut, Out};
use std::cell::RefCell;
use std::panic::{catch_unwind, AssertUnwindSafe};
use std::sync::{Mutex, MutexGuard};

pub const HGP_ABI_VERSION: u32 = 1;

pub const HGP_OK: i32 = 0;
pub const HGP_ERR_INVALID_ARGUMENT: i32 = -1;
pub const HGP_ERR_MALFORMED: i32 = -2;
pub const HGP_ERR_LIMIT: i32 = -3;
pub const HGP_ERR_UNSUPPORTED: i32 = -4;
pub const HGP_ERR_BUFFER_TOO_SMALL: i32 = -5;
pub const HGP_ERR_UNKNOWN_RESULT: i32 = -6;
pub const HGP_ERR_IO: i32 = -7;
pub const HGP_ERR_INTERNAL: i32 = -128;

/// Largest input a transformation reads (1 GiB).
pub const HGP_MAX_INPUT: usize = 1 << 30;
/// Longest element name, key or path.
const MAX_NAME: usize = 4096;
/// Results that may be alive at the same time.
const MAX_RESULTS: usize = 16;

struct Slot {
    generation: u32,
    bytes: Option<Vec<u8>>,
}

static RESULTS: Mutex<Vec<Slot>> = Mutex::new(Vec::new());

thread_local! {
    static LAST_ERROR: RefCell<String> = const { RefCell::new(String::new()) };
}

fn remember(message: &str) {
    LAST_ERROR.with(|last| {
        if let Ok(mut last) = last.try_borrow_mut() {
            last.clear();
            last.push_str(message);
        }
    });
}

fn status(fail: &Fail) -> i32 {
    remember(fail.message());
    match fail {
        Fail::Argument(_) => HGP_ERR_INVALID_ARGUMENT,
        Fail::Malformed(_) => HGP_ERR_MALFORMED,
        Fail::Limit(_) => HGP_ERR_LIMIT,
        Fail::Unsupported(_) => HGP_ERR_UNSUPPORTED,
        Fail::Io(_) => HGP_ERR_IO,
    }
}

fn invalid(message: &str) -> i32 {
    remember(message);
    HGP_ERR_INVALID_ARGUMENT
}

/// A panic must not cross the C boundary: unwinding into PHP is undefined
/// behaviour. Every exported function that can panic runs inside this guard.
fn guarded(operation: impl FnOnce() -> i32) -> i32 {
    catch_unwind(AssertUnwindSafe(operation)).unwrap_or_else(|_| {
        remember("internal error");
        HGP_ERR_INTERNAL
    })
}

fn results() -> Option<MutexGuard<'static, Vec<Slot>>> {
    RESULTS.lock().ok()
}

/// Stores a result and returns its handle: the generation in the upper and
/// the slot index in the lower 32 bits. Generations start at 1, so zero is
/// never a handle.
fn keep(bytes: Vec<u8>) -> Result<u64, i32> {
    let Some(mut slots) = results() else {
        return Err(HGP_ERR_INTERNAL);
    };
    let index = match slots.iter().position(|slot| slot.bytes.is_none()) {
        Some(index) => index,
        None if slots.len() < MAX_RESULTS => {
            slots.push(Slot {
                generation: 0,
                bytes: None,
            });
            slots.len() - 1
        }
        None => {
            remember("too many results are alive; free them first");
            return Err(HGP_ERR_LIMIT);
        }
    };
    let slot = &mut slots[index];
    slot.generation = slot.generation.checked_add(1).unwrap_or(1);
    slot.bytes = Some(bytes);
    Ok((u64::from(slot.generation) << 32) | index as u64)
}

fn slot_of(slots: &mut [Slot], handle: u64) -> Option<&mut Slot> {
    let index = usize::try_from(handle & 0xFFFF_FFFF).ok()?;
    let generation = u32::try_from(handle >> 32).ok()?;
    slots
        .get_mut(index)
        .filter(|slot| slot.generation == generation && slot.bytes.is_some())
}

/// Borrows `length` bytes at `pointer`; `Err` holds the status.
///
/// # Safety
///
/// `pointer` must be null or valid for reads of `length` bytes for the
/// duration of the call.
unsafe fn input<'a>(pointer: *const u8, length: usize) -> Result<&'a [u8], i32> {
    if length == 0 {
        return Ok(&[]);
    }
    if pointer.is_null() {
        return Err(invalid("an input pointer is null"));
    }
    if length > HGP_MAX_INPUT {
        remember("the input is longer than 1 GiB");
        return Err(HGP_ERR_LIMIT);
    }
    // SAFETY: non-null, far below `isize::MAX` and valid per this function's contract.
    Ok(unsafe { std::slice::from_raw_parts(pointer, length) })
}

/// Borrows a short UTF-8 text: an element name, a key, a path.
///
/// # Safety
///
/// As for [`input`].
unsafe fn name<'a>(pointer: *const u8, length: usize) -> Result<&'a str, i32> {
    if length > MAX_NAME {
        return Err(invalid("a name is longer than 4096 bytes"));
    }
    // SAFETY: forwarded contract.
    let bytes = unsafe { input(pointer, length) }?;
    std::str::from_utf8(bytes).map_err(|_| invalid("a name is not UTF-8"))
}

fn writable<T>(target: *mut T) -> bool {
    !target.is_null() && target.is_aligned()
}

/// Stores the outcome of a transformation and reports handle, length and
/// record count.
///
/// # Safety
///
/// `result` and `result_length` must be valid for writes; `rows` must be
/// null or valid for writes.
unsafe fn finish(
    outcome: Result<(Out, u64), Fail>,
    result: *mut u64,
    result_length: *mut usize,
    rows: *mut u64,
) -> i32 {
    let (out, count) = match outcome {
        Ok(done) => done,
        Err(fail) => return status(&fail),
    };
    let bytes = out.into_bytes();
    let length = bytes.len();
    let handle = match keep(bytes) {
        Ok(handle) => handle,
        Err(code) => return code,
    };
    // SAFETY: the callers checked with `writable` that these are non-null
    // and aligned; they are valid for writes per this function's contract.
    unsafe {
        result.write(handle);
        result_length.write(length);
        if !rows.is_null() {
            rows.write(count);
        }
    }
    HGP_OK
}

fn outputs_ok(result: *mut u64, result_length: *mut usize, rows: *mut u64) -> bool {
    writable(result) && writable(result_length) && (rows.is_null() || rows.is_aligned())
}

/// The version of this interface. The adapter refuses any other value.
#[no_mangle]
pub extern "C" fn hgp_abi_version() -> u32 {
    HGP_ABI_VERSION
}

/// Does nothing; measures the fixed cost of a call.
#[no_mangle]
pub extern "C" fn hgp_noop() -> i32 {
    HGP_OK
}

/// Takes a text and reports its length without reading it; measures what
/// passing a PHP string costs.
///
/// # Safety
///
/// `input` must be null or valid for reads of `input_length` bytes; `length`
/// must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_length(
    input_pointer: *const u8,
    input_length: usize,
    length: *mut usize,
) -> i32 {
    guarded(|| {
        if !writable(length) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract.
        let bytes = match unsafe { input(input_pointer, input_length) } {
            Ok(bytes) => bytes,
            Err(code) => return code,
        };
        // SAFETY: checked above; valid for writes per this function's contract.
        unsafe { length.write(bytes.len()) };
        HGP_OK
    })
}

/// Reads every byte of the input and reports the sum; measures what reading
/// a PHP string in place costs.
///
/// # Safety
///
/// `input` must be null or valid for reads of `input_length` bytes; `sum`
/// must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_checksum(
    input_pointer: *const u8,
    input_length: usize,
    sum: *mut u64,
) -> i32 {
    guarded(|| {
        if !writable(sum) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract.
        let bytes = match unsafe { input(input_pointer, input_length) } {
            Ok(bytes) => bytes,
            Err(code) => return code,
        };
        let total = bytes
            .iter()
            .fold(0u64, |total, &byte| total.wrapping_add(u64::from(byte)));
        // SAFETY: checked above; valid for writes per this function's contract.
        unsafe { sum.write(total) };
        HGP_OK
    })
}

/// Copies the input into a result; measures the cost of a result per byte.
///
/// # Safety
///
/// `input` must be null or valid for reads of `input_length` bytes; `result`
/// and `result_length` must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_echo(
    input_pointer: *const u8,
    input_length: usize,
    result: *mut u64,
    result_length: *mut usize,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, std::ptr::null_mut()) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract.
        let bytes = match unsafe { input(input_pointer, input_length) } {
            Ok(bytes) => bytes,
            Err(code) => return code,
        };
        let mut out = Out::new();
        let outcome = out.put(bytes).map(|()| (out, 0));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, std::ptr::null_mut()) }
    })
}

/// Reports where a result is and how long it is. The address stays valid
/// until `hgp_result_free()` is called for this handle.
///
/// # Safety
///
/// `data` and `length` must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_result_data(
    result: u64,
    data: *mut *const u8,
    length: *mut usize,
) -> i32 {
    guarded(|| {
        if !writable(data) || !writable(length) {
            return invalid("an output pointer is null or misaligned");
        }
        let Some(mut slots) = results() else {
            return HGP_ERR_INTERNAL;
        };
        let Some(bytes) = slot_of(&mut slots, result).and_then(|slot| slot.bytes.as_ref()) else {
            return HGP_ERR_UNKNOWN_RESULT;
        };
        // SAFETY: checked above; valid for writes per this function's contract.
        unsafe {
            data.write(bytes.as_ptr());
            length.write(bytes.len());
        }
        HGP_OK
    })
}

/// Copies a result into a buffer of the caller. `length` receives the length
/// of the result also when the buffer is too small.
///
/// # Safety
///
/// `target` must be null or valid for writes of `capacity` bytes; `length`
/// must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_result_copy(
    result: u64,
    target: *mut u8,
    capacity: usize,
    length: *mut usize,
) -> i32 {
    guarded(|| {
        if !writable(length) {
            return invalid("an output pointer is null or misaligned");
        }
        let Some(mut slots) = results() else {
            return HGP_ERR_INTERNAL;
        };
        let Some(bytes) = slot_of(&mut slots, result).and_then(|slot| slot.bytes.as_ref()) else {
            return HGP_ERR_UNKNOWN_RESULT;
        };
        // SAFETY: `target` is valid for `capacity` bytes and `length` for a
        // write per this function's contract.
        unsafe { copy_out(bytes, target, capacity, length) }
    })
}

/// Copies `bytes` to `target` and writes their length to `length`.
///
/// # Safety
///
/// `target` must be null or valid for writes of `capacity` bytes; `length`
/// must be non-null, aligned and valid for writes.
unsafe fn copy_out(bytes: &[u8], target: *mut u8, capacity: usize, length: *mut usize) -> i32 {
    // SAFETY: valid for writes per this function's contract.
    unsafe { length.write(bytes.len()) };
    if bytes.len() > capacity {
        return HGP_ERR_BUFFER_TOO_SMALL;
    }
    if bytes.is_empty() {
        return HGP_OK;
    }
    if target.is_null() {
        return HGP_ERR_INVALID_ARGUMENT;
    }
    // SAFETY: `target` is non-null and valid for `capacity >= bytes.len()`
    // bytes; a result of this library cannot overlap a buffer of the caller.
    unsafe { std::ptr::copy_nonoverlapping(bytes.as_ptr(), target, bytes.len()) };
    HGP_OK
}

/// Releases a result. The handle and every address taken from it are
/// invalid afterwards.
#[no_mangle]
pub extern "C" fn hgp_result_free(result: u64) -> i32 {
    guarded(|| {
        let Some(mut slots) = results() else {
            return HGP_ERR_INTERNAL;
        };
        match slot_of(&mut slots, result) {
            Some(slot) => {
                slot.bytes = None;
                HGP_OK
            }
            None => HGP_ERR_UNKNOWN_RESULT,
        }
    })
}

/// Reports how many results are alive; a caller can assert that it leaks none.
///
/// # Safety
///
/// `count` must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_results_alive(count: *mut usize) -> i32 {
    guarded(|| {
        if !writable(count) {
            return invalid("an output pointer is null or misaligned");
        }
        let Some(slots) = results() else {
            return HGP_ERR_INTERNAL;
        };
        let alive = slots.iter().filter(|slot| slot.bytes.is_some()).count();
        // SAFETY: checked above; valid for writes per this function's contract.
        unsafe { count.write(alive) };
        HGP_OK
    })
}

/// Copies the reason of the last failure on this thread, as UTF-8 text.
///
/// # Safety
///
/// As for [`hgp_result_copy`].
#[no_mangle]
pub unsafe extern "C" fn hgp_last_error(
    target: *mut u8,
    capacity: usize,
    length: *mut usize,
) -> i32 {
    guarded(|| {
        if !writable(length) {
            return HGP_ERR_INVALID_ARGUMENT;
        }
        LAST_ERROR.with(|last| match last.try_borrow() {
            // SAFETY: forwarded contract; `length` was checked above.
            Ok(last) => unsafe { copy_out(last.as_bytes(), target, capacity, length) },
            Err(_) => HGP_ERR_INTERNAL,
        })
    })
}

/// XML to a JSON array of flat objects; see `xml_rows.rs` for the fields.
///
/// # Safety
///
/// Every input pointer must be null or valid for reads of the length that
/// follows it; `result`, `result_length` and `rows` must be null or valid
/// for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_xml_rows(
    xml: *const u8,
    xml_length: usize,
    record: *const u8,
    record_length: usize,
    inherit: *const u8,
    inherit_length: usize,
    result: *mut u64,
    result_length: *mut usize,
    rows: *mut u64,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, rows) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract, for each of the three inputs.
        let inputs = unsafe {
            (
                input(xml, xml_length),
                name(record, record_length),
                name(inherit, inherit_length),
            )
        };
        let (xml, record, inherit) = match inputs {
            (Ok(xml), Ok(record), Ok(inherit)) => (xml, record, inherit),
            (Err(code), _, _) | (_, Err(code), _) | (_, _, Err(code)) => return code,
        };
        let mut out = Out::new();
        let outcome = xml_rows::xml_rows(xml, record, inherit, &mut out).map(|count| (out, count));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, rows) }
    })
}

/// CSV with a header line to JSON; `flags` are `HGP_CSV_*`.
///
/// # Safety
///
/// As for [`hgp_xml_rows`].
#[no_mangle]
pub unsafe extern "C" fn hgp_csv_json(
    csv: *const u8,
    csv_length: usize,
    delimiter: u8,
    flags: u32,
    result: *mut u64,
    result_length: *mut usize,
    rows: *mut u64,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, rows) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract.
        let csv = match unsafe { input(csv, csv_length) } {
            Ok(csv) => csv,
            Err(code) => return code,
        };
        let mut out = Out::new();
        let outcome = csv_json::csv_json(csv, delimiter, flags, &mut out).map(|count| (out, count));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, rows) }
    })
}

#[cfg(unix)]
fn path(bytes: &str) -> &std::path::Path {
    std::path::Path::new(bytes)
}

fn csv_file(source: &str, target: &str, delimiter: u8, flags: u32) -> Result<(u64, u64), Fail> {
    if source.is_empty() || target.is_empty() || source.contains('\0') || target.contains('\0') {
        return Err(Fail::Argument("a path is empty or holds a NUL byte".into()));
    }
    #[cfg(not(unix))]
    {
        let _ = (delimiter, flags);
        Err(Fail::Unsupported(
            "file paths are implemented for Unix only".into(),
        ))
    }
    #[cfg(unix)]
    {
        let reader = std::fs::File::open(path(source))
            .map_err(|error| Fail::Io(format!("cannot open the source file: {error}")))?;
        let writer = std::fs::File::create(path(target))
            .map_err(|error| Fail::Io(format!("cannot create the target file: {error}")))?;
        let mut out = FileOut::new(writer);
        let rows = csv_json::csv_json(reader, delimiter, flags | csv_json::FLAG_NDJSON, &mut out)?;
        Ok((rows, out.finish()?))
    }
}

/// CSV file to NDJSON file; memory grows with the longest record. Opens both
/// paths itself: `open_basedir` and PHP stream wrappers do not apply.
///
/// # Safety
///
/// Both paths must be null or valid for reads of their lengths; `rows` and
/// `bytes` must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_csv_file_ndjson(
    source: *const u8,
    source_length: usize,
    target: *const u8,
    target_length: usize,
    delimiter: u8,
    flags: u32,
    rows: *mut u64,
    bytes: *mut u64,
) -> i32 {
    guarded(|| {
        if !writable(rows) || !writable(bytes) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract, for both paths.
        let paths = unsafe { (name(source, source_length), name(target, target_length)) };
        let (source, target) = match paths {
            (Ok(source), Ok(target)) => (source, target),
            (Err(code), _) | (_, Err(code)) => return code,
        };
        match csv_file(source, target, delimiter, flags) {
            Ok((count, written)) => {
                // SAFETY: checked above; valid for writes per this function's contract.
                unsafe {
                    rows.write(count);
                    bytes.write(written);
                }
                HGP_OK
            }
            Err(fail) => status(&fail),
        }
    })
}

/// Keeps named fields of the objects of a JSON array; see `json_project.rs`.
///
/// # Safety
///
/// As for [`hgp_xml_rows`].
#[no_mangle]
pub unsafe extern "C" fn hgp_json_project(
    json: *const u8,
    json_length: usize,
    key: *const u8,
    key_length: usize,
    fields: *const u8,
    fields_length: usize,
    result: *mut u64,
    result_length: *mut usize,
    rows: *mut u64,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, rows) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract, for each of the three inputs.
        let inputs = unsafe {
            (
                input(json, json_length),
                name(key, key_length),
                name(fields, fields_length),
            )
        };
        let (json, key, fields) = match inputs {
            (Ok(json), Ok(key), Ok(fields)) => (json, key, fields),
            (Err(code), _, _) | (_, Err(code), _) | (_, _, Err(code)) => return code,
        };
        let mut out = Out::new();
        let outcome =
            json_project::json_project(json, key, fields, &mut out).map(|count| (out, count));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, rows) }
    })
}

/// A JSON array of flat objects to an XML document; see `json_xml.rs`.
///
/// # Safety
///
/// As for [`hgp_xml_rows`].
#[no_mangle]
pub unsafe extern "C" fn hgp_json_to_xml(
    json: *const u8,
    json_length: usize,
    root: *const u8,
    root_length: usize,
    record: *const u8,
    record_length: usize,
    result: *mut u64,
    result_length: *mut usize,
    rows: *mut u64,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, rows) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract, for each of the three inputs.
        let inputs = unsafe {
            (
                input(json, json_length),
                name(root, root_length),
                name(record, record_length),
            )
        };
        let (json, root, record) = match inputs {
            (Ok(json), Ok(root), Ok(record)) => (json, root, record),
            (Err(code), _, _) | (_, Err(code), _) | (_, _, Err(code)) => return code,
        };
        let mut out = Out::new();
        let outcome = json_xml::json_to_xml(json, root, record, &mut out).map(|count| (out, count));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, rows) }
    })
}

/// Title, links and visible text length of an HTML page as a JSON object;
/// see `html_extract.rs`.
///
/// # Safety
///
/// `html` must be null or valid for reads of `html_length` bytes; `result`
/// and `result_length` must be null or valid for writes.
#[no_mangle]
pub unsafe extern "C" fn hgp_html_extract(
    html: *const u8,
    html_length: usize,
    result: *mut u64,
    result_length: *mut usize,
) -> i32 {
    guarded(|| {
        if !outputs_ok(result, result_length, std::ptr::null_mut()) {
            return invalid("an output pointer is null or misaligned");
        }
        // SAFETY: forwarded contract.
        let html = match unsafe { input(html, html_length) } {
            Ok(html) => html,
            Err(code) => return code,
        };
        let mut out = Out::new();
        let outcome = html_extract::html_extract(html, &mut out).map(|()| (out, 0));
        // SAFETY: the output pointers were checked above.
        unsafe { finish(outcome, result, result_length, std::ptr::null_mut()) }
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The table of results belongs to the process, and the test harness runs
    /// tests on several threads. A test that fills the table would make the
    /// others fail with the status "limit", so every test holds this lock.
    static SERIAL: Mutex<()> = Mutex::new(());

    fn serial() -> MutexGuard<'static, ()> {
        SERIAL
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
    }

    fn take(handle: u64) -> Vec<u8> {
        let mut data: *const u8 = std::ptr::null();
        let mut length = 0usize;
        // SAFETY: both pointers refer to live local variables.
        let located = unsafe { hgp_result_data(handle, &mut data, &mut length) };
        assert_eq!(located, HGP_OK);
        let mut copy = vec![0u8; length];
        let mut copied = 0usize;
        // SAFETY: `copy` has `length` bytes; `copied` is a live local variable.
        let code = unsafe { hgp_result_copy(handle, copy.as_mut_ptr(), copy.len(), &mut copied) };
        assert_eq!((code, copied), (HGP_OK, length));
        // SAFETY: the library reported `length` readable bytes at `data`,
        // valid until the result is freed below.
        let borrowed = unsafe { std::slice::from_raw_parts(data, length) };
        assert_eq!(borrowed, &copy[..]);
        assert_eq!(hgp_result_free(handle), HGP_OK);
        assert_eq!(hgp_result_free(handle), HGP_ERR_UNKNOWN_RESULT);
        copy
    }

    #[test]
    fn results_are_handed_out_copied_and_freed() {
        let _serial = serial();
        let input = b"<r><i a='1'><b>x</b></i></r>";
        let (mut handle, mut length, mut rows) = (0u64, 0usize, 0u64);
        // SAFETY: all pointers refer to live buffers and local variables.
        let code = unsafe {
            hgp_xml_rows(
                input.as_ptr(),
                input.len(),
                b"i".as_ptr(),
                1,
                std::ptr::null(),
                0,
                &mut handle,
                &mut length,
                &mut rows,
            )
        };
        assert_eq!(code, HGP_OK);
        assert_eq!(rows, 1);
        assert_ne!(handle, 0);
        assert_eq!(take(handle), br#"[{"@a":"1","b":"x"}]"#.to_vec());

        let mut small = [0u8; 2];
        let mut needed = 0usize;
        // SAFETY: as above.
        unsafe {
            assert_eq!(
                hgp_echo(b"hello".as_ptr(), 5, &mut handle, &mut length),
                HGP_OK
            );
            assert_eq!(
                hgp_result_copy(handle, small.as_mut_ptr(), small.len(), &mut needed),
                HGP_ERR_BUFFER_TOO_SMALL
            );
        }
        assert_eq!(needed, 5);
        assert_eq!(take(handle), b"hello".to_vec());
    }

    #[test]
    fn failures_are_statuses_with_a_reason() {
        let _serial = serial();
        let (mut handle, mut length, mut rows) = (0u64, 0usize, 0u64);
        // SAFETY: all pointers refer to live buffers and local variables, or are null on purpose.
        unsafe {
            assert_eq!(
                hgp_xml_rows(
                    b"<a>".as_ptr(),
                    3,
                    b"a".as_ptr(),
                    1,
                    std::ptr::null(),
                    0,
                    &mut handle,
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_MALFORMED
            );
            let mut reason = [0u8; 128];
            let mut reason_length = 0usize;
            assert_eq!(
                hgp_last_error(reason.as_mut_ptr(), reason.len(), &mut reason_length),
                HGP_OK
            );
            assert_eq!(
                &reason[..reason_length],
                b"the document ends inside an element"
            );
            assert_eq!(
                hgp_xml_rows(
                    std::ptr::null(),
                    3,
                    b"a".as_ptr(),
                    1,
                    std::ptr::null(),
                    0,
                    &mut handle,
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hgp_xml_rows(
                    b"<a/>".as_ptr(),
                    4,
                    b"a".as_ptr(),
                    1,
                    std::ptr::null(),
                    0,
                    std::ptr::null_mut(),
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hgp_csv_json(
                    b"a\n1\n".as_ptr(),
                    4,
                    b'"',
                    0,
                    &mut handle,
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hgp_json_project(
                    b"[1]".as_ptr(),
                    3,
                    std::ptr::null(),
                    0,
                    b"[\"a\"]".as_ptr(),
                    5,
                    &mut handle,
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_MALFORMED
            );
            assert_eq!(
                hgp_json_to_xml(
                    b"[{\"a\":[]}]".as_ptr(),
                    10,
                    b"rows".as_ptr(),
                    4,
                    b"row".as_ptr(),
                    3,
                    &mut handle,
                    &mut length,
                    &mut rows
                ),
                HGP_ERR_MALFORMED
            );
        }
        assert_eq!(hgp_result_free(0), HGP_ERR_UNKNOWN_RESULT);
        assert_eq!(hgp_result_free(u64::MAX), HGP_ERR_UNKNOWN_RESULT);
    }

    #[test]
    fn the_table_of_results_is_bounded() {
        let _serial = serial();
        let mut handles = Vec::new();
        let (mut handle, mut length) = (0u64, 0usize);
        let mut refused = false;
        for _ in 0..=MAX_RESULTS {
            // SAFETY: all pointers refer to live buffers and local variables.
            match unsafe { hgp_echo(b"x".as_ptr(), 1, &mut handle, &mut length) } {
                HGP_OK => handles.push(handle),
                HGP_ERR_LIMIT => refused = true,
                other => panic!("unexpected status {other}"),
            }
        }
        assert!(refused);
        for handle in handles {
            assert_eq!(hgp_result_free(handle), HGP_OK);
        }
    }

    #[test]
    fn a_csv_file_becomes_an_ndjson_file() {
        let _serial = serial();
        let directory = std::env::temp_dir();
        let source = directory.join(format!("hgp-test-{}.csv", std::process::id()));
        let target = directory.join(format!("hgp-test-{}.ndjson", std::process::id()));
        std::fs::write(&source, "id;name\n1;\"a;b\"\n2;c\n").unwrap();
        let (source_text, target_text) = (source.to_str().unwrap(), target.to_str().unwrap());
        let (mut rows, mut bytes) = (0u64, 0u64);
        // SAFETY: all pointers refer to live buffers and local variables.
        let code = unsafe {
            hgp_csv_file_ndjson(
                source_text.as_ptr(),
                source_text.len(),
                target_text.as_ptr(),
                target_text.len(),
                b';',
                0,
                &mut rows,
                &mut bytes,
            )
        };
        assert_eq!(code, HGP_OK);
        let written = std::fs::read_to_string(&target).unwrap();
        assert_eq!(
            written,
            "{\"id\":\"1\",\"name\":\"a;b\"}\n{\"id\":\"2\",\"name\":\"c\"}\n"
        );
        assert_eq!((rows, bytes), (2, written.len() as u64));
        // SAFETY: as above.
        let missing = unsafe {
            hgp_csv_file_ndjson(
                b"/nonexistent/x".as_ptr(),
                14,
                target_text.as_ptr(),
                target_text.len(),
                b';',
                0,
                &mut rows,
                &mut bytes,
            )
        };
        assert_eq!(missing, HGP_ERR_IO);
        std::fs::remove_file(source).unwrap();
        std::fs::remove_file(target).unwrap();
    }
}
