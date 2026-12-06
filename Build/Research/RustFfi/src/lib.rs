// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Research prototype for ADR-0020: selected HTTP Guard primitives behind a
//! C ABI, to measure what PHP FFI would gain or cost.
//!
//! This crate is not part of the extension. Nothing in the shipped package
//! builds or loads it. The PHP kernel remains the only reference; the
//! differential benchmark next to this crate compares both on every run.
//!
//! Boundary rules of this prototype:
//!
//! * No function unwinds into the caller. Nine of the twelve functions
//!   return a status; a caught panic becomes [`HG_ERR_INTERNAL`] and
//!   invalidates the classifier it happened in. `hg_classifier_new` returns
//!   a handle, or 0 when it fails. `hg_abi_version` and `hg_noop` cannot
//!   fail and are not guarded.
//! * The batch call reserves four bytes per stated address for its result.
//!   It does so only for a known handle and after the caller has stated an
//!   output buffer of at least that size, and it reports a refused
//!   reservation as [`HG_ERR_INTERNAL`]. A caller that states a count and a
//!   capacity it does not own breaks the contract of the call: the library
//!   cannot detect that, reserves the memory and reads past the caller's
//!   input. Allocations for data that was actually passed in use Rust's
//!   default allocator, which ends the process when the system has no
//!   memory left.
//! * The library owns no memory that the caller frees. Callers pass buffers
//!   with explicit lengths; classifiers are named by checked integer handles
//!   instead of pointers, so a stale handle is not a use-after-free. It is not
//!   always refused: handles are predictable (the first is 0x100000000), the
//!   32-bit generation of a slot wraps after 2^32 - 1 creations in that slot,
//!   and the table of handles is a static of the library, so after an unload
//!   and a second load an old handle can name a new classifier. What was not
//!   released before an unload stays allocated.
//! * Only this file contains `unsafe`; the logic modules forbid it.

#![forbid(unsafe_op_in_unsafe_fn)]
#![deny(clippy::undocumented_unsafe_blocks)]

mod aggregate;
mod classifier;
mod dns;

use std::panic::{catch_unwind, AssertUnwindSafe};
use std::sync::Mutex;

use classifier::{Address, Classification, Classifier, ClassifierError};

/// Version of the C ABI declared in `http_guard_native.h`.
pub const HG_ABI_VERSION: u32 = 1;

pub const HG_OK: i32 = 0;
/// `hg_dns_decode`: the response is truncated and carries no records.
pub const HG_TRUNCATED: i32 = 1;
/// A null pointer, an impossible length, an unknown handle or a bad rule.
pub const HG_ERR_INVALID_ARGUMENT: i32 = -1;
/// Address text that the PHP kernel rejects with `invalid_target`.
pub const HG_ERR_INVALID_TARGET: i32 = -2;
/// A response that the PHP codec rejects with `resolution_unverified`.
pub const HG_ERR_RESOLUTION_UNVERIFIED: i32 = -3;
/// A response that the PHP codec rejects with `resolution_limit`.
pub const HG_ERR_RESOLUTION_LIMIT: i32 = -4;
/// The output buffer is too small; the required length is reported.
pub const HG_ERR_BUFFER_TOO_SMALL: i32 = -5;
/// A classifier was used before sealing or changed after sealing.
pub const HG_ERR_STATE: i32 = -6;
/// A caught panic, a poisoned lock, a refused memory reservation or a result
/// that does not fit the ABI. Callers must treat it as a denial.
pub const HG_ERR_INTERNAL: i32 = -128;

const MAX_CLASSIFIERS: usize = 16;

/// Result of one classification, written into caller-owned memory.
#[repr(C)]
pub struct HgClassification {
    pub class_id: u32,
    /// 4 or 6 after normalization of IPv4-mapped IPv6.
    pub family: u8,
    pub is_public: u8,
    pub endpoint_exceptable: u8,
    pub hard_denied: u8,
    pub canonical_len: u8,
    /// Canonical address text, not NUL-terminated.
    pub canonical: [u8; 47],
}

struct Slot {
    generation: u32,
    classifier: Option<Classifier>,
}

static CLASSIFIERS: Mutex<Vec<Slot>> = Mutex::new(Vec::new());

fn guarded(operation: impl FnOnce() -> i32) -> i32 {
    catch_unwind(AssertUnwindSafe(operation)).unwrap_or(HG_ERR_INTERNAL)
}

