<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

# Payload prototype (ADR-0020)

The first prototype in the parent directory measured the policy primitives of
the guard: address classification and DNS decoding. This second prototype
measures the work that surrounds an outbound HTTP request in an application:
building a request body from rows, and turning a response into PHP arrays or
table rows.

It is research material, not a feature:

- The extension does not load, build or reference anything here.
- `Build/` is excluded from every package route, so none of it reaches TER,
  Composer or the release archives.
- CI lints the PHP files here and checks their coding style, because both
  checks scan `Build/`. CI does not build the Rust crates and runs neither
  their tests nor these scripts.
- Build output (`target/`, `*.so`) is never committed.

The question is the same as before, asked of other code: what would native
code gain here, and what would it cost? PHP is the reference. Where the
native path returns something else than PHP does, that is a result and is
listed.

## Contents

| File | Purpose |
| --- | --- |
| `Cargo.toml`, `Cargo.lock`, `src/` | Rust `cdylib` behind a C ABI: XML records, CSV, JSON projection, JSON to XML, HTML extraction, and functions that only measure the boundary. |
| `http_guard_payload.h` | The C declarations, read by PHP with `FFI::cdef()`. |
| `PayloadNative.php` | The PHP adapter. It passes strings, checks every status and length, copies a result once and frees it. |
| `workloads.php` | Deterministic generators (fixed seed): JSON list responses, an extension index, XLIFF, CSV, table rows, HTML pages. |
| `baselines.php` | The PHP implementations that the native path is compared with. |
| `ter-core.php` | Port of the parser and row builder with which TYPO3 Core imports the extension index. |
| `edge-cases.php` | 120 small inputs on which the implementations can disagree. |
| `reproduce-defects.php` | Reproduces the defects listed under "Known defects", one case per process. |
| `compare-payload.php` | Checks that all implementations of a workload agree, times them round by round, runs the edge cases. |
| `measure-db-share.php` | Two imports into SQLite: which part is parsing, which part is the database. |
| `measure-payload-memory.php` | Peak memory, one process per implementation. |
| `measure-wire-sizes.php` | Bytes of every document as it is and compressed with gzip, and the CPU time of decompressing it. |
| `measure-label-files.php` | The label files of a TYPO3 Core checkout: a port of Core's XLIFF loader against the native reader through FFI and as an extension, per file and per set, with the cache write that follows a parse. |
| `measure-first-load.php` | The first `FFI::cdef()` with the ABI check in new PHP processes, against further loads in the same process. |
| `run-series.sh` | Runs the series and writes the reports to `../measurements/`. |
| `summarize-payload.php` | Turns the reports into the tables of `../measurements/payload-summary.md`. |
| `RESULTS.md` | What the committed series show, workload by workload, and what they leave open. |
| `payload-support.php` | Interleaved timing, load check, process memory, comparison helpers. Timing output, reports and options come from `../support.php`. |
| `ext/` | The XML and CSV readers as a PHP extension that returns PHP arrays (built with ext-php-rs). |

## Requirements

- The development dependencies of the extension (`composer install`); the
  scripts load `Tests/bootstrap.php`.
- PHP on the command line with `ffi`, `dom`, `simplexml`, `xml`, `xmlreader`,
  `xmlwriter`, `mbstring`, `json` and, for the database share, `pdo_sqlite`.
  The reports were written with PHP 8.3.6 (NTS) and libxml2 2.9.14.
- Rust 1.97 with `cargo`, `rustfmt` and `clippy`. The crates are downloaded
  from crates.io at build time.
- For the extension variant: the PHP development headers (`php-config`) and
  libclang, because ext-php-rs generates its bindings from the installed
  headers.

## Build and check

In this directory:

```bash
cargo build --release --locked
```

```bash
cargo fmt --check
```

```bash
cargo clippy --release --all-targets --locked -- -D warnings
```

```bash
cargo test --release --locked
```

The library is `target/release/libhttp_guard_payload.so`. The extension
variant is built the same way in `ext/` and yields
`ext/target/release/libhttp_guard_payload_ext.so`.

