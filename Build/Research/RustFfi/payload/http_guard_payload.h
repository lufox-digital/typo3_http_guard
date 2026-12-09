/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 *
 * C ABI version 1 of the ADR-0020 payload research prototype. PHP reads this
 * file with FFI::cdef(); it therefore contains declarations only, no
 * includes and no macros.
 *
 * Status values: 0 success, -1 invalid argument, -2 malformed input,
 * -3 a limit was reached (an input above 1 GiB, a result above 1 GiB, a
 * refused memory reservation, more than 16 results alive), -4 valid input
 * that this prototype does not implement (an XML encoding other than UTF-8,
 * an entity of a DTD), -5 output buffer too small (the required length is
 * reported), -6 unknown or freed result, -7 a file could not be opened, read
 * or written, -128 internal failure (a caught panic). hgp_last_error()
 * returns the reason of the last failure on the calling thread as text.
 *
 * Input buffers are declared as const char pointers so that PHP can pass
 * strings without copying them. They are byte buffers with explicit lengths
 * and need no terminating NUL. No input is kept after a call returns.
 *
 * A result is a checked 64-bit handle (a generation and an index), never an
 * address. hgp_result_data() reports where its bytes are; that address is
 * valid until hgp_result_free() is called for the handle. hgp_result_copy()
 * copies the bytes into a buffer of the caller instead. Every result must be
 * freed; 0 is never a handle. Handles are predictable, and the 32-bit
 * generation of a slot wraps after 2^32 - 1 results in that slot: a handle
 * freed that long ago then names the result that holds the slot.
 */

uint32_t hgp_abi_version(void);

/* Fixed cost of a call, of passing a string, of reading it in place and of
 * returning a result of the same size. */
int32_t hgp_noop(void);
int32_t hgp_length(const char *input, size_t input_length, size_t *length);
int32_t hgp_checksum(const char *input, size_t input_length, uint64_t *sum);
int32_t hgp_echo(const char *input, size_t input_length, uint64_t *result, size_t *result_length);

int32_t hgp_result_data(uint64_t result, const char **data, size_t *length);
int32_t hgp_result_copy(uint64_t result, char *target, size_t capacity, size_t *length);
int32_t hgp_result_free(uint64_t result);
int32_t hgp_results_alive(size_t *count);
int32_t hgp_last_error(char *target, size_t capacity, size_t *length);

/* XML to a JSON array of flat objects: one object per element named
 * `record`. Keys: the items of `inherit` (a comma-separated list of
 * element@attribute and element/child, taken from the nearest open ancestor
 * with that element name), then the attributes of the record as "@name",
 * then its direct child elements with the text below them. All values are
 * strings. `rows` may be null. */
int32_t hgp_xml_rows(const char *xml, size_t xml_length, const char *record, size_t record_length,
                     const char *inherit, size_t inherit_length, uint64_t *result, size_t *result_length,
                     uint64_t *rows);

/* RFC 4180 CSV with a header line to JSON. Flags: 1 one object per line
 * (NDJSON) instead of one array, 2 replace invalid UTF-8 by U+FFFD instead
 * of failing. */
int32_t hgp_csv_json(const char *csv, size_t csv_length, uint8_t delimiter, uint32_t flags, uint64_t *result,
                     size_t *result_length, uint64_t *rows);

/* The same from a file to an NDJSON file. Memory grows with the longest
 * record, without the input limit of 1 GiB. The library opens both paths
 * itself: open_basedir and PHP stream wrappers do not apply, and an existing
 * target file is replaced; the same path as source and target empties the
 * source and reports 0 rows. */
int32_t hgp_csv_file_ndjson(const char *source, size_t source_length, const char *target, size_t target_length,
                            uint8_t delimiter, uint32_t flags, uint64_t *rows, uint64_t *bytes);

/* Keeps the members named in `fields` (a JSON array of strings) of every
 * object of a JSON array. The array is the document, or the value of the
 * top-level member `key` when `key_length` is not 0. */
int32_t hgp_json_project(const char *json, size_t json_length, const char *key, size_t key_length,
                         const char *fields, size_t fields_length, uint64_t *result, size_t *result_length,
                         uint64_t *rows);

/* A JSON array of flat objects to an XML document with the given root and
 * record element names. */
int32_t hgp_json_to_xml(const char *json, size_t json_length, const char *root, size_t root_length,
                        const char *record, size_t record_length, uint64_t *result, size_t *result_length,
                        uint64_t *rows);

/* An HTML page to {"title": string|null, "links": [string], "textLength": int}. */
int32_t hgp_html_extract(const char *html, size_t html_length, uint64_t *result, size_t *result_length);