fn status(error: ClassifierError) -> i32 {
    match error {
        ClassifierError::InvalidArgument => HG_ERR_INVALID_ARGUMENT,
        ClassifierError::InvalidTarget => HG_ERR_INVALID_TARGET,
        ClassifierError::State => HG_ERR_STATE,
    }
}

/// Runs `operation` on the classifier that `handle` names.
///
/// A panic inside `operation` is caught while the lock is held, so the lock
/// is not poisoned. The classifier may be half-changed at that point; it is
/// dropped and its handle becomes invalid. Other classifiers stay usable.
/// A lock that is poisoned nevertheless stays poisoned: every later call
/// then fails with [`HG_ERR_INTERNAL`] until the process ends.
fn with_classifier(handle: u64, operation: impl FnOnce(&mut Classifier) -> i32) -> i32 {
    let Ok(mut slots) = CLASSIFIERS.lock() else {
        return HG_ERR_INTERNAL;
    };
    let Ok(index) = usize::try_from(handle & 0xFFFF_FFFF) else {
        return HG_ERR_INVALID_ARGUMENT;
    };
    let Some(slot) = slots.get_mut(index) else {
        return HG_ERR_INVALID_ARGUMENT;
    };
    if u64::from(slot.generation) != handle >> 32 {
        return HG_ERR_INVALID_ARGUMENT;
    }
    let Some(classifier) = slot.classifier.as_mut() else {
        return HG_ERR_INVALID_ARGUMENT;
    };
    match catch_unwind(AssertUnwindSafe(|| operation(classifier))) {
        Ok(code) => code,
        Err(_) => {
            slot.classifier = None;
            HG_ERR_INTERNAL
        }
    }
}

/// Borrows a caller-owned input buffer.
///
/// # Safety
///
/// If `length` is not zero, `pointer` must be valid for reads of `length`
/// bytes for the whole call and the memory must not be written meanwhile.
unsafe fn input<'a>(pointer: *const u8, length: usize) -> Option<&'a [u8]> {
    if length == 0 {
        return Some(&[]);
    }
    if pointer.is_null() || isize::try_from(length).is_err() {
        return None;
    }
    // SAFETY: non-null, within `isize::MAX` and valid per this function's contract.
    Some(unsafe { std::slice::from_raw_parts(pointer, length) })
}

/// Copies `bytes` into a caller-owned output buffer and reports the length.
///
/// # Safety
///
/// `length` must be valid for one write. If `capacity` is not zero, `target`
/// must be valid for writes of `capacity` bytes and must not overlap `bytes`.
unsafe fn output(bytes: &[u8], target: *mut u8, capacity: usize, length: *mut usize) -> i32 {
    if length.is_null() || !length.is_aligned() {
        return HG_ERR_INVALID_ARGUMENT;
    }
    // SAFETY: non-null, aligned and valid for one write per this function's contract.
    unsafe { length.write(bytes.len()) };
    if bytes.len() > capacity {
        return HG_ERR_BUFFER_TOO_SMALL;
    }
    if bytes.is_empty() {
        return HG_OK;
    }
    if target.is_null() {
        return HG_ERR_INVALID_ARGUMENT;
    }
    // SAFETY: `target` is non-null and valid for `capacity >= bytes.len()` bytes
    // that do not overlap `bytes`, per this function's contract.
    unsafe { std::ptr::copy_nonoverlapping(bytes.as_ptr(), target, bytes.len()) };
    HG_OK
}

fn flags(classification: &Classification) -> u32 {
    u32::from(classification.is_public)
        | u32::from(classification.endpoint_exceptable) << 1
        | u32::from(classification.hard_denied) << 2
}

/// Returns the ABI version, so a caller can refuse a mismatching binary.
#[no_mangle]
pub extern "C" fn hg_abi_version() -> u32 {
    HG_ABI_VERSION
}

/// Returns its argument. It measures the bare cost of crossing the boundary.
#[no_mangle]
pub extern "C" fn hg_noop(value: i32) -> i32 {
    value
}