## What the library does

Every function takes bytes and returns bytes. FFI cannot return a PHP array,
so results that PHP needs as arrays are JSON text which PHP reads with
`json_decode()`, its own C decoder.

| Function | Input | Result |
| --- | --- | --- |
| `hgp_xml_rows` | An XML document, the name of the record element, a list of inherited values | A JSON array with one flat object per record element. |
| `hgp_csv_json` | CSV with a header line (RFC 4180), a delimiter | A JSON array of objects, or one object per line (NDJSON, the shape of bulk index and import requests). |
| `hgp_csv_file_ndjson` | Paths of a CSV file and of a target file | The same as NDJSON, read and written in blocks of 64 KiB. Memory grows with the longest record, not with the file. |
| `hgp_json_project` | A JSON array of objects, or a document that has one under a given key; the names of the members to keep | The smaller JSON array. Kept values are copied as written. |
| `hgp_json_to_xml` | A JSON array of flat objects, the names of the root and record elements | An XML document with one element per member. |
| `hgp_html_extract` | An HTML page | A JSON object with the title, all link targets and the length of the visible text. |
| `hgp_noop`, `hgp_length`, `hgp_checksum`, `hgp_echo` | Nothing, or a string | Nothing, the length, a sum over all bytes, a copy. They measure the cost of a call, of passing a string and of copying a result. |

### Records of an XML document

One record per element with the given name. Its fields, in this order:

1. inherited values, in the order of the list. An item is
   `element@attribute` (an attribute of the nearest open ancestor with that
   name) or `element/child` (the text of a direct child of that ancestor
   that was closed before the record started). The key is the item itself;
   an item without a value is left out.
2. the attributes of the record element as `@name`, without namespace
   declarations.
3. its direct child elements as `name`, with the text of the child and of
   everything below it. When a name repeats, the last value wins and the key
   keeps its first position, as in a PHP array.

Text directly inside the record element is ignored. All values are strings.
Names are compared as written; no namespace is resolved.

This serves the two documents of the workloads: the extension index as TYPO3
Core reads it (record `version`, inheriting `extension@extensionkey` and
`extension/downloadcounter`) and XLIFF 1.2 (record `trans-unit` with `@id`,
`source` and `target`).

The reader is quick-xml, a pull parser. It does not process a DTD: the five
predefined entities and character references are resolved, any other entity
reference is refused with the status "not supported". Documents must be
UTF-8. The prototype adds checks that the parser leaves to its caller: one
root element, no text outside it, and, in text, character references only to
characters that XML 1.0 allows. Attribute values do not get that last check.
It is still not a conforming XML processor; the edge cases found two inputs
that libxml2 refuses and this reader accepts (a `<` in an attribute value, a
raw control character in text), and a later review found a third: a
character reference in an attribute value to a character that XML 1.0
forbids, such as `&#1;` or `&#xFFFE;` (see "Known defects").

### HTML

The parser is html5ever, the HTML parser of the Servo project. It was chosen
because it implements the tokenizer and the tree construction of the WHATWG
HTML standard, is maintained by the Servo project and is the parser below
the common Rust HTML crates. The prototype brings its own small tree (a
vector of nodes, indices as handles) instead of the crate `scraper`. With
`scraper` 0.29.0 in place of `html5ever` the normal dependency tree, counted
as described in `../measurements/README.md`, would hold 49 packages besides
the crate without default features and 51 with them, instead of 28.
Scripting is off. The tree has no bound of its own; see "Known defects".

PHP 8.3 parses HTML with libxml2's HTML parser, which predates that
standard. The two build different trees from the same bytes:

- libxml2 follows the HTML 4 element rules with its own error recovery.
  html5ever follows the insertion modes of the standard: implied `html`,
  `head` and `body`, the stack of open elements, the adoption agency
  algorithm for misnested formatting elements, foster parenting in tables.
- `title` and `textarea` are text-only elements in the standard: markup in
  them is text. libxml2 parses it as elements.
