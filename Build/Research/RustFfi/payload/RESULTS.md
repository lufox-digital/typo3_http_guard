<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

# Payload prototype: results

This page reads the committed series of the payload prototype
(`../measurements/payload-*.json`, taken on 2026-12-06). For each workload
it answers two questions: how much faster is native code than the fastest
PHP that does the same work, and how much of the whole job (transfer,
decompression, database) does that change? `README.md` describes the
implementations and how the figures are taken.
`../measurements/payload-summary.md` holds every figure, series by series.
The CSV figures against a reader built on one `preg_match_all()` come from
three later series (`../measurements/csv-pcre-*.json`, 2026-12-08) on
another machine, a Xeon at 2.10 GHz instead of 2.30 GHz, while other jobs
ran on it. Only their ratios within one series are compared; their times
are not comparable with those of 2026-12-06.

## In short

- **Building a request: nothing to gain.** `json_encode()`,
  `http_build_query()` and `XMLWriter` are C code already. Through FFI the
  data must first become a string, and making that string is most of the
  work. Rows to XML through FFI are slower than the fastest PHP writer
  (×0.72–0.99); in one series FFI beat `XMLWriter` (×1.03), but not string
  concatenation.
  For a small form, handing the fields to FFI and copying a result back
  already costs twice `http_build_query()`. A multipart body is a copy of
  the file, which PHP makes within ×1.1–1.5 of the FFI floor. At 100 Mbit/s,
  building these bodies is 0–9 % of the job.
- **CSV: `fgetcsv()` is not the fastest PHP.** `fgetcsv()` costs about
  10 µs per record of 10 fields. One anchored `preg_match_all()` over the
  whole text returns the same rows ×4.0–4.4 faster for 10,000 records and
  ×2.3–2.9 faster for 200,000, at a higher memory peak. Against that reader
  the native rows through FFI are ×0.83–0.85 as fast for 10,000 records
  and ×1.08–1.48 for 200,000; the extension is ×2.4–2.5 and ×3.2–3.8 as
  fast. CSV to NDJSON through FFI is ×2.6–3.4 and ×5.0–5.4 as fast, file
  to file ×3.3–3.6 and ×5.4–6.8. The job gets ×1.08–1.28 shorter with
  NDJSON through FFI and ×1.23–1.53 with the extension at 100 Mbit/s.
  Against `fgetcsv()`, the only CSV baseline of the series of 2026-12-06,
  the factors were ×2.9–3.7 through FFI, ×7.5–11 with the extension and
  ×8–11 for NDJSON.
- **Through FFI, PHP arrays are the bottleneck.** FFI returns strings, so
  arrays cost a `json_decode()` of the result, about a third of the time of
  PHP's own XML reader, and the native reader through FFI was only
  ×1.6–2.2 as fast as that reader before it. XML to rows is ×0.97–1.35 through FFI and
  ×2.0–2.5 with the same Rust code as an extension. For JSON to arrays FFI
  has nothing to offer; simdjson, an extension, is ×1.5–2.8.
- **FFI wins where it returns less than it reads.** Picking 3 of 30 members
  from every object of a JSON list is ×2.5–3.1 faster and peaks at 31 MiB
  instead of 294 MiB.
- **The whole job dilutes every factor.** With gzip and the transfer at
  100 Mbit/s (computed, without latency), the best native reader shortens
  JSON and XML jobs by ×1.03–1.35, on a 1 Gbit/s link by ×1.1–1.8. TYPO3
  Core's import of the extension index into SQLite, with Core's
  transactions and its 50 rows per statement for a database server, gets ×1.00–1.08 shorter through FFI and ×1.26–1.40 shorter with the
  extension; even parsing in no time would give at most ×1.75–2.18.
- **Error responses: nothing to gain.** Decoding a 288-byte problem
  document takes 0.84 µs. An FFI call that only copies it takes 0.54 µs,
  and loading the library takes 148 µs again in a process that has loaded
  it, and 2.0–3.9 times as much the first time in a process.
- **HTML is a question of correctness, not of speed.** Regular expressions
  are the fastest (0.37 ms for 100 kB) but are no parser. html5ever through
  FFI is ×2.0–3.3 faster than `DOMDocument`, whose HTML 4 parser builds
  other trees than browsers do.
- **Many small label files: a factor without weight.** Core's 213 label
  files take PHP 16.9 ms of CPU per pass, and Core parses them only when
  its label cache is cold. The extension reads them ×2.52–2.67 faster, FFI
  ×1.67–1.76; the saving is 6.5–10.8 ms per pass. Writing the results to
  the cache takes 23 ms.
- **Native readers are no drop-in replacement.** On 46 of 120 small inputs
  at least one PHP implementation returns something else than the native
  path.

The extension rows show what the same Rust code achieves when it builds
PHP arrays itself. Installing a PHP extension is a task for whoever runs
the server; a TYPO3 extension cannot do it.

## How to read the tables

- **CPU**: user and system time of the process per call, from
  `getrusage()`, as the median of the rounds of one series. The tables give
  the middle of the five plain series. Waits for a core are not in it;
  elapsed times are in the summary.
- **Fastest PHP**: in every series, the fastest PHP implementation whose
  result equals the native one. The table names the implementation that
  was fastest in most series and gives the middle of the per-series
  fastest times.
- **Compared with**: `FFI` is the Rust library called through PHP's FFI.
  It returns JSON text, and `json_decode()` turns that into arrays where the
  row says so. "JSON text only" is the native result before that step, for
  a caller that needs JSON text. `extension` is the same Rust readers built
  as a PHP extension (ext-php-rs) that returns arrays. `simdjson` is the
  existing PHP extension. A floor is no implementation but the least that
  any implementation of that kind costs: the data passed in and a result of
  about the same size copied out, with nothing computed. `PHP` rows are
  other PHP implementations.
- **Speed-up**: in each plain series, the fastest PHP divided by the row;
  the range covers the five series. Above 1 the row is faster than PHP.
- **On the wire**: request bodies as they are; responses compressed with
  gzip (zlib 1.3, level 6), as servers send them to a client that asks for
  it. "gunzip" is the measured CPU time of decompressing them in PHP.
- **Job**: transformation, gunzip and transfer together. The transfer time
  is computed, not measured: the bytes on the wire divided by 100 Mbit/s
  (12.5 MB/s) or by 1 Gbit/s, without latency, TLS, the server's time or
  the other direction. "PHP share" is the PHP transformation's part of the
  job; the factor after it is the job with PHP divided by the job with the
  compared implementation. Latency and server time would make every share
  smaller, so the shares are upper estimates. No database is in these
  jobs; "Imports with a database" adds it.

## Building a request

### Arrays to JSON

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| problem document (288 B) | json_encode(), 547 ns | – | – | 288 B | 2 %, – | 19 %, – |
| 15 objects (20 kB) | json_encode(), 39 µs | – | – | 20 kB | 2 %, – | 20 %, – |
| 1,500 objects (2.0 MB) | json_encode(), 5.3 ms | – | – | 2.0 MB | 3 %, – | 25 %, – |
| 15,000 objects (20 MB) | json_encode(), 71 ms | – | – | 20 MB | 4 %, – | 31 %, – |