/// Creates an empty classifier and returns its handle, or 0 on failure.
#[no_mangle]
pub extern "C" fn hg_classifier_new() -> u64 {
    catch_unwind(|| {
        let Ok(mut slots) = CLASSIFIERS.lock() else {
            return 0;
        };
        let index = match slots.iter().position(|slot| slot.classifier.is_none()) {
            Some(index) => index,
            None if slots.len() < MAX_CLASSIFIERS => {
                slots.push(Slot {
                    generation: 0,
                    classifier: None,
                });
                slots.len() - 1
            }
            None => return 0,
        };
        let Some(slot) = slots.get_mut(index) else {
            return 0;
        };
        slot.generation = slot.generation.wrapping_add(1).max(1);
        slot.classifier = Some(Classifier::default());
        u64::from(slot.generation) << 32 | u64::try_from(index).unwrap_or(0)
    })
    .unwrap_or(0)
}

/// Releases a classifier. Its handle is invalid afterwards.
#[no_mangle]
pub extern "C" fn hg_classifier_free(handle: u64) -> i32 {
    guarded(|| {
        let Ok(mut slots) = CLASSIFIERS.lock() else {
            return HG_ERR_INTERNAL;
        };
        let Ok(index) = usize::try_from(handle & 0xFFFF_FFFF) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        match slots.get_mut(index) {
            Some(slot)
                if slot.classifier.is_some() && u64::from(slot.generation) == handle >> 32 =>
            {
                slot.classifier = None;
                HG_OK
            }
            _ => HG_ERR_INVALID_ARGUMENT,
        }
    })
}