- The content of `template` is a separate fragment in the standard and not
  part of the document tree. libxml2 knows no `template`.
- Elements inside `svg` and `math` are in their own namespaces in the
  standard: an SVG `title` is not the page title and an SVG `a` is not an
  HTML link. libxml2's HTML tree has no namespaces.
- Without a declared character set libxml2 assumes ISO-8859-1. The prototype
  reads the bytes as UTF-8 and replaces invalid sequences; it does not
  implement the encoding detection of the standard, so a page in another
  encoding is read wrongly.

`Dom\HTMLDocument` of PHP 8.4 is an HTML parser that follows the standard
and needs no code of ours. It was not available for these measurements.

## Dependencies

| Crate | Version in the lock file | Purpose |
| --- | --- | --- |
| `quick-xml` | 0.42.0, without default features | XML pull parser: events for tags, text, CDATA and references. |
| `csv` | 1.4.0 | RFC 4180 reader with quoting, line breaks in quoted fields and both line endings. |
| `serde` | 1.0.229 | The visitor interface through which the JSON parser hands over values; needed to skip members and to keep others. |
| `serde_json` | 1.0.154, with `raw_value` | JSON parser; `raw_value` gives the text of a value as written, so that kept values are copied and not re-encoded. |
| `html5ever` | 0.40.1 | HTML tokenizer and tree construction of the WHATWG standard. |

The lock file holds 40 packages besides the crate; 28 of them are in the
normal dependency tree for `x86_64-unknown-linux-gnu`, counted as described
in `../measurements/README.md`. Most of them come with `html5ever`. The first
prototype has no dependency besides `std`.

The extension variant in `ext/` adds `ext-php-rs` 0.17.1. Its lock file
holds 186 packages besides the crate, most of them for generating the
bindings at build time; 53 are in the normal dependency tree, the 28 above
and the prototype crate included.

## Rules of the boundary

