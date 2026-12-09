/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 *
 * C ABI version 1 of the ADR-0020 research prototype. PHP reads this file
 * with FFI::cdef(); it therefore contains declarations only, no includes
 * and no macros.
 *
 * Status values: 0 success, 1 truncated DNS response, -1 invalid argument,
 * -2 invalid_target, -3 resolution_unverified, -4 resolution_limit,
 * -5 output buffer too small (the required length is reported), -6 wrong
 * classifier state, -128 internal failure (a caught panic, a refused memory
 * reservation or a result that does not fit this ABI). Callers treat every
 * negative value as a denial. A panic invalidates the classifier it happened
 * in. Every function that returns int32_t returns such a status, except
 * hg_noop, which returns its argument. hg_classifier_new returns a handle,
 * or 0 when it fails. hg_abi_version and hg_noop cannot fail.
 *
 * Input buffers are declared as const char pointers so that PHP can pass
 * strings without copying them. They are byte buffers with explicit lengths
 * and need no terminating NUL.
 */

typedef struct hg_classification {
    uint32_t class_id;            /* 0 ordinary_global_unicast, 1 unallocated_or_non_global_ipv6, 2 to 65535 caller-assigned */
    uint8_t family;               /* 4 or 6 after normalization of IPv4-mapped IPv6 */
    uint8_t is_public;
    uint8_t endpoint_exceptable;
    uint8_t hard_denied;
    uint8_t canonical_len;
    char canonical[47];           /* canonical address text, not NUL-terminated */
} hg_classification;

uint32_t hg_abi_version(void);
int32_t hg_noop(int32_t value);

/* Classifier handles are checked integers, never pointers. 0 is invalid. A
 * released or unknown handle gives -1, unless a check of another argument
 * fails first: a released handle with invalid text gives -2. Handles are
 * predictable (the first of a load is 0x100000000), and the 32-bit
 * generation of a slot wraps after 2^32 - 1 creations in that slot: a handle
 * released that long ago then names the classifier that holds the slot. The
 * table of classifiers belongs to the loaded library: after an unload and a
 * second load the handle values start again, so a handle of the first load
 * can name a classifier of the second, and what was not released before the
 * unload stays allocated. A caller keeps the library loaded while it holds a
 * handle and never uses a handle after releasing it. */
uint64_t hg_classifier_new(void);
int32_t hg_classifier_free(uint64_t handle);

/* A network has 4 or 16 bytes and no host bits. class_id is 2 to 65535. A
 * 16-byte network inside ::ffff:0:0/96 is -1: addresses in that prefix are
 * classified as IPv4, so the caller passes the four IPv4 bytes instead. */
int32_t hg_classifier_add_rule(uint64_t handle, const char *network, size_t network_len, uint32_t prefix,
                               uint32_t class_id, uint32_t endpoint_exceptable);
int32_t hg_classifier_add_allocated(uint64_t handle, const char *network, size_t network_len, uint32_t prefix);
int32_t hg_classifier_seal(uint64_t handle);
int32_t hg_classify_text(uint64_t handle, const char *text, size_t text_len, hg_classification *out);

/* A packed address has 4 or 16 bytes; the 16 bytes of an IPv4-mapped IPv6
 * address give the result of the IPv4 address, with family 4. */
int32_t hg_classify_packed(uint64_t handle, const char *address, size_t address_len, hg_classification *out);

/* Per address: class identifier (uint16, little endian), flags (bit 0 public,
 * bit 1 endpoint exceptable, bit 2 hard denied), family. First an
 * address_len other than 4 or 16, an address_len * count or 4 * count that
 * overflows size_t, and a null or misaligned out_len are -1, and out_len is
 * not written. Then the handle and out_capacity are checked before the
 * addresses are read: an unknown handle is -1, and out_capacity below
 * 4 * count is -5 with the required length.
 * With a sufficient out_capacity the call reserves 4 * count bytes for its
 * result (-128 when that is refused) and reads address_len * count bytes;
 * count and out_capacity must describe memory that the caller owns. */
int32_t hg_classify_packed_batch(uint64_t handle, const char *addresses, size_t address_len, size_t count,
                                 char *out, size_t out_capacity, size_t *out_len);

/* Records: count (uint16, big endian); per record type (uint8: 1 A, 28 AAAA,
 * 5 CNAME), TTL (uint32, big endian), owner length (uint8), owner, then
 * 4 or 16 address bytes, or target length (uint8) and target. */
int32_t hg_dns_decode(const char *packet, size_t packet_len, int64_t id, const char *fqdn, size_t fqdn_len,
                      int64_t qtype, char *out, size_t out_capacity, size_t *out_len);

/* Top lines as "count<TAB>line<LF>", by descending count, then ascending bytes. */
int32_t hg_aggregate_lines(const char *lines, size_t lines_len, size_t top, char *out, size_t out_capacity,
                           size_t *out_len, uint64_t *records, uint64_t *distinct);