/// Adds one rule: a packed network of 4 or 16 bytes without host bits, its
/// prefix length, a caller-assigned class identifier from 2 to 65535, and
/// whether a bound endpoint may ever reach the class.
///
/// A 16-byte network inside ::ffff:0:0/96 is an invalid argument: addresses
/// in that prefix are classified as IPv4, so the rule could never match.
/// The caller passes such a network with its four IPv4 bytes instead.
///
/// # Safety
///
/// `network` must be valid for reads of `network_len` bytes.
#[no_mangle]
pub unsafe extern "C" fn hg_classifier_add_rule(
    handle: u64,
    network: *const u8,
    network_len: usize,
    prefix: u32,
    class_id: u32,
    endpoint_exceptable: u32,
) -> i32 {
    guarded(|| {
        // SAFETY: forwarded from this function's contract.
        let Some(network) = (unsafe { input(network, network_len) }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        with_classifier(handle, |classifier| {
            match classifier.add_rule(network, prefix, class_id, endpoint_exceptable != 0) {
                Ok(()) => HG_OK,
                Err(error) => status(error),
            }
        })
    })
}

/// Adds one allocated global-unicast IPv6 prefix (16 packed bytes).
///
/// # Safety
///
/// `network` must be valid for reads of `network_len` bytes.
#[no_mangle]
pub unsafe extern "C" fn hg_classifier_add_allocated(
    handle: u64,
    network: *const u8,
    network_len: usize,
    prefix: u32,
) -> i32 {
    guarded(|| {
        // SAFETY: forwarded from this function's contract.
        let Some(network) = (unsafe { input(network, network_len) }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        with_classifier(handle, |classifier| {
            match classifier.add_allocated(network, prefix) {
                Ok(()) => HG_OK,
                Err(error) => status(error),
            }
        })
    })
}

/// Freezes the rule tables. Lookups require a sealed classifier.
#[no_mangle]
pub extern "C" fn hg_classifier_seal(handle: u64) -> i32 {
    guarded(|| {
        with_classifier(handle, |classifier| match classifier.seal() {
            Ok(()) => HG_OK,
            Err(error) => status(error),
        })
    })
}

fn classify(
    handle: u64,
    address: Result<Address, ClassifierError>,
    out: *mut HgClassification,
) -> i32 {
    if out.is_null() || !out.is_aligned() {
        return HG_ERR_INVALID_ARGUMENT;
    }
    let address = match address {
        Ok(address) => address,
        Err(error) => return status(error),
    };
    with_classifier(handle, |classifier| {
        let classification = match classifier.classify(&address) {
            Ok(classification) => classification,
            Err(error) => return status(error),
        };
        let text = address.canonical();
        // The longest canonical text has 39 bytes. A text that did not fit
        // its buffer is refused instead of being returned cut off.
        if !text.is_complete() {
            return HG_ERR_INTERNAL;
        }
        let text = text.as_bytes();
        let mut canonical = [0u8; 47];
        let Ok(canonical_len) = u8::try_from(text.len()) else {
            return HG_ERR_INTERNAL;
        };
        let Some(target) = canonical.get_mut(..text.len()) else {
            return HG_ERR_INTERNAL;
        };
        target.copy_from_slice(text);
        let result = HgClassification {
            class_id: classification.class_id,
            family: classification.family,
            is_public: u8::from(classification.is_public),
            endpoint_exceptable: u8::from(classification.endpoint_exceptable),
            hard_denied: u8::from(classification.hard_denied),
            canonical_len,
            canonical,
        };
        // SAFETY: `out` is non-null and aligned (checked above) and valid for
        // one write per the contract of the exported callers.
        unsafe { out.write(result) };
        HG_OK
    })
}

/// Classifies address text exactly as `AddressClassifier::classify()` does.
///
/// # Safety
///
/// `text` must be valid for reads of `text_len` bytes and `out` for one write.
#[no_mangle]
pub unsafe extern "C" fn hg_classify_text(
    handle: u64,
    text: *const u8,
    text_len: usize,
    out: *mut HgClassification,
) -> i32 {
    guarded(|| {
        // SAFETY: forwarded from this function's contract.
        let Some(text) = (unsafe { input(text, text_len) }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        classify(handle, Address::parse(text), out)
    })
}

/// Classifies a packed address of 4 or 16 bytes.
///
/// # Safety
///
/// `address` must be valid for reads of `address_len` bytes and `out` for one
/// write.
#[no_mangle]
pub unsafe extern "C" fn hg_classify_packed(
    handle: u64,
    address: *const u8,
    address_len: usize,
    out: *mut HgClassification,
) -> i32 {
    guarded(|| {
        // SAFETY: forwarded from this function's contract.
        let Some(address) = (unsafe { input(address, address_len) }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        classify(handle, Address::from_packed(address), out)
    })
}

/// Classifies `count` packed addresses of `address_len` bytes each. For every
/// address four bytes are written: the class identifier (u16, little endian),
/// the flags (bit 0 public, bit 1 endpoint exceptable, bit 2 hard denied) and
/// the family.
///
/// The handle and the output capacity are checked before the addresses are
/// read and before memory is reserved. An unknown handle is an invalid
/// argument whatever `count` says; a buffer that is too small reports the
/// required length. With a sufficient `out_capacity` the call reserves
/// `4 * count` bytes for its result; a reservation that the allocator
/// refuses is an internal failure.
///
/// # Safety
///
/// `out_len` must be valid for one write. For a known handle and a
/// sufficient `out_capacity`, `addresses` must be valid for reads of
/// `address_len * count` bytes and `out` for writes of `out_capacity` bytes.
#[no_mangle]
pub unsafe extern "C" fn hg_classify_packed_batch(
    handle: u64,
    addresses: *const u8,
    address_len: usize,
    count: usize,
    out: *mut u8,
    out_capacity: usize,
    out_len: *mut usize,
) -> i32 {
    guarded(|| {
        if address_len != 4 && address_len != 16 {
            return HG_ERR_INVALID_ARGUMENT;
        }
        let (Some(total), Some(needed)) = (address_len.checked_mul(count), count.checked_mul(4))
        else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        if out_len.is_null() || !out_len.is_aligned() {
            return HG_ERR_INVALID_ARGUMENT;
        }
        with_classifier(handle, |classifier| {
            if needed > out_capacity {
                // SAFETY: non-null and aligned (checked above) and valid for
                // one write per this function's contract.
                unsafe { out_len.write(needed) };
                return HG_ERR_BUFFER_TOO_SMALL;
            }
            // SAFETY: forwarded from this function's contract; the handle is
            // known and the caller's buffer holds `needed` bytes.
            let Some(addresses) = (unsafe { input(addresses, total) }) else {
                return HG_ERR_INVALID_ARGUMENT;
            };
            let mut result: Vec<u8> = Vec::new();
            if result.try_reserve_exact(needed).is_err() {
                return HG_ERR_INTERNAL;
            }
            for packed in addresses.chunks_exact(address_len) {
                let classification = match Address::from_packed(packed)
                    .and_then(|address| classifier.classify(&address))
                {
                    Ok(classification) => classification,
                    Err(error) => return status(error),
                };
                // `hg_classifier_add_rule` refuses larger identifiers.
                let Ok(class_id) = u16::try_from(classification.class_id) else {
                    return HG_ERR_INTERNAL;
                };
                result.extend_from_slice(&class_id.to_le_bytes());
                result.push(u8::try_from(flags(&classification)).unwrap_or(u8::MAX));
                result.push(classification.family);
            }
            // SAFETY: forwarded from this function's contract; `result` is a
            // private allocation and cannot overlap the caller's buffer.
            unsafe { output(&result, out, out_capacity, out_len) }
        })
    })
}

/// Decodes a DNS response as `DnsPacketCodec::decode()` does. On `HG_OK` the
/// records are written in the format documented in `http_guard_native.h`.
///
/// # Safety
///
/// `packet` and `fqdn` must be valid for reads of their lengths, `out` for
/// writes of `out_capacity` bytes and `out_len` for one write.
#[no_mangle]
pub unsafe extern "C" fn hg_dns_decode(
    packet: *const u8,
    packet_len: usize,
    id: i64,
    fqdn: *const u8,
    fqdn_len: usize,
    qtype: i64,
    out: *mut u8,
    out_capacity: usize,
    out_len: *mut usize,
) -> i32 {
    guarded(|| {
        // SAFETY: forwarded from this function's contract.
        let (Some(packet), Some(fqdn)) = (unsafe { input(packet, packet_len) }, unsafe {
            input(fqdn, fqdn_len)
        }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        match dns::decode(packet, id, fqdn, qtype) {
            Ok(dns::Decoded::Truncated) => HG_TRUNCATED,
            // SAFETY: forwarded from this function's contract; `records` is a
            // private allocation and cannot overlap the caller's buffer.
            Ok(dns::Decoded::Records(records)) => unsafe {
                output(&records, out, out_capacity, out_len)
            },
            Err(dns::DnsError::Unverified) => HG_ERR_RESOLUTION_UNVERIFIED,
            Err(dns::DnsError::Limit) => HG_ERR_RESOLUTION_LIMIT,
        }
    })
}

/// Counts identical non-empty lines and writes the `top` most frequent as
/// `count<TAB>line<LF>`.
///
/// # Safety
///
/// `lines` must be valid for reads of `lines_len` bytes, `out` for writes of
/// `out_capacity` bytes, and `out_len`, `records` and `distinct` for one write
/// each.
#[no_mangle]
pub unsafe extern "C" fn hg_aggregate_lines(
    lines: *const u8,
    lines_len: usize,
    top: usize,
    out: *mut u8,
    out_capacity: usize,
    out_len: *mut usize,
    records: *mut u64,
    distinct: *mut u64,
) -> i32 {
    guarded(|| {
        if records.is_null()
            || distinct.is_null()
            || !records.is_aligned()
            || !distinct.is_aligned()
        {
            return HG_ERR_INVALID_ARGUMENT;
        }
        // SAFETY: forwarded from this function's contract.
        let Some(lines) = (unsafe { input(lines, lines_len) }) else {
            return HG_ERR_INVALID_ARGUMENT;
        };
        let summary = aggregate::aggregate(lines, top);
        // SAFETY: both pointers are non-null and aligned (checked above) and
        // valid for one write per this function's contract.
        unsafe {
            records.write(summary.records);
            distinct.write(summary.distinct);
        }
        // SAFETY: forwarded from this function's contract; `summary.top` is a
        // private allocation and cannot overlap the caller's buffer.
        unsafe { output(&summary.top, out, out_capacity, out_len) }
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn handles_are_checked_and_not_reusable() {
        let handle = hg_classifier_new();
        assert_ne!(handle, 0);
        assert_eq!(hg_classifier_seal(handle), HG_OK);
        assert_eq!(hg_classifier_seal(handle), HG_ERR_STATE);
        assert_eq!(hg_classifier_free(handle), HG_OK);
        assert_eq!(hg_classifier_free(handle), HG_ERR_INVALID_ARGUMENT);
        assert_eq!(hg_classifier_seal(handle), HG_ERR_INVALID_ARGUMENT);
        assert_eq!(hg_classifier_seal(0), HG_ERR_INVALID_ARGUMENT);
        assert_eq!(hg_classifier_seal(u64::MAX), HG_ERR_INVALID_ARGUMENT);
    }

    #[test]
    fn exported_classification_writes_the_result() {
        let handle = hg_classifier_new();
        let network = [10u8, 0, 0, 0];
        // SAFETY: the buffers outlive the calls and have the stated lengths.
        unsafe {
            assert_eq!(
                hg_classifier_add_rule(handle, network.as_ptr(), 4, 8, 2, 1),
                HG_OK
            );
            assert_eq!(hg_classifier_seal(handle), HG_OK);
            let mut out = std::mem::MaybeUninit::<HgClassification>::zeroed();
            let text = b"10.9.8.7";
            assert_eq!(
                hg_classify_text(handle, text.as_ptr(), text.len(), out.as_mut_ptr()),
                HG_OK
            );
            let out = out.assume_init();
            assert_eq!(
                (
                    out.class_id,
                    out.family,
                    out.is_public,
                    out.endpoint_exceptable,
                    out.hard_denied
                ),
                (2, 4, 0, 1, 0)
            );
            assert_eq!(
                &out.canonical[..usize::from(out.canonical_len)],
                b"10.9.8.7"
            );
            let invalid = b"10.9.8";
            let mut unused = std::mem::MaybeUninit::<HgClassification>::zeroed();
            assert_eq!(
                hg_classify_text(handle, invalid.as_ptr(), invalid.len(), unused.as_mut_ptr()),
                HG_ERR_INVALID_TARGET
            );
            assert_eq!(
                hg_classify_text(handle, std::ptr::null(), 4, unused.as_mut_ptr()),
                HG_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hg_classify_text(handle, text.as_ptr(), text.len(), std::ptr::null_mut()),
                HG_ERR_INVALID_ARGUMENT
            );
        }
        assert_eq!(hg_classifier_free(handle), HG_OK);
    }

    #[test]
    fn exported_packed_classification_normalizes_mapped_addresses() {
        let handle = hg_classifier_new();
        let network = [10u8, 0, 0, 0];
        let mut mapped = [0u8; 16];
        mapped[10] = 0xFF;
        mapped[11] = 0xFF;
        mapped[12..].copy_from_slice(&[10, 9, 8, 7]);
        let mut global = [0u8; 16];
        global[..4].copy_from_slice(&[0x20, 0x01, 0x0d, 0xb8]);
        global[15] = 1;
        // SAFETY: the buffers outlive the calls and have the stated lengths.
        unsafe {
            assert_eq!(
                hg_classifier_add_rule(handle, network.as_ptr(), 4, 8, 2, 1),
                HG_OK
            );
            assert_eq!(hg_classifier_seal(handle), HG_OK);
            let mut out = std::mem::MaybeUninit::<HgClassification>::zeroed();
            assert_eq!(
                hg_classify_packed(handle, mapped.as_ptr(), mapped.len(), out.as_mut_ptr()),
                HG_OK
            );
            let result = out.assume_init_read();
            assert_eq!(
                (result.class_id, result.family, result.is_public),
                (2, 4, 0)
            );
            assert_eq!(
                &result.canonical[..usize::from(result.canonical_len)],
                b"10.9.8.7"
            );
            assert_eq!(
                hg_classify_packed(handle, global.as_ptr(), global.len(), out.as_mut_ptr()),
                HG_OK
            );
            let result = out.assume_init_read();
            // No prefix was added as allocated, so the address is not public.
            assert_eq!(
                (result.class_id, result.family, result.hard_denied),
                (1, 6, 1)
            );
            assert_eq!(
                &result.canonical[..usize::from(result.canonical_len)],
                b"2001:db8::1"
            );
            assert_eq!(
                hg_classify_packed(handle, mapped.as_ptr(), 5, out.as_mut_ptr()),
                HG_ERR_INVALID_ARGUMENT
            );
        }
        assert_eq!(hg_classifier_free(handle), HG_OK);
    }

    #[test]
    fn rules_that_could_never_work_are_refused() {
        let handle = hg_classifier_new();
        let network = [10u8, 0, 0, 0];
        let mut mapped_network = [0u8; 16];
        mapped_network[10] = 0xFF;
        mapped_network[11] = 0xFF;
        mapped_network[12] = 10;
        let addresses = [10u8, 1, 2, 3];
        let mut buffer = [0u8; 4];
        let mut length = 0usize;
        // SAFETY: the buffers outlive the calls and have the stated lengths.
        unsafe {
            assert_eq!(
                hg_classifier_add_rule(handle, mapped_network.as_ptr(), 16, 104, 2, 0),
                HG_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hg_classifier_add_rule(handle, network.as_ptr(), 4, 8, 65_536, 0),
                HG_ERR_INVALID_ARGUMENT
            );
            assert_eq!(
                hg_classifier_add_rule(handle, network.as_ptr(), 4, 8, 65_535, 0),
                HG_OK
            );
            assert_eq!(hg_classifier_seal(handle), HG_OK);
            assert_eq!(
                hg_classify_packed_batch(
                    handle,
                    addresses.as_ptr(),
                    4,
                    1,
                    buffer.as_mut_ptr(),
                    buffer.len(),
                    &mut length,
                ),
                HG_OK
            );
        }
        // Class 65535 in little-endian order, hard denied, family 4.
        assert_eq!((length, buffer), (4, [0xFF, 0xFF, 4, 4]));
        assert_eq!(hg_classifier_free(handle), HG_OK);
    }

    fn sealed_classifier() -> u64 {
        let handle = hg_classifier_new();
        assert_ne!(handle, 0);
        assert_eq!(hg_classifier_seal(handle), HG_OK);
        handle
    }

    #[test]
    fn batch_checks_the_handle_before_it_reserves_memory() {
        let addresses = [192u8, 0, 2, 1];
        let mut buffer = [0u8; 4];
        let mut length = usize::MAX;
        // SAFETY: the handle is unknown, so the call must return before it
        // reads `addresses`; the output buffers outlive the call.
        let code = unsafe {
            hg_classify_packed_batch(
                u64::MAX,
                addresses.as_ptr(),
                4,
                1 << 60,
                buffer.as_mut_ptr(),
                buffer.len(),
                &mut length,
            )
        };
        assert_eq!(code, HG_ERR_INVALID_ARGUMENT);
    }

    #[test]
    fn batch_reports_the_required_length_before_it_reserves_memory() {
        let handle = sealed_classifier();
        let addresses = [192u8, 0, 2, 1];
        let mut buffer = [0u8; 4];
        let mut length = 0usize;
        // SAFETY: the output buffer is too small for the stated count, so the
        // call must return before it reads `addresses`.
        let code = unsafe {
            hg_classify_packed_batch(
                handle,
                addresses.as_ptr(),
                4,
                1 << 60,
                buffer.as_mut_ptr(),
                buffer.len(),
                &mut length,
            )
        };
        assert_eq!((code, length), (HG_ERR_BUFFER_TOO_SMALL, 1 << 62));
        // SAFETY: one address of four bytes and a buffer of four bytes.
        let code = unsafe {
            hg_classify_packed_batch(
                handle,
                addresses.as_ptr(),
                4,
                1,
                buffer.as_mut_ptr(),
                buffer.len(),
                &mut length,
            )
        };
        // Class 0, public and endpoint exceptable, family 4.
        assert_eq!((code, length, buffer), (HG_OK, 4, [0, 0, 3, 4]));
        assert_eq!(hg_classifier_free(handle), HG_OK);
    }

    #[test]
    fn a_panic_invalidates_its_classifier_and_nothing_else() {
        let other = sealed_classifier();
        let handle = sealed_classifier();
        let code = with_classifier(handle, |_| panic!("deliberate panic of this test"));
        assert_eq!(code, HG_ERR_INTERNAL);
        assert_eq!(hg_classifier_seal(handle), HG_ERR_INVALID_ARGUMENT);
        assert_eq!(hg_classifier_seal(other), HG_ERR_STATE);
        let next = hg_classifier_new();
        assert_ne!(next, 0);
        assert_eq!(hg_classifier_free(next), HG_OK);
        assert_eq!(hg_classifier_free(other), HG_OK);
    }

    #[test]
    fn output_reports_the_required_length() {
        let lines = b"a\nb\na\n";
        let mut buffer = [0u8; 2];
        let (mut length, mut records, mut distinct) = (0usize, 0u64, 0u64);
        // SAFETY: the buffers outlive the call and have the stated lengths.
        let code = unsafe {
            hg_aggregate_lines(
                lines.as_ptr(),
                lines.len(),
                5,
                buffer.as_mut_ptr(),
                buffer.len(),
                &mut length,
                &mut records,
                &mut distinct,
            )
        };
        assert_eq!(
            (code, length, records, distinct),
            (HG_ERR_BUFFER_TOO_SMALL, 8, 3, 2)
        );
    }
}