The rules of the first prototype apply (`../README.md`, "Rules of the
boundary"):

- Every exported function returns a status: 0, or a negative number for an
  invalid argument, malformed input, a limit, something unsupported, a
  buffer that is too small, an unknown result, an I/O error or an internal
  error. The reason is available as text through `hgp_last_error()`.
- No panic unwinds into PHP. Every function body runs inside
  `catch_unwind`; a caught panic is the status "internal".
- Lengths are explicit. Inputs are `const char *` with a length, so PHP
  passes its strings without copying them.
- Nothing is reserved from a size that the caller merely states. A failed
  reservation of a result is the status "limit" and not an abort. Input and
  result are limited to 1 GiB each; the file variant of the CSV reader has
  no input limit. This does not hold inside the parser crates and the HTML
  tree: when their allocations fail, the process aborts. Memory does not
  always grow in proportion to the input: the HTML tree can grow far beyond
  it, see "Known defects".
- `hgp_abi_version()` is checked by the adapter before anything else.
- `unsafe` occurs only in `src/lib.rs`, every block with a `SAFETY` comment;
  the lints `unsafe_op_in_unsafe_fn` and `undocumented_unsafe_blocks` are
  errors.
- The header holds declarations only. The adapter reads no struct through
  FFI: results come through scalar out-parameters and byte buffers.

### Large results: a handle, not a caller buffer

A transformation cannot know the size of its result before it has run, and
running it twice to ask for the length would double its cost. So the result
stays in the memory of the library and the function returns a handle (a
64-bit number of a generation counter and a slot index, checked on every
use) and the length. The check is not a guarantee: handles are predictable,
and the 32-bit generation of a slot wraps after 2^32 − 1 results in that
slot, so a handle freed that long ago then names the result that holds the
slot, as the header of the first prototype states for its classifiers. A
caller never uses a handle after freeing it. The adapter then

1. asks for the address with `hgp_result_data()`,
2. copies the bytes into a PHP string with `FFI::string()`,
3. releases the result with `hgp_result_free()`, in a `finally` block.

That is one copy of the result. The address never leaves the adapter.

The alternative, `hgp_result_copy()` into a buffer that PHP allocates, is
implemented for comparison: PHP has to create and clear the buffer, the
library copies into it, and `FFI::string()` copies once more. The workload
`call` measures both with `hgp_echo`.

The price of the handle is a table in the library. It holds at most 16
results; an adapter that forgets to free them makes later calls fail with
the status "limit" in a long-lived worker. `hgp_results_alive()` exists so
that the scripts can check for leaks; they do after every run.

Two further facts of this boundary:

- `hgp_csv_file_ndjson` opens the files itself. `open_basedir` and PHP's
  stream wrappers do not apply to it.
- PHP's `memory_limit` does not see memory of the library.

## PHP implementations

Each is written the way such code is usually written, not slower.

| Workload | PHP implementations |
| --- | --- |
| JSON | `json_decode()` to arrays and to objects, `json_encode()`. |
| Projection | `json_decode()`, then `array_map()` with a closure, `array_intersect_key()`, or `array_column()` per field. |
| Extension index, XLIFF | Handlers of ext/xml (`xml_parser_create()`), which is what TYPO3 Core uses for the index; an `XMLReader` loop; `XMLReader` with SimpleXML per record; SimpleXML for the whole document; the idiom `json_decode(json_encode(simplexml_load_string($xml)), true)`. For the index also a port of Core's own parser with its conversions. |
| CSV | `fgetcsv()` with `array_combine()`, with the escape character switched off and with its default; `str_getcsv()` per line. With `--csv-pcre` (added after the series of 2026-12-06) also one anchored `preg_match_all()` over the whole text (`csvRecordsWithPcre()`), which checks that the matches cover the input and that every record has as many fields as the header; for NDJSON with `json_encode()` per record, for files with `file_get_contents()` and one write. |
| Rows to XML | `XMLWriter` in memory, `DOMDocument`, string concatenation with `htmlspecialchars(ENT_XML1)`. |
| Form bodies | `http_build_query()`; `urlencode()` per field with `implode()`; for multipart bodies Guzzle's `MultipartStream` with the file opened as a stream (guzzlehttp/psr7 3.6.0), and string concatenation with `file_get_contents()`. |
| HTML | `DOMDocument::loadHTML()` with XPath; regular expressions with `strip_tags()`. |

On this machine ext/xml is built on libxml2, as are all other PHP XML
extensions. The ext/xml handlers get the document in chunks of 8 kB, the
port of Core's parser in chunks of 4 kB as Core reads it. One `xml_parse()`
call with a whole document longer than 10,000,000 bytes fails on PHP 8.3
with "No memory" after the handlers have seen the whole document:
libxml2's push parser stops with "Huge input lookup" unless
`XML_PARSE_HUGE` is set, which ext/xml offers only from PHP 8.4 on
(`XML_OPTION_PARSE_HUGE`).

For the form bodies the library has no function. Their FFI rows are floors:
the data passed in and a result of about the same size copied out, with no
encoding at all. An FFI implementation cannot be faster than its floor.

## Workloads

All inputs are generated from a fixed seed. The sizes are options of the
scripts; the defaults are:

| Workload | Sizes |
| --- | --- |
| `json.decode`, `json.encode`, `json.one-value` | An RFC 9457 problem document of 288 bytes; list responses of 15, 1,500 and 15,000 objects (20 kB, 2 MB, 20 MB). |
| `json.project` | 3 of 30 members of 5,000 and 50,000 objects. |
| `ter.rows`, `ter.core-rows` | An extension index of 3,200 and 32,000 versions (5.2 MB, 52 MB). |
| `xliff.rows` | 10,000 and 419,428 `trans-unit` elements (2.4 MB, 102 MB). |
| `csv.rows`, `csv.ndjson`, `csv.file-to-ndjson` | 10 columns, 10,000 and 200,000 records (2.7 MB, 53 MB), with quoted fields that hold separators, quotes and line breaks. |
| `rows.xml` | 10,000 and 100,000 rows of 10 fields. |
| `form.urlencoded` | A contact form of 14 fields (1.8 kB), and the same form with 1,000 line items of 5 fields (234 kB). |
| `form.multipart` | The 14 fields and a file of 1 MiB and of 10 MiB. |
| `html.extract` | Pages of 100 kB and 1 MB. |
| `call` | Inputs of 0 bytes, 1 KiB and 1 MiB. |

The extension index is synthetic. The real index of the TYPO3 Extension
Repository could not be downloaded from this machine. The generator writes
every element that Core reads; 70 % of the versions are older than the date
before which Core skips them, as Core's source says of the real index.

`measure-label-files.php` reads real files instead: the label files of a
TYPO3 Core checkout. It takes every `*.xlf` below `typo3/sysext` except
tests and the styleguide extension, in two sets: the labels (213 files at
commit `9da8f0d`) and the ISO lists of country and language names
(117 files). It times each set as one pass over all its files and three
single files: the smallest, the median and the largest label file.

## Run

One run of all workloads and edge cases; `--quick` uses small sizes:

```bash
php Build/Research/RustFfi/payload/compare-payload.php --quick
```

The script first runs every implementation once and compares its result
with the native path. Then it times all implementations of a workload round
by round, seven rounds, three for inputs above 10 MB, and reports median,
minimum and maximum. It waits up to five times two minutes for a one-minute
load average of 3 or less before it starts, and records the load at the
start and the end of every workload.

Every sample is taken as CPU time of the process (user and system time,
from `getrusage()`) and as elapsed time. CPU time is the figure the tables
lead with: it leaves out the time in which the process waits for a core,
which matters on a machine that other jobs share. Elapsed time is reported
beside it; for the database share it is the main figure, because SQLite
waits for the disk when it commits.

Before every timed batch the script returns cached memory to the system:
`gc_collect_cycles()`, `gc_mem_caches()` and the C library's
`malloc_trim(0)`. Without that, an implementation inherits the warm memory
of the one before it, and with large inputs that moved medians by tens of
percent, depending on the order. The series `unsettled` runs without it and
shows the difference.

The database share and the peak memory:

```bash
php Build/Research/RustFfi/payload/measure-db-share.php
```

```bash
php Build/Research/RustFfi/payload/measure-payload-memory.php
```

The bytes on the wire and the decompression:

```bash
php Build/Research/RustFfi/payload/measure-wire-sizes.php
```

The committed series were taken in this order. First `run-series.sh`
without arguments: three plain series and one with OPcache and the tracing
JIT, each with the workloads and the database share, then the workloads
without returning memory between implementations (`unsettled`), then the
peak memory:

```bash
bash Build/Research/RustFfi/payload/run-series.sh
```

Because some rows spread widely, two more plain series of the workloads
followed (`plain-4`, then `plain-5` in the same way), then the wire sizes:

```bash
php -d extension="$HGP_EXTENSION" -d extension="$HGP_SIMDJSON" Build/Research/RustFfi/payload/compare-payload.php --series=plain-4 --report=Build/Research/RustFfi/measurements/payload-plain-4.json
```

```bash
php Build/Research/RustFfi/payload/measure-wire-sizes.php
```

The label files need a checkout of TYPO3 Core at the measured commit,
`9da8f0d25fe967060ab033f365dc3579a0f85e1b` of the branch main
(2026-12-05). The path `../typo3-core` is an example:

```bash
git clone https://github.com/TYPO3/typo3.git ../typo3-core
```

```bash
git -C ../typo3-core checkout 9da8f0d25fe967060ab033f365dc3579a0f85e1b
```

Three series ran one after the other, `labels-1` to `labels-3`, after the
wire sizes; each like this:

```bash
php -d extension="$HGP_EXTENSION" Build/Research/RustFfi/payload/measure-label-files.php --core=../typo3-core --series=labels-1 --rounds=15 --report=Build/Research/RustFfi/measurements/payload-labels-1.json
```

The script first compares the labels of every file between all
implementations and times only a set without differences. Without the
extension it times PHP and FFI only. `--skip-timings` runs the comparison
alone.

The summary is generated from all reports in `../measurements/`:

```bash
php Build/Research/RustFfi/payload/summarize-payload.php > Build/Research/RustFfi/measurements/payload-summary.md
```

`run-series.sh` reads the paths of the two optional extensions from
`HGP_EXTENSION` and `HGP_SIMDJSON`. `RESULTS.md` reads the figures.

After a review, two more measurements followed on 2026-12-08, on another
machine (a Xeon at 2.10 GHz) while other jobs ran on it. They are not
named `payload-*`, so the summary leaves them out, and only ratios within
them are compared. The CSV workloads against one `preg_match_all()`, three
series, each like this, then the peak memory:

```bash
php -d extension="$HGP_EXTENSION" Build/Research/RustFfi/payload/compare-payload.php --only=csv --csv-pcre --series=csv-pcre-1 --report=Build/Research/RustFfi/measurements/csv-pcre-1.json
```

```bash
php -d extension="$HGP_EXTENSION" Build/Research/RustFfi/payload/measure-db-share.php --ter-versions=none --csv-pcre --series=csv-pcre-1 --report=Build/Research/RustFfi/measurements/csv-pcre-db-1.json
```

```bash
php Build/Research/RustFfi/payload/measure-payload-memory.php --extension="$HGP_EXTENSION" --only=csv.rows --series=csv-pcre-memory --report=Build/Research/RustFfi/measurements/csv-pcre-memory.json
```

The first load of the library in a new process, 15 processes:

```bash
php Build/Research/RustFfi/payload/measure-first-load.php --report=Build/Research/RustFfi/measurements/ffi-first-load-payload.json
```

## Two other vehicles

FFI is one way to reach native code. Two others were built to see what the
choice of the vehicle changes.

### The same readers as a PHP extension

`ext/` is a PHP extension written with ext-php-rs. It exports
`hgp_ext_xml_rows()` and `hgp_ext_csv_rows()`, which return PHP arrays. The
reader is the same code as behind the C ABI: the XML and CSV modules hand
their records to an interface, and the extension implements that interface
with PHP arrays where the library implements it with JSON text. The
difference between the two paths is therefore the JSON detour of FFI and
nothing else.

The extension creates each key string once per document and shares it
between the rows. Keys that are canonical decimal integers become integer
keys, as PHP stores them; an array with the string key `"7"` could not be
read from PHP code.

```bash
php -d extension=$PWD/Build/Research/RustFfi/payload/ext/target/release/libhttp_guard_payload_ext.so Build/Research/RustFfi/payload/compare-payload.php --quick
```

Limits of this vehicle: the arrays are allocated by PHP and count against
`memory_limit`; when the limit is reached PHP leaves with `longjmp` across
the Rust frames, and nothing in the extension guards against that. The
extension sizes every new row like the widest row before it, so a small
document can reach the limit (see "Known defects"). The
binary fits one PHP minor version and one thread model. Our own source of
the extension contains no `unsafe`; the code that the ext-php-rs macros
generate, and ext-php-rs itself, do.

### simdjson

The PHP extension simdjson is existing native code for JSON that needs no
code of ours. It was built from
<https://github.com/crazyxman/simdjson_php>, branch `master`, commit
`9a2745669fea733a40f9443b1a793846d0759b89` of 2022-10-24 (extension version
4.0.1dev with simdjson 3.0.0), with `phpize`, `./configure` and `make`. The
scripts measure `simdjson_decode()` against `json_decode()` and
`simdjson_key_value()` for reading one value without building the whole
array. The binary is not part of the repository.

## Known defects

An automated review of the prototype after the series found the following.
Each was reproduced on 2026-12-08 with the library built from the committed
sources (byte-identical to the measured one) and `reproduce-defects.php`;
the figures below are single runs on the shared machine. None of them is
fixed, because a fix changes the code whose timings are published; a fix
would need the affected series again. None of them changes a published
figure, because the generated inputs do not have these shapes. They are
the kind of finding that the criteria of the ADR (fuzzing, review) exist
for.

- **The HTML tree can grow far beyond the input.** html5ever reconstructs
  the open formatting elements for every new paragraph, and the prototype's
  tree keeps every created node. `<p>`, then 1,000 `<b id=n>` elements,
  `</p>` and 1,000 `<p>x</p>` (17,967 bytes) took 0.32 s and 179 MiB of
  resident memory; 2,000 and 2,000 (36,967 bytes) took 1.0 s and 614 MiB;
  1,000 and 10,000 under a limit of about 1 GB of address space ended the
  PHP process with an abort (exit status 134) when a reservation in the
  tree failed. `DOMDocument::loadHTML()` read the 37 kB page in under 1 ms
  in 32 MiB. The memory is outside `memory_limit`. (`--case=html`,
  `--size` and `--repeat` set the two counts.)
- **Names are compared with every earlier name.** A repeated child name of
  an XML record and a repeated CSV header name are found by a linear search,
  so the time grows with the square of the number of distinct names. One
  XML record with 10,000, 20,000 and 40,000 distinct children (158, 338 and
  698 kB) took 0.26, 0.64 and 2.2 s, XMLReader at most 0.1 s; a CSV header
  of 10,000, 20,000 and 40,000 names (79, 169 and 349 kB) took 0.27, 0.60
  and 3.1 s, `fgetcsv()` at most 0.02 s. The extension shares the code.
  (`--case=names`)
- **The extension sizes every row like the widest row before it.** One
  record with 1,000 children followed by 1,000 records with one child
  (28,800 bytes) gave rows that hold 39.2 MiB of PHP memory; the same rows
  from `json_decode()` hold 0.5 MiB. With 4,000 children and 5,000 records
  and `memory_limit=128M` the process ended with "Hard memory limit of
  268435456 bytes exhausted" and exit status 137. (`--case=ext-width`)
- **The file variant of the CSV reader holds the longest record.** A file
  of 98.9 MB of short records peaked at 33 MiB of resident memory; a file of
  100 MiB whose only record is one quoted field peaked at 161 MiB. An
  unclosed quote near the start of a large file has the same effect.
  (`--case=csv-file`)
- **The same path as source and target empties the source.** The target is
  created, and truncated, before the first read: the call reports success
  with 0 rows and the source has 0 bytes afterwards. (`--case=same-path`)
- **Character references in attribute values are not checked** against the
  characters that XML 1.0 allows: `a="x&#1;y"` and `a="x&#xFFFE;y"` are
  returned, where libxml2 refuses the document; in text the same reference
  is refused. (`--case=attr-ref`)
- **Result handles wrap.** See "Large results" above; read from `keep()` in
  `src/lib.rs`, not run.

The unit tests of the library shared the table of results between test
threads, so a test that fills the table made another fail from time to time
(7 of 300 runs of the debug test binary). The tests now hold a lock; the
library itself is unchanged.

## Limits of this evidence

- One shared virtual machine with four cores, on 2026-12-06. Other jobs ran
  on it. The figures are exploratory and no qualification evidence.
- PHP 8.3.6 on the command line only. In a web request FFI needs
  `ffi.enable=true` or a preloaded class that hands out the library; the
  parent README describes that route. Every script of a request that can
  reach such a class can call into the library.
- All inputs except Core's label files are generated. The extension index
  is not the real one.
- The database is SQLite in the same process. No MySQL or MariaDB server
  exists on this machine. With a database server every statement costs
  more, so the share of parsing in an import is smaller there than here.
- The XML reader reads UTF-8 without DTD and is not a conforming XML
  processor. The HTML function does not detect encodings.
- Neither crate was fuzzed or reviewed. The dependencies were not audited.
- Peak memory is one run per implementation.
- No transfer over a network was measured. Where `RESULTS.md` sets a
  transformation beside a transfer, the transfer time is computed from the
  byte count for an assumed bandwidth.
- The FFI rows of the form bodies are floors, not implementations.