`json_encode()` is C code. A native encoder behind FFI would need the arrays
as a string first, and making that string is the work itself, so no native
variant was built; simdjson has no encoder. Rows read from a table are
arrays like these.

### Rows to XML

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 10,000 records (3.8 MB) | XMLWriter or concatenation, 35 ms | FFI: json_encode() + json_to_xml, 38 ms | × 0.87–0.99 | 4.4 MB | 9 %, × 0.99 | 49 %, × 0.95 |
|  |  | FFI: json_to_xml from JSON text that exists, 24 ms | × 1.37–1.54 |  | × 1.03 | × 1.17 |
|  |  | PHP: DOMDocument, 85 ms | × 0.39–0.44 |  | × 0.89 | × 0.58 |
| 100,000 records (38 MB) | XMLWriter, 360 ms | FFI: json_encode() + json_to_xml, 424 ms | × 0.72–0.87 | 44 MB | 9 %, × 0.98 | 50 %, × 0.92 |
|  |  | FFI: json_to_xml from JSON text that exists, 258 ms | × 1.37–1.44 |  | × 1.03 | × 1.17 |
|  |  | PHP: DOMDocument, 919 ms | × 0.33–0.42 |  | × 0.87 | × 0.56 |

The rows are PHP arrays, so FFI gets them as JSON text first, and
`json_encode()` plus the native conversion take longer than the fastest PHP
writer. That is `XMLWriter`, whose output is byte for byte the same, except
for 10,000 records in the third series, where concatenation was faster and
FFI beat `XMLWriter` by ×1.03. Only where the JSON text already
exists (a JSON response passed on as XML, a JSON column) is the native
conversion faster, ×1.37–1.54. `DOMDocument` takes 2.3–3 times as long as
`XMLWriter` and peaks at 420 MiB for 100,000 rows against 85 MiB. String
concatenation with `htmlspecialchars()` takes 0.96–1.24 times as long as
`XMLWriter` and writes broken XML for some inputs (see "Where the
implementations disagree").

### Form bodies

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 14 fields (1.8 kB) | http_build_query(), 1.4 µs | FFI floor: json_encode() + echo, 3.1 µs | × 0.44–0.49 | 1.8 kB | 1 %, × 0.99 | 9 %, × 0.90 |
|  |  | PHP: urlencode() per field + implode(), 2.9 µs | × 0.46–0.51 |  | × 0.99 | × 0.91 |
| 14 fields and 1,000 line items (234 kB) | http_build_query(), 400 µs | FFI floor: json_encode() + echo, 259 µs | × 1.54–1.58 | 234 kB | 2 %, × 1.01 | 18 %, × 1.07 |
|  |  | PHP: urlencode() per field + implode(), 1.5 ms | × 0.20–0.27 |  | × 0.95 | × 0.67 |
| 14 fields and a file of 1 MiB | concatenation with file_get_contents(), 149 µs | FFI floor: echo of the attachment, 125 µs | × 1.09–1.19 | 1.1 MB | 0 %, × 1.00 | 2 %, × 1.00 |
|  |  | floor: one copy of the attachment in PHP, 33 µs | × 3.16–5.24 |  | × 1.00 | × 1.01 |
|  |  | PHP: Guzzle MultipartStream with the file, read to a string, 366 µs | × 0.38–0.41 |  | × 1.00 | × 0.98 |
| 14 fields and a file of 10 MiB | concatenation with file_get_contents(), 8.1 ms | FFI floor: echo of the attachment, 6.0 ms | × 1.32–1.46 | 10 MB | 1 %, × 1.00 | 9 %, × 1.02 |
|  |  | floor: one copy of the attachment in PHP, 3.9 ms | × 1.93–2.20 |  | × 1.00 | × 1.05 |
|  |  | PHP: Guzzle MultipartStream with the file, read to a string, 12 ms | × 0.48–0.90 |  | × 1.00 | × 0.96 |

The library has no form encoder; its rows are floors. For a small form the
floor alone costs twice `http_build_query()`. For 1,000 line items a native
encoder could at best be ×1.5 faster, on 2 % of the job. A multipart body
is mostly a copy of the file: concatenation with `file_get_contents()` comes
within ×1.1–1.5 of the FFI floor and within ×2–5 of a single copy in PHP.
Sending 1 MiB at 100 Mbit/s takes 84 ms; building the body takes 0.15 ms.
The Guzzle row reads the stream into one string, which Guzzle's curl
handler does for bodies under 1,000,000 bytes; it reads larger bodies piece
by piece while curl sends them. The multipart rows are the noisiest of all
(see "How stable the figures are").

### CSV to NDJSON

The series of 2026-12-06 compared only with `fgetcsv()`, the fastest of the
PHP readers measured then but not the fastest PHP; the faster reader
follows below the table.

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 10,000 records (2.7 MB) | fgetcsv() + json_encode() per record, 109 ms | FFI: csv_json to NDJSON, 13 ms | × 8.25–8.62 | 3.7 MB | 27 %, × 1.31 | 78 %, × 3.22 |
| 10,000 records (2.7 MB) | fgetcsv() + fwrite() per record, 110 ms | FFI: csv file to NDJSON file, 10 ms | × 10.5–10.9 | 3.7 MB | 27 %, × 1.32 | 79 %, × 3.48 |
| 200,000 records (53 MB) | fgetcsv() + json_encode() per record, 2.29 s | FFI: csv_json to NDJSON, 272 ms | × 8.30–8.71 | 75 MB | 28 %, × 1.32 | 79 %, × 3.31 |
| 200,000 records (53 MB) | fgetcsv() + fwrite() per record, 2.17 s | FFI: csv file to NDJSON file, 197 ms | × 10.7–11.2 | 75 MB | 27 %, × 1.32 | 78 %, × 3.47 |

The one request body where native code wins clearly: reading CSV and
writing one JSON object per record. The output is text, so FFI pays no
`json_decode()`. With files on both sides the library opens the paths
itself, so `open_basedir` and PHP's stream wrappers do not apply to them.
The NDJSON body is 40 % larger than the CSV; at 100 Mbit/s sending it takes
2.6–2.8 times as long as PHP takes to build it.

`fgetcsv()` is not the fastest PHP for this. One anchored `preg_match_all()`
over the whole text (`csvRecordsWithPcre()` in `baselines.php`, which checks
that the matches cover the input and that every record has as many fields
as the header) returns the same records, and its NDJSON is byte for byte the
same. The three series `csv-pcre-1..3` of 2026-12-08 (another machine, see
above) compare all of them; the speed-up is against that reader:

| Input | PHP: preg_match_all() + json_encode() per record, against fgetcsv() | FFI: csv_json to NDJSON | FFI: csv file to NDJSON file, against file_get_contents() + preg_match_all() + one write | 100 Mbit/s: job, string; file | 1 Gbit/s: job, string; file |
|---|---|---|---|---|---|
| 10,000 records | × 2.70–3.68 | × 2.56–3.39 | × 3.29–3.59 | × 1.08–1.12; × 1.10–1.12 | × 1.53–1.81; × 1.72–1.82 |
| 200,000 records | × 1.91–2.30 | × 5.04–5.41 | × 5.38–6.82 | × 1.21–1.23; × 1.22–1.28 | × 2.41–2.59; × 2.50–2.88 |

Against the faster PHP, FFI keeps a clear factor here, larger for the
larger input, but the job at 100 Mbit/s gets only ×1.08–1.28 shorter instead
of ×1.31–1.32, because the PHP share of the job falls to 12–26 %. The PHP
file variant reads the whole file into memory; `fgetcsv()` with `fwrite()`
does not.

## Reading a response

### JSON to arrays

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| problem document (288 B) | json_decode() to arrays, 840 ns | FFI floor: echo without parsing, 537 ns | × 1.34–1.56 | 206 B gzip, gunzip 2.4 µs | 4 %, × 1.02 | 17 %, × 1.07 |
|  |  | simdjson: simdjson_decode() to arrays, 357 ns | × 2.29–2.37 |  | × 1.03 | × 1.11 |
| 15 objects (20 kB) | json_decode() to arrays, 64 µs | FFI floor: echo without parsing, 1.3 µs | × 47.9–49.4 | 5.4 kB gzip, gunzip 33 µs | 12 %, × 1.14 | 46 %, × 1.81 |
|  |  | simdjson: simdjson_decode() to arrays, 23 µs | × 2.67–2.76 |  | × 1.08 | × 1.41 |
| 1,500 objects (2.0 MB) | json_decode() to arrays, 8.3 ms | FFI floor: echo without parsing, 486 µs | × 14.6–22.2 | 424 kB gzip, gunzip 6.3 ms | 17 %, × 1.19 | 46 %, × 1.76 |
|  |  | simdjson: simdjson_decode() to arrays, 3.5 ms | × 2.33–2.76 |  | × 1.11 | × 1.36 |
| 15,000 objects (20 MB) | json_decode() to arrays, 112 ms | FFI floor: echo without parsing, 21 ms | × 5.23–6.43 | 4.2 MB gzip, gunzip 103 ms | 20 %, × 1.20 | 45 %, × 1.58 |
|  |  | simdjson: simdjson_decode() to arrays, 70 ms | × 1.50–1.82 |  | × 1.08 | × 1.20 |

FFI cannot return PHP arrays. A native decoder would hand back a string, and
PHP would have to build the arrays from it again. simdjson parses at native
speed and still needs 36–67 % of the time of `json_decode()`, because it
builds the same arrays. An FFI decoder would add the copy of the text, which
is the floor in the table (2–19 % of `json_decode()` for the list responses,
two thirds for the problem document), and PHP's parse of whatever it
returned. None was built. The native route to arrays is an extension:
simdjson is ×1.5–2.8 faster, peaks at 142 MiB of process memory against 82
MiB for 20 MB of JSON, and is a third-party extension, built here from a
commit of 2022-10-24, that has to be built for each PHP version. Objects
(`stdClass`) instead of arrays take 1.03–1.09 times as long.

### JSON: one value

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| problem document (288 B) | json_decode() and array access, 884 ns | simdjson: simdjson_key_value(), 180 ns | × 4.83–4.92 | 206 B gzip, gunzip 2.4 µs | 4 %, × 1.04 | 18 %, × 1.17 |
| 15 objects (20 kB) | json_decode() and array access, 63 µs | simdjson: simdjson_key_value(), 6.3 µs | × 9.84–10.2 | 5.4 kB gzip, gunzip 33 µs | 12 %, × 1.12 | 46 %, × 1.70 |
| 1,500 objects (2.0 MB) | json_decode() and array access, 8.4 ms | simdjson: simdjson_key_value(), 1.0 ms | × 7.97–8.94 | 424 kB gzip, gunzip 6.3 ms | 17 %, × 1.18 | 46 %, × 1.68 |
| 15,000 objects (20 MB) | json_decode() and array access, 105 ms | simdjson: simdjson_key_value(), 17 ms | × 6.17–6.80 | 4.2 MB gzip, gunzip 103 ms | 19 %, × 1.19 | 43 %, × 1.58 |

Reading one member (`status` of the problem document, `meta.total` of a list
response) without building the arrays. The library has no such function.
Through FFI the call and the string would add about 0.2 µs to the scan
itself, because FFI passes a string to the library without copying it
(see "The boundary"): nothing for the lists, as much as the whole lookup
in simdjson for the problem document.

### JSON: some members of every object

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 5,000 objects (6.6 MB) | json_decode() + array_column() (column lists), 31 ms | FFI: json_project + json_decode(), 12 ms | × 2.47–2.77 | 1.4 MB gzip, gunzip 28 ms | 18 %, × 1.13 | 44 %, × 1.37 |
|  |  | FFI: json_project, JSON text only, 9.3 ms | × 3.19–3.51 |  | × 1.15 | × 1.45 |
|  |  | PHP: json_decode() + array_map(), 33 ms | × 0.93–0.95 |  | × 0.99 | × 0.97 |
| 50,000 objects (66 MB) | json_decode() + array_column() (column lists), 394 ms | FFI: json_project + json_decode(), 130 ms | × 2.98–3.09 | 14 MB gzip, gunzip 356 ms | 21 %, × 1.16 | 46 %, × 1.44 |
|  |  | FFI: json_project, JSON text only, 104 ms | × 3.64–3.85 |  | × 1.18 | × 1.51 |
|  |  | PHP: json_decode() + array_map(), 414 ms | × 0.89–1.00 |  | × 0.99 | × 0.98 |

Three of 30 members of every object, the shape of a list response that
feeds a table. The library scans the text and returns JSON with only those
members, which `json_decode()` turns into arrays: ×2.5–3.1, and the process
peaks at 31 MiB instead of 294 MiB, because PHP never holds the whole
document as arrays. The projection does not check escapes or nesting depth
inside the members it skips: there it accepts input that `json_decode()`
refuses.

### Error responses

| Step | CPU |
|---|---|
| PHP: `json_decode()` of an RFC 9457 problem document of 288 bytes to arrays | 840 ns |
| PHP: `json_decode()` and reading one member | 884 ns |
| PHP: `json_encode()` of the same document | 547 ns |
| simdjson: `simdjson_decode()`; `simdjson_key_value()` | 357 ns; 180 ns |
| FFI: a call that does nothing | 41 ns |
| FFI floor: the 288 bytes passed in and copied out, nothing parsed | 537 ns |
| FFI: `FFI::cdef()` with the header and an ABI check, in a process that has loaded the library before | 148 µs (134–164 µs) |
| FFI: the same, the first time in a new process (2026-12-08, another machine; `ffi-first-load-payload.json`) | 452–696 µs, 2.0–3.9 times a further load in the same process |
| Decompressing the 206 bytes of gzip | 2.4 µs |
| Transfer of 206 bytes at 100 Mbit/s, without latency | 16 µs |

An error response is small. An FFI call that only copies it in and out
already costs two thirds of decoding it with `json_decode()`, before
anything is parsed, and loading the library costs as much as decoding 175 of
them in a process that has loaded it before, and 350–700 the first time. Once the round trip of the request is counted, even one millisecond,
decoding is below 0.1 % of the job. Building a problem document is the same
picture in the other direction.

### XML to rows: the extension index of the TYPO3 Extension Repository

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 3,200 versions (5.2 MB) | ext/xml SAX handlers, 44 ms | FFI: xml_rows + json_decode(), 40 ms | × 1.05–1.12 | 780 kB gzip, gunzip 15 ms | 36 %, × 1.04 | 68 %, × 1.07 |
|  |  | FFI: xml_rows, JSON text only, 24 ms | × 1.72–1.87 |  | × 1.20 | × 1.46 |
|  |  | extension: rows as PHP arrays, 19 ms | × 2.19–2.33 |  | × 1.26 | × 1.63 |
| 3,200 versions (5.2 MB), with Core's conversions | port of Core's ExtensionXmlParser (SAX), 49 ms | FFI: xml_rows + json_decode() + Core conversions, 46 ms | × 1.02–1.13 | 780 kB gzip, gunzip 15 ms | 39 %, × 1.02 | 70 %, × 1.04 |
|  |  | extension: rows as PHP arrays + Core conversions, 24 ms | × 2.02–2.20 |  | × 1.25 | × 1.55 |
| 32,000 versions (52 MB) | ext/xml SAX handlers, 446 ms | FFI: xml_rows + json_decode(), 428 ms | × 1.04–1.11 | 7.8 MB gzip, gunzip 289 ms | 33 %, × 1.01 | 56 %, × 1.02 |
|  |  | FFI: xml_rows, JSON text only, 264 ms | × 1.58–1.83 |  | × 1.16 | × 1.30 |
|  |  | extension: rows as PHP arrays, 188 ms | × 2.28–2.52 |  | × 1.23 | × 1.48 |
| 32,000 versions (52 MB), with Core's conversions | port of Core's ExtensionXmlParser (SAX), 475 ms | FFI: xml_rows + json_decode() + Core conversions, 462 ms | × 0.97–1.04 | 7.8 MB gzip, gunzip 289 ms | 34 %, × 1.01 | 57 %, × 1.02 |
|  |  | extension: rows as PHP arrays + Core conversions, 226 ms | × 2.05–2.10 |  | × 1.22 | × 1.43 |

### XML to rows: XLIFF

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 10,000 trans-units (2.4 MB) | ext/xml SAX handlers, 26 ms | FFI: xml_rows + json_decode(), 19 ms | × 1.29–1.35 | 315 kB gzip, gunzip 5.3 ms | 46 %, × 1.14 | 77 %, × 1.25 |
|  |  | FFI: xml_rows, JSON text only, 12 ms | × 2.07–2.13 |  | × 1.32 | × 1.69 |
|  |  | extension: rows as PHP arrays, 11 ms | × 2.22–2.34 |  | × 1.35 | × 1.76 |
| 419,428 trans-units (102 MB) | ext/xml SAX handlers, 1.20 s | FFI: xml_rows + json_decode(), 960 ms | × 1.25–1.30 | 13 MB gzip, gunzip 674 ms | 41 %, × 1.09 | 61 %, × 1.14 |
|  |  | FFI: xml_rows, JSON text only, 573 ms | × 2.05–2.17 |  | × 1.27 | × 1.46 |
|  |  | extension: rows as PHP arrays, 525 ms | × 2.27–2.41 |  | × 1.30 | × 1.52 |

### XML to rows: the other PHP readers

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 3,200 versions (5.2 MB) | ext/xml SAX handlers, 44 ms | PHP: XMLReader, 45 ms | × 0.93–0.98 | 780 kB gzip, gunzip 15 ms | 36 %, × 0.99 | 68 %, × 0.98 |
|  |  | PHP: XMLReader + SimpleXML per record, 53 ms | × 0.81–0.83 |  | × 0.93 | × 0.88 |
|  |  | PHP: SimpleXML, whole document, 49 ms | × 0.82–0.94 |  | × 0.96 | × 0.93 |
|  |  | PHP: SimpleXML JSON idiom + loop to rows, 91 ms | × 0.45–0.55 |  | × 0.72 | × 0.58 |
|  |  | PHP: SimpleXML JSON idiom (nested array), 86 ms | × 0.48–0.58 |  | × 0.74 | × 0.61 |
| 32,000 versions (52 MB) | ext/xml SAX handlers, 446 ms | PHP: XMLReader, 476 ms | × 0.92–0.95 | 7.8 MB gzip, gunzip 289 ms | 33 %, × 0.98 | 56 %, × 0.96 |
|  |  | PHP: XMLReader + SimpleXML per record, 542 ms | × 0.81–0.85 |  | × 0.93 | × 0.89 |
|  |  | PHP: SimpleXML, whole document, 504 ms | × 0.83–0.89 |  | × 0.96 | × 0.93 |
|  |  | PHP: SimpleXML JSON idiom + loop to rows, 1.13 s | × 0.37–0.43 |  | × 0.66 | × 0.54 |
|  |  | PHP: SimpleXML JSON idiom (nested array), 1.07 s | × 0.40–0.49 |  | × 0.69 | × 0.56 |
| 10,000 trans-units (2.4 MB) | ext/xml SAX handlers, 26 ms | PHP: XMLReader, 28 ms | × 0.93–0.95 | 315 kB gzip, gunzip 5.3 ms | 46 %, × 0.97 | 77 %, × 0.96 |
|  |  | PHP: SimpleXML, whole document, 30 ms | × 0.80–0.96 |  | × 0.94 | × 0.91 |
|  |  | PHP: SimpleXML JSON idiom + loop to rows, 53 ms | × 0.45–0.56 |  | × 0.68 | × 0.56 |
| 419,428 trans-units (102 MB) | ext/xml SAX handlers, 1.20 s | PHP: XMLReader, 1.32 s | × 0.88–0.93 | 13 MB gzip, gunzip 674 ms | 41 %, × 0.96 | 61 %, × 0.94 |
|  |  | PHP: SimpleXML, whole document, 1.43 s | × 0.79–0.88 |  | × 0.93 | × 0.89 |
|  |  | PHP: SimpleXML JSON idiom + loop to rows, 3.72 s | × 0.31–0.34 |  | × 0.54 | × 0.44 |

The fastest PHP reader is ext/xml with SAX handlers, which TYPO3 Core uses
for the extension index. XMLReader and SimpleXML objects take 1.02–1.27
times as long; the idiom `json_decode(json_encode(simplexml_load_string()))`
takes 1.7–3.2 times as long.

Through FFI the native reader returns JSON text, and `json_decode()` of that
text costs about a third of the SAX run in PHP (0.30–0.38 of it, per series,
for the larger inputs); the native reader itself, which writes JSON text, is
only ×1.6–2.2 as fast as SAX, so the FFI path is ×0.97–1.35. For a caller that stores or passes on JSON text it is ×1.6–2.2.
The same Rust reader inside a PHP extension, which builds the arrays itself,
is ×2.0–2.5, also with Core's conversions applied to every row in PHP. The
transfer of the compressed index at 100 Mbit/s takes longer than parsing it
in PHP (624 ms against 446 ms for 32,000 versions), and decompressing it
takes another 289 ms; for XLIFF the transfer takes about as long as parsing.

On the way, one PHP 8.3 behaviour turned up that real code can meet: one
`xml_parse()` call with a whole document longer than 10,000,000 bytes fails
with "No memory", after the handlers have seen the whole document.
libxml2's push parser refuses such a chunk unless it runs with
`XML_PARSE_HUGE`, which ext/xml offers only from PHP 8.4 on
(`XML_OPTION_PARSE_HUGE`). Feeding the parser in chunks, as Core does with
4 kB, avoids it; all SAX figures here are taken that way.

### CSV to rows

The series of 2026-12-06 compared only with `fgetcsv()`, the fastest of the
PHP readers measured then but not the fastest PHP; the faster reader
follows below the table.

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| 10,000 records (2.7 MB) | fgetcsv() on php://memory, escape '', 94 ms | FFI: csv_json + json_decode(), 26 ms | × 3.40–3.71 | 622 kB gzip, gunzip 9.8 ms | 61 %, × 1.79 | 86 %, × 2.65 |
|  |  | FFI: csv_json, JSON text only, 12 ms | × 7.39–8.04 |  | × 2.14 | × 4.04 |
|  |  | extension: rows as PHP arrays, 9.0 ms | × 9.32–11.0 |  | × 2.24 | × 4.57 |
| 200,000 records (53 MB) | fgetcsv() on php://memory, escape '', 1.98 s | FFI: csv_json + json_decode(), 657 ms | × 2.89–3.12 | 12 MB gzip, gunzip 374 ms | 59 %, × 1.65 | 81 %, × 2.17 |
|  |  | FFI: csv_json, JSON text only, 277 ms | × 6.62–7.45 |  | × 2.03 | × 3.27 |
|  |  | extension: rows as PHP arrays, 250 ms | × 7.50–8.37 |  | × 2.07 | × 3.39 |

CSV is where PHP is slowest against native code: `fgetcsv()` with
`array_combine()` costs about 10 µs per record of 10 fields, the extension
1.2 µs. Parsing is about 60 % of the job at 100 Mbit/s, so the job gets
×1.6–1.8 shorter through FFI and ×2.1–2.2 shorter with the extension.
`str_getcsv()` per line, a common shortcut, cannot read this CSV at all,
because quoted fields hold line breaks.

`fgetcsv()` is not the fastest PHP reader. One anchored `preg_match_all()`
over the whole text, with a check that the matches cover the input and that
every record has as many fields as the header (`csvRecordsWithPcre()` in
`baselines.php`), returns the same rows. The series `csv-pcre-1..3` of
2026-12-08 ran on another machine (see above); the speed-up is against that
reader, and the job uses the wire sizes and gunzip times of 2026-12-06:

| Input | PHP: preg_match_all(), against fgetcsv() | FFI: csv_json + json_decode() | FFI: csv_json, JSON text only | extension: rows as PHP arrays | 100 Mbit/s: PHP share; job FFI, extension | 1 Gbit/s: job FFI, extension |
|---|---|---|---|---|---|---|
| 10,000 records | × 4.01–4.40 | × 0.83–0.85 | × 1.87–1.99 | × 2.39–2.48 | 33–34 %; × 0.94–0.95, × 1.23–1.26 | × 0.88–0.90, × 1.62–1.67 |
| 200,000 records | × 2.25–2.90 | × 1.08–1.48 | × 2.50–2.96 | × 3.23–3.81 | 41–47 %; × 1.03–1.18, × 1.40–1.53 | × 1.05–1.31, × 1.86–2.14 |

Against this reader the rows through FFI and `json_decode()` are slower for
10,000 records and up to ×1.5 faster for 200,000; the extension stays
×2.4–3.8 faster, and the job ×1.23–1.53 shorter at 100 Mbit/s instead of
×2.07–2.24. The regular expression holds the text, the matches and the rows
at once: for 200,000 records it peaked at 441 MiB, against 291 MiB for
`fgetcsv()`, 375 MiB for FFI and 239 MiB for the extension
(`csv-pcre-memory.json`).

### HTML to fields

| Input | Fastest PHP, CPU | Compared with, CPU | Speed-up | On the wire | 100 Mbit/s: PHP share, job | 1 Gbit/s: PHP share, job |
|---|---|---|---|---|---|---|
| page of 101 kB | regular expressions + strip_tags(), 369 µs | FFI: html_extract + json_decode(), 1.6 ms | × 0.23–0.24 | 17 kB gzip, gunzip 232 µs | 19 %, × 0.61 | 50 %, × 0.37 |
|  |  | PHP: DOMDocument::loadHTML() + XPath, 3.2 ms | × 0.11–0.12 |  | × 0.41 | × 0.21 |
| page of 1.0 MB | regular expressions + strip_tags(), 4.4 ms | FFI: html_extract + json_decode(), 17 ms | × 0.22–0.26 | 155 kB gzip, gunzip 1.8 ms | 24 %, × 0.59 | 59 %, × 0.37 |
|  |  | PHP: DOMDocument::loadHTML() + XPath, 57 ms | × 0.07–0.08 |  | × 0.26 | × 0.12 |

The task: title, meta description, links and the visible text of a page.
On these generated pages regular expressions with `strip_tags()` are the
fastest by far, but they are no parser and return something else than an
HTML5 parser on 7 of the 25 HTML edge cases. `DOMDocument::loadHTML()`
uses libxml2's HTML 4 parser, which builds other trees than browsers do
(10 of 25 differ; a page without a charset declaration is read as
ISO-8859-1). The native function uses html5ever, a parser that follows the
WHATWG specification, and is ×2.0–2.1 faster than `DOMDocument` for 100 kB
and ×3.0–3.3 for 1 MB. PHP 8.4 brings an HTML5 parser of its own
(`Dom\HTMLDocument`); PHP 8.3, which took these series, has none. TYPO3 Core
records for it, at commit `9da8f0d`, about 8 ms instead of about 130 ms with
masterminds/html5 for parsing and serialising about 510 KB on PHP 8.5
(changelog `Important-111440-HtmlTransformationUsesNativeHtml5Parser.rst`).

## Imports with a database

Two imports measured end to end into SQLite in the same process: the
extension index as TYPO3 Core imports it (Core's parser and conversions,
50 rows of 25 columns per statement, only the versions Core keeps), and
the CSV table (50 rows of 10 columns per statement). 50 rows is Core's
chunk on MySQL and PostgreSQL. On SQLite Core writes 39 rows per statement,
because it keeps below SQLite's 999 bound parameters
(`BulkExtensionRepositoryWriter` and `PlatformInformation` at `9da8f0d`);
the series used 50 and were not repeated with 39. "As Core" below means
Core's transactions and statements, with the chunk of a database server.
The port of Core's conversions omits Core's `?: ''` before the state, the
category and seven text fields, so a value `"0"` would give state 0 and
category 0 where Core stores 999 and 4; the synthetic index holds no such
value, and all three paths share the port, so the tables agree. The times here are
elapsed times, because SQLite waits for the disk when it commits and that
wait is part of an import; the CPU share is given beside it. "Outside PDO"
is parsing, conversions and parameter lists, the part that native code
can shorten. "Bound" is the factor if that part took no time at all. The
ranges cover the three plain series of the database share.

| Import | Database | PHP import, elapsed | outside PDO: elapsed, CPU | FFI: import | extension: import | bound |
|---|---|---|---|---|---|---|
| ter.import, 3,200 versions (966 rows written) | none (parsing and rows) | 48 ms | 100 % | × 1.05–1.15 | × 2.17–2.37 | – |
|  | SQLite in memory, one transaction | 60 ms | 82–83 %, 82–83 % | × 1.04–1.08 | × 1.80–1.87 | × 5.47–6.00 |
|  | SQLite file, one transaction | 64 ms | 76–77 %, 80–82 % | × 1.06–1.11 | × 1.48–1.72 | × 4.15–4.36 |
|  | SQLite file, a transaction per statement (as Core) | 93 ms | 51–54 %, 69–74 % | × 1.02–1.06 | × 1.35–1.40 | × 2.05–2.18 |
| ter.import, 32,000 versions (9,477 rows written) | none (parsing and rows) | 477 ms | 100 % | × 0.99–1.02 | × 1.91–2.02 | – |
|  | SQLite in memory, one transaction | 610 ms | 80–81 %, 79–81 % | × 0.98–1.02 | × 1.48–1.63 | × 4.89–5.33 |
|  | SQLite file, one transaction | 643 ms | 77–78 %, 79–80 % | × 0.95–1.00 | × 1.49–1.60 | × 4.30–4.56 |
|  | SQLite file, a transaction per statement (as Core) | 1.28 s | 43–44 %, 66–68 % | × 1.00–1.08 | × 1.26–1.32 | × 1.75–1.79 |
| csv.import, 10,000 records (10,000 rows written) | none (parsing and rows) | 94 ms | 100 % | × 2.85–3.13 | × 7.72–9.21 | – |
|  | SQLite in memory, one transaction | 130 ms | 74–75 %, 73–75 % | × 1.93–2.26 | × 2.86–3.31 | × 3.78–4.00 |
|  | SQLite file, one transaction | 142 ms | 68–70 %, 72–74 % | × 1.85–1.92 | × 2.51–2.72 | × 3.11–3.28 |
|  | SQLite file, a transaction per statement | 495 ms | 22 %, 45–48 % | × 1.13–1.34 | × 1.24–1.32 | × 1.28–1.29 |
| csv.import, 200,000 records (200,000 rows written) | none (parsing and rows) | 1.86 s | 100 % | × 2.33–2.42 | × 4.90–5.52 | – |
|  | SQLite in memory, one transaction | 2.70 s | 70–73 %, 69–73 % | × 1.76–1.81 | × 2.25–2.53 | × 3.29–3.72 |
|  | SQLite file, one transaction | 2.83 s | 68–69 %, 71–72 % | × 1.75–1.81 | × 2.17–2.48 | × 3.15–3.24 |
|  | SQLite file, a transaction per statement | 11.78 s | 18–20 %, 41–43 % | × 1.03–1.20 | × 1.05–1.27 | × 1.23–1.24 |

Core writes without an explicit transaction, so every statement commits on
its own. There the database takes about half of the index import and four
fifths of the CSV import. FFI shortens the index import by ×1.00–1.08, the
extension by ×1.26–1.40, and no parser could do better than ×1.75–2.18. With
one transaction around the import, parsing is two thirds to four fifths of
it, and the extension reaches ×1.5–1.9 for the index and ×2.2–3.3 for the
CSV table; FFI helps the CSV import (×1.8–2.3) and not the index import.
These CSV factors are against `fgetcsv()`; against one `preg_match_all()`
they shrink, see below.

These factors count every difference in the time inside PDO as a gain of
the parser, although every path issues the same statements. That time
differed between the paths of one series by up to 23 % (in the third
series, CSV of 10,000 records in memory, the native paths spent 21–23 %
less time in PDO than PHP). Where the measured factor exceeds the Amdahl
prediction of the report (`derived.<target>.<path>.predictedOverall`), or
even the bound, as for the CSV import with a commit per statement
(×1.13–1.34 and ×1.24–1.32 against a bound of ×1.28–1.29, and ×1.05–1.27
against ×1.23–1.24), the excess is noise of the database and not a gain of
the parser. Read the upper ends of the ranges with that in mind.

The CSV import was measured again on 2026-12-08 (`csv-pcre-db-1..3.json`,
another machine, see above) with a fourth feed that reads the rows with one
`preg_match_all()`. Against that feed, elapsed time, the native paths gain
little:

| csv.import | FFI | extension |
|---|---|---|
| parsing and rows only, 10,000 and 200,000 records | × 0.62–0.88 | × 1.68–1.91 |
| SQLite in memory, one transaction | × 0.78–1.06 | × 1.07–1.65 |
| SQLite file, one transaction | × 0.76–1.03 | × 0.98–1.25 |
| SQLite file, a transaction per statement | × 0.43–1.04 | × 1.01–1.16 |

The ×0.43 is the first series with 10,000 records, where FFI spent 1.73 s
in PDO against 0.72 s for the regular expression; the database noise of
the paragraph above is larger than the parser's share there. Without it
FFI reaches ×0.93–1.04 with a commit per statement. With a fast PHP reader
the CSV import is no case for FFI, and the extension saves at most two
fifths of the time.

What writing a row cost in the PHP import, the time inside PDO per row
written as the middle of the three series, for the smaller and the larger
input:

| Rows | SQLite in memory, one transaction | SQLite file, one transaction | SQLite file, a transaction per statement |
|---|---|---|---|
| CSV, 10 columns | 3.3–3.8 µs | 4.4–4.5 µs | 38–48 µs |
| Extension index, 25 columns | 11–13 µs | 15 µs | 46–79 µs |

PHP reads a CSV record in about 10 µs and an XLIFF trans-unit in about
3 µs, so in one transaction parsing and writing are of the same order, and
with a commit per statement the database dominates. A database server
costs more per statement than SQLite in the same process: a round trip to
the server, and the server's own work. For a server, the shares of parsing
in this section are upper estimates.

**XLIFF in TextDB.** The TYPO3 extension TextDB imports XLIFF files. Its
repository records an import of the same size done entirely in Rust:
<https://github.com/lufox-digital/t3x-nr-textdb>, branch
`feature/rust-ffi-bulk-optimization`, file
`PERFORMANCE_OPTIMIZATION_JOURNEY.md` (commit 014969e, 2025-11-18). For a
100 MB file with 419,428 records it gives parsing 0.48 s, conversion
0.18 s and database 11.19 s for UPDATEs batched 500 rows per statement on
MySQL, on another machine. The XLIFF workload here has the same record
count: PHP's SAX reader takes 1.20 s, the extension 0.52 s, FFI with
`json_decode()` 0.96 s. Set beside 11.19 s of database time, parsing in
PHP would be about a tenth of that import; the extension would shorten it
by about 5 %, FFI by about 2 %. Two machines and two databases: an order
of magnitude, nothing more.

## Many small files: the label files of TYPO3 Core

The XML that every TYPO3 installation parses is not a response but its own
labels: XLIFF documents of a few kilobytes, a few hundred of them in Core
alone. `measure-label-files.php` parses the label files of TYPO3 Core main
at commit `9da8f0d` (2026-12-05, version 15.0.0-dev) with three
implementations. Their results are equal for all 330 files, key for key
and in the same order:

- **PHP**: a port of Core's `XliffLoader` at that commit:
  `simplexml_load_string()`, XLIFF 1.2 and 2.0, `xml:space`, `approved`
  and units marked with `x-unused-since`. Core turns plural groups into
  ICU strings; no file of Core has one, so the port leaves them out.
- **FFI**: the native XML record reader through FFI, one row per
  `trans-unit` (in XLIFF 2.0 per `segment`) with the language of the file
  as an inherited value, `json_decode()` of the rows, and the same mapping
  to labels in PHP.
- **extension**: the same reader as a PHP extension that returns the rows
  as arrays, and the same mapping.

Two sets, each timed as one pass over all its files, in three series of
15 rounds:

- **labels**: every `*.xlf` below `typo3/sysext` except tests, the
  styleguide extension and the ISO lists. 213 files, 953,811 bytes (median
  1,829, largest 70,441), 6,880 labels; 192 files in XLIFF 1.2, 21 in 2.0.
  None of them is a translation: translations come as language packs.
- **iso**: the country and language names of `EXT:core`, the two English
  files and 115 translations. 117 files, 7,173,136 bytes (median 66,010,
  largest 78,396), 48,157 labels.

| Set | PHP, CPU per pass (per file) | FFI: rows + `json_decode()` + mapping | extension: rows as arrays + mapping | FFI floor: copy each file, parse nothing | Cache write after the parse: elapsed (CPU) |
|---|---|---|---|---|---|
| labels, 213 files | 16.9 ms (79 µs) | 9.8 ms, × 1.67–1.76 | 6.5 ms, × 2.52–2.67 | 0.17 ms (0.8 µs per file) | 22.7 ms (7.7 ms) |
| iso, 117 files | 111 ms (950 µs) | 74 ms, × 1.47–1.53 | 48 ms, × 2.24–2.34 | 0.70 ms (6 µs per file) | 15.9 ms (6.8 ms) |

Single files of the label set:

| File | PHP, CPU | FFI | extension |
|---|---|---|---|
| smallest: `frontend/…/general.xlf`, 258 bytes, one label | 20 µs | 3.6 µs, × 5.52–5.66 | 2.1 µs, × 9.68–9.77 |
| median: `redirects/…/Modules/qrcodes.xlf`, 1,829 bytes, 13 labels | 29 µs | 16 µs, × 1.74–1.80 | 11 µs, × 2.52–2.65 |
| largest: `form/…/Database.xlf`, 70,441 bytes, 455 labels | 794 µs | 569 µs, × 1.39–1.40 | 370 µs, × 2.15 |

The cache write is what Core does next with each result: the cache `l10n`
(`VariableFrontend` with `SimpleFileBackend`) serializes the array and
writes it to a file. The script times `serialize()` and
`file_put_contents()` of the PHP results; Core builds a Symfony message
catalogue from each file and converts it back before it writes
(`LocalizationFactory`), and that part is not measured.

- **The native readers are faster on every file, and the smaller the
  file, the larger the factor.** PHP pays 20 µs for the single label of
  the smallest file, the native readers 2–4 µs.
- **The boundary is cheap here.** Copying a label file through FFI and
  back costs 0.8 µs. The two native variants differ only in how the rows
  reach PHP: JSON text and `json_decode()` cost 3.2–3.4 ms of the 9.8 ms
  per pass.
- **The saving is milliseconds.** One pass over Core's labels saves
  9.8–10.8 ms of CPU with the extension and 6.5–7.5 ms through FFI.
  Loading the library through FFI the first time in a process costs
  2.0–3.9 times the 0.15 ms of a further load, the saving of about 10–20
  files.
- **The cache write takes longer than the native parse.** For the label
  set the write takes 22.4–23.7 ms per pass, two thirds of it outside the
  CPU time of the process. Parse and write together get ×1.36–1.37
  shorter with the extension and ×1.22–1.23 shorter through FFI. For the
  ISO lists, whose median file is 36 times as large, the parse dominates:
  ×1.94–2.02 with the extension, ×1.39–1.45 through FFI. Core's catalogue
  building would make both factors smaller.
- **Core parses a label file only when its cache entry is missing**:
  after the system caches are flushed, in `typo3 cache:warmup`, and for a
  language and file that nobody requested since. A warm installation
  reads serialized arrays and parses no XLIFF.

Where the native mapping is narrower than Core: it refuses plural groups
and units inside groups, both of which Core reads; the native variants
recognize XLIFF 2.0 by the root element; and the native reader returns
the text of every descendant of `source` and `target`, where SimpleXML
returns only the element's own text. None of this occurs in Core's files,
so the results are equal there. Label files of other extensions can
differ.

## Peak memory

One process per implementation and one run each. "Process" is the peak
resident set size above the level before the operation, including the
memory of libxml2 and of the native library; "PHP allocator" is what
`memory_limit` sees. MiB:

| Workload | Implementation | Process | PHP allocator |
|---|---|---|---|
| JSON list, 15,000 objects (20 MB) | PHP: `json_decode()` to arrays | 82 | 82 |
|  | simdjson: `simdjson_decode()` | 142 | 82 |
| 3 of 30 members, 50,000 objects (66 MB) | PHP: `json_decode()` + `array_map()` | 294 | 293 |
|  | FFI: `json_project` + `json_decode()` | 31 | 30 |
| Extension index, 32,000 versions (52 MB) | PHP: ext/xml SAX handlers | 112 | 111 |
|  | PHP: XMLReader | 168 | 118 |
|  | PHP: SimpleXML, whole document | 391 | 118 |
|  | PHP: SimpleXML JSON idiom + loop to rows | 512 | 195 |
|  | FFI: `xml_rows` + `json_decode()` | 162 | 161 |
|  | FFI: `xml_rows`, JSON text only | 89 | 44 |
|  | extension: rows as PHP arrays | 91 | 91 |
| XLIFF, 419,428 trans-units (102 MB) | PHP: ext/xml SAX handlers | 292 | 290 |
|  | PHP: XMLReader | 403 | 304 |
|  | PHP: SimpleXML, whole document | 949 | 272 |
|  | FFI: `xml_rows` + `json_decode()` | 376 | 376 |
|  | extension: rows as PHP arrays | 259 | 259 |
| CSV, 200,000 records (53 MB) | PHP: `fgetcsv()` | 291 | 291 |
|  | PHP: one `preg_match_all()` (2026-12-08, `csv-pcre-memory.json`) | 441 | 443 |
|  | FFI: `csv_json` + `json_decode()` | 375 | 375 |
|  | extension: rows as PHP arrays | 239 | 239 |
| CSV file to NDJSON file, 200,000 records | PHP: `fgetcsv()` + `fwrite()` per record; FFI: file to file | 0 | 0 |
| Rows to XML, 100,000 rows (44 MB of XML) | PHP: XMLWriter | 85 | 42 |
|  | PHP: DOMDocument | 420 | 42 |
|  | PHP: concatenation | 86 | 84 |
|  | FFI: `json_encode()` + `json_to_xml` | 122 | 79 |
| HTML, page of 1 MB | PHP: `DOMDocument::loadHTML()` + XPath | 17 | 8 |
|  | FFI: `html_extract` + `json_decode()` | 7 | 0 |

The FFI path to arrays needs more memory than PHP's own readers, because
the JSON text and the arrays exist at the same time. The extension needs
less. Memory that libxml2 or the native library allocates is not counted
against `memory_limit`: SimpleXML holds the 102 MB XLIFF document in
949 MiB, of which PHP sees 272 MiB. Streaming from file to file needs
memory that grows with the longest record, not with the input, in PHP as
in native code; the native file variant has no limit on that record (see
`README.md`, "Known defects").

## The boundary

CPU per call, the middle of the plain series:

| Call | 0 B | 1 KiB | 1 MiB |
|---|---|---|---|
| FFI: a call that does nothing | 41 ns | 40 ns | 46 ns |
| FFI: pass a string, read nothing | 174 ns | 176 ns | 214 ns |
| FFI: pass a string, read every byte | 147 ns | 286 ns | 135 µs |
| FFI: echo, one copy in the library and one into a PHP string | 456 ns | 547 ns | 101 µs |
| FFI: echo through a buffer of the caller, one copy more | 302 ns | 770 ns | 204 µs |
| PHP: an empty method call | 8 ns | 8 ns | 9 ns |

A call into the library costs five empty PHP method calls. A string is
passed to the library without a copy. Returning a result of 1 MiB, one copy
in the library and one into a PHP string, costs about 0.1 ms. `FFI::cdef()`
with the header and an ABI check costs 148 µs (134–164 µs over the series)
in a process that has loaded the library before. The series time it in a
loop, so the first load is not among them; `measure-first-load.php`, run on
2026-12-08 on another machine under the load of other jobs, found it
2.0–3.9 times a further load in the same process (452–696 µs against
154–321 µs, 15 processes). A web request pays the first load every time
unless a preloaded class hands out the library.

## Where the implementations disagree

Every report of the workloads carries 120 small inputs run through all
implementations of their domain. On 46 of them at least one PHP
implementation returns something else than the native path. Each such
difference needs a decision before a native reader can replace a PHP one:

- XML (14 of 35): entities of a DOCTYPE, which the native reader refuses
  and libxml2 expands or drops; ISO-8859-1 documents, which the native
  reader refuses; `<` in an attribute value and raw control characters,
  which only the native reader accepts; repeated and nested elements,
  inline markup and CDATA, on which SimpleXML and its JSON idiom lose text;
  nesting of 300 levels, beyond libxml2's limit of 256 for XMLReader and
  SimpleXML; a text node of 11 MB, which XMLReader refuses.
- CSV (9 of 23): a backslash before a quote (PHP's default escape breaks
  the record), a space before an opening quote, a UTF-8 byte order mark,
  CR-only line ends (PHP reads no records), invalid UTF-8 (native refuses).
- JSON projection (2 of 21): deep nesting or a lone surrogate inside a
  member that is skipped, which the native scanner accepts.
- Rows to XML (10 of 16): float formatting, control characters and invalid
  UTF-8 (PHP writes XML that no parser reads; native refuses), element
  names that are not XML names.
- HTML (11 of 25): character set detection, references, template,
  noscript and textarea content, SVG, content after the end of the
  document, NUL bytes.

`../measurements/payload-summary.md` lists every case with every outcome.

## How stable the figures are

- Five plain series of the workloads, three of the database share, one
  with OPcache and the tracing JIT, one without returning memory between
  implementations and one of peak memory, between 11:01 and 11:41 UTC, and
  one of the wire sizes at 12:00 UTC, on a shared virtual machine with four
  cores.
  The one-minute load average at the starts was 0.8–2.7.
- The three CSV series `csv-pcre-1..3`, their database share and one of
  peak memory ran from 09:09 to 09:29 UTC on 2026-12-08 on a Xeon at
  2.10 GHz, at a one-minute load average of 1.2–2.8 at their starts, while
  other jobs ran on the machine. Between them the times of one row differ
  by up to 30 % (the regular expression for 200,000 records: 961–1,227 ms),
  more than in the plain series; the database rows with files spread more.
- From 11:12 to 11:18 UTC the later series of the kernel comparison
  (`like-for-like-1..3.json`) ran on the same machine at the same time as
  the series `jit`, its database share and `plain-2` of this study, so
  those three carry that load, and the kernel series carry theirs.
- Between the five plain series the median row varies by 12 %, three
  quarters of the rows by at most 22 %. The speed-up ranges in the tables
  show it row by row.
- Wide spreads: the multipart rows (45–90 % between series), copying 1 MiB
  through FFI (53–65 %), decoding 20 MB of JSON (19–47 %), and every call
  below a microsecond, whose rounds within one series spread by up to
  150 %. Read these rows as orders of magnitude.
- Before every timed batch the scripts return cached memory to the system.
  The series `unsettled` does not, so each implementation inherits the
  memory that the one before it left, and some factors shift: the XML
  extension falls from ×2.0–2.5 to ×1.2–1.4 against the fastest PHP reader
  in five of six cases, the CSV extension from ×7.5–11 to ×6.2–6.3 against `fgetcsv()`, while
  the JSON projection rises from ×2.5–3.1 to ×3.4–3.7. A long-running
  process that does other memory-heavy work can see such shifts.
- OPcache with the tracing JIT makes the PHP writers 1.16–1.27 times as
  fast (`XMLWriter`, `DOMDocument`, concatenation) and changes the readers
  little. No conclusion changes with it.
- The three series of the label files ran from 12:39 to 12:41 UTC, at a
  one-minute load average of 0.30–1.08 at their starts. Between them the
  medians of a whole pass differ by at most 7 %, except the FFI floor and
  the cache write of the ISO lists (19 % and 27 %). The single files spread
  more: one series is 31–42 % slower on one file, for every
  implementation alike, so the factors stay within 0.15 of each other.

## What this does not show

- How often real extensions do this work and with which document sizes.
- A transfer over a network. Every transfer time is computed from the
  bytes for an assumed bandwidth, without latency.
- A database server. SQLite runs in the same process.
- Real documents, except Core's label files. All other inputs are
  generated; the extension index is synthetic, because the real one could
  not be downloaded here.
- PHP 8.4 (`Dom\HTMLDocument`, `XML_OPTION_PARSE_HUGE`), a web server, or
  another machine.
- Production-grade native code: the readers were neither fuzzed nor
  reviewed, and the XML reader is no conforming XML processor.
