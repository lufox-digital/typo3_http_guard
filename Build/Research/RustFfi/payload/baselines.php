<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;
use RuntimeException;
use SimpleXMLElement;
use XMLReader;
use XMLWriter;

/**
 * PHP implementations of the payload workloads, written the way PHP code
 * usually does this work. They are the baselines of the measurements; none
 * of them is slowed down on purpose.
 */
const JSON_PLAIN = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

/** The boundary of the multipart bodies; fixed, so that two bodies can be compared byte by byte. */
const MULTIPART_BOUNDARY = 'hgp-research-boundary-2026';

/*
 * JSON: projection after json_decode().
 */

/**
 * @return list<array<string, mixed>>
 */
function projectWithArrayMap(string $json, string $key): array
{
    /** @var array{data: list<array{id: int, title: string, price: float}>} $document */
    $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

    return array_map(
        static fn (array $row): array => ['id' => $row['id'], 'title' => $row['title'], 'price' => $row['price']],
        $document[$key],
    );
}

/**
 * @param list<string> $fields
 *
 * @return list<array<string, mixed>>
 */
function projectWithIntersect(string $json, string $key, array $fields): array
{
    /** @var array<string, list<array<string, mixed>>> $document */
    $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $wanted   = array_flip($fields);
    $rows     = [];
    foreach ($document[$key] as $row) {
        $rows[] = array_intersect_key($row, $wanted);
    }

    return $rows;
}

/**
 * Column lists instead of rows: another shape, built by three C loops.
 *
 * @param list<string> $fields
 *
 * @return array<string, list<mixed>>
 */
function projectWithArrayColumn(string $json, string $key, array $fields): array
{
    /** @var array<string, list<array<string, mixed>>> $document */
    $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $columns  = [];
    foreach ($fields as $field) {
        $columns[$field] = array_column($document[$key], $field);
    }

    return $columns;
}

/*
 * XML: the extension index. Rows of strings with the keys the native
 * function writes: extension@extensionkey, extension/downloadcounter,
 * @version and one key per child element of `version`.
 */

/**
 * ext/xml with element handlers, as ExtensionXmlParser of TYPO3 Core reads
 * the file.
 *
 * @return list<array<string, string>>
 */
function terRowsWithSax(string $xml): array
{
    $rows      = [];
    $extension = '';
    $counter   = null;
    $row       = null;
    $data      = '';
    $parser    = xml_parser_create('UTF-8');
    xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
    xml_parser_set_option($parser, XML_OPTION_SKIP_WHITE, 0);
    xml_set_element_handler(
        $parser,
        static function ($parser, string $name, array $attributes) use (&$extension, &$counter, &$row, &$data): void {
            if ($name === 'version') {
                $row = ['extension@extensionkey' => $extension];
                if ($counter !== null) {
                    $row['extension/downloadcounter'] = $counter;
                }
                $row['@version'] = $attributes['version'];
            } elseif ($name === 'extension') {
                $extension = $attributes['extensionkey'];
                $counter   = null;
            } else {
                $data = '';
            }
        },
        static function ($parser, string $name) use (&$rows, &$counter, &$row, &$data): void {
            if ($name === 'version') {
                $rows[] = $row;
                $row    = null;
            } elseif ($row !== null) {
                $row[$name] = $data;
            } elseif ($name === 'downloadcounter') {
                $counter = $data;
            }
        },
    );
    xml_set_character_data_handler($parser, static function ($parser, string $text) use (&$data): void {
        $data .= $text;
    });
    feedXmlParser($parser, $xml);

    return $rows;
}

/**
 * XMLReader as a pull parser over the whole document.
 *
 * @return list<array<string, string>>
 */
function terRowsWithXmlReader(string $xml): array
{
    libxml_clear_errors();
    $reader = new XMLReader();
    if ($reader->XML($xml) !== true) {
        throw new RuntimeException('Cannot read the document.');
    }
    $rows      = [];
    $extension = '';
    $counter   = null;
    $row       = null;
    while ($reader->read()) {
        $type = $reader->nodeType;
        if ($type === XMLReader::ELEMENT) {
            $name = $reader->name;
            if ($row !== null) {
                $row[$name] = $reader->readString();
            } elseif ($name === 'version') {
                $row = ['extension@extensionkey' => $extension];
                if ($counter !== null) {
                    $row['extension/downloadcounter'] = $counter;
                }
                $row['@version'] = (string) $reader->getAttribute('version');
                if ($reader->isEmptyElement) {
                    $rows[] = $row;
                    $row    = null;
                }
            } elseif ($name === 'extension') {
                $extension = (string) $reader->getAttribute('extensionkey');
                $counter   = null;
            } elseif ($name === 'downloadcounter') {
                $counter = $reader->readString();
            }
        } elseif ($type === XMLReader::END_ELEMENT && $row !== null && $reader->name === 'version') {
            $rows[] = $row;
            $row    = null;
        }
    }
    $reader->close();
    assertNoXmlError();

    return $rows;
}

/**
 * XMLReader to find the records, SimpleXML to read one record: a common
 * pattern for large files.
 *
 * @return list<array<string, string>>
 */
function terRowsWithXmlReaderAndSimpleXml(string $xml): array
{
    libxml_clear_errors();
    $reader = new XMLReader();
    if ($reader->XML($xml) !== true) {
        throw new RuntimeException('Cannot read the document.');
    }
    $document  = new DOMDocument();
    $rows      = [];
    $extension = '';
    $counter   = null;
    $more      = $reader->read();
    while ($more) {
        if ($reader->nodeType === XMLReader::ELEMENT) {
            $name = $reader->name;
            if ($name === 'version') {
                $node = $reader->expand($document);
                if ($node === false) {
                    throw new RuntimeException('Cannot expand a record.');
                }
                $version = simplexml_import_dom($node);
                if (!$version instanceof SimpleXMLElement) {
                    throw new RuntimeException('Cannot import a record.');
                }
                $row = ['extension@extensionkey' => $extension];
                if ($counter !== null) {
                    $row['extension/downloadcounter'] = $counter;
                }
                $row['@version'] = (string) $version['version'];
                foreach ($version->children() as $child) {
                    $row[$child->getName()] = (string) $child;
                }
                $rows[] = $row;
                $more   = $reader->next();
                continue;
            }
            if ($name === 'extension') {
                $extension = (string) $reader->getAttribute('extensionkey');
                $counter   = null;
            } elseif ($name === 'downloadcounter') {
                $counter = $reader->readString();
            }
        }
        $more = $reader->read();
    }
    $reader->close();
    assertNoXmlError();

    return $rows;
}

/**
 * SimpleXML for the whole document, then two loops.
 *
 * @return list<array<string, string>>
 */
function terRowsWithSimpleXml(string $xml): array
{
    $document = loadSimpleXml($xml);
    $rows     = [];
    foreach ($document->extension as $extension) {
        $key     = (string) $extension['extensionkey'];
        $counter = isset($extension->downloadcounter) ? (string) $extension->downloadcounter : null;
        foreach ($extension->version as $version) {
            $row = ['extension@extensionkey' => $key];
            if ($counter !== null) {
                $row['extension/downloadcounter'] = $counter;
            }
            $row['@version'] = (string) $version['version'];
            foreach ($version->children() as $child) {
                $row[$child->getName()] = (string) $child;
            }
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * The widespread idiom json_decode(json_encode(simplexml_load_string())).
 *
 * @return array<string, mixed>
 */
function xmlToArrayIdiom(string $xml): array
{
    /** @var array<string, mixed> */
    return json_decode(json_encode(loadSimpleXml($xml), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The idiom, then the loop that turns its nested array into rows. An empty
 * element arrives as an empty array, a single child as a map instead of a
 * list, a repeated child as a list of values.
 *
 * @return list<array<string, string>>
 */
function terRowsWithIdiom(string $xml): array
{
    $document   = xmlToArrayIdiom($xml);
    $extensions = $document['extension'] ?? [];
    if (!is_array($extensions)) {
        throw new RuntimeException('Unexpected document.');
    }
    if (!array_is_list($extensions)) {
        $extensions = [$extensions];
    }
    $rows = [];
    foreach ($extensions as $extension) {
        $versions = $extension['version'] ?? [];
        if (!array_is_list($versions)) {
            $versions = [$versions];
        }
        $counter = $extension['downloadcounter'] ?? null;
        foreach ($versions as $version) {
            $row = ['extension@extensionkey' => $extension['@attributes']['extensionkey']];
            if ($counter !== null) {
                $row['extension/downloadcounter'] = is_array($counter) ? '' : $counter;
            }
            $row['@version'] = $version['@attributes']['version'];
            foreach ($version as $name => $value) {
                if ($name === '@attributes') {
                    continue;
                }
                if (is_array($value)) {
                    $last  = end($value);
                    $value = $last === false || is_array($last) ? '' : $last;
                }
                $row[$name] = $value;
            }
            $rows[] = $row;
        }
    }

    return $rows;
}

/*
 * XML: XLIFF 1.2. Rows with the keys @id, source and target.
 */

/**
 * @return list<array<string, string>>
 */
function xliffRowsWithSax(string $xml): array
{
    $rows   = [];
    $row    = null;
    $data   = '';
    $parser = xml_parser_create('UTF-8');
    xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
    xml_parser_set_option($parser, XML_OPTION_SKIP_WHITE, 0);
    xml_set_element_handler(
        $parser,
        static function ($parser, string $name, array $attributes) use (&$row, &$data): void {
            if ($name === 'trans-unit') {
                $row = ['@id' => $attributes['id']];
            } elseif ($name === 'source' || $name === 'target') {
                $data = '';
            }
        },
        static function ($parser, string $name) use (&$rows, &$row, &$data): void {
            if ($name === 'trans-unit') {
                if ($row !== null) {
                    $rows[] = $row;
                }
                $row = null;
            } elseif ($row !== null && ($name === 'source' || $name === 'target')) {
                $row[$name] = $data;
            }
        },
    );
    xml_set_character_data_handler($parser, static function ($parser, string $text) use (&$data): void {
        $data .= $text;
    });
    feedXmlParser($parser, $xml);

    return $rows;
}

/**
 * @return list<array<string, string>>
 */
function xliffRowsWithXmlReader(string $xml): array
{
    libxml_clear_errors();
    $reader = new XMLReader();
    if ($reader->XML($xml) !== true) {
        throw new RuntimeException('Cannot read the document.');
    }
    $rows = [];
    $row  = null;
    while ($reader->read()) {
        $type = $reader->nodeType;
        if ($type === XMLReader::ELEMENT) {
            $name = $reader->name;
            if ($name === 'trans-unit') {
                $row = ['@id' => (string) $reader->getAttribute('id')];
                if ($reader->isEmptyElement) {
                    $rows[] = $row;
                    $row    = null;
                }
            } elseif ($row !== null && ($name === 'source' || $name === 'target')) {
                $row[$name] = $reader->readString();
            }
        } elseif ($type === XMLReader::END_ELEMENT && $row !== null && $reader->name === 'trans-unit') {
            $rows[] = $row;
            $row    = null;
        }
    }
    $reader->close();
    assertNoXmlError();

    return $rows;
}

/**
 * @return list<array<string, string>>
 */
function xliffRowsWithSimpleXml(string $xml): array
{
    $document = loadSimpleXml($xml);
    $rows     = [];
    foreach ($document->file as $file) {
        foreach ($file->body->{'trans-unit'} as $unit) {
            $row = ['@id' => (string) $unit['id']];
            if (isset($unit->source)) {
                $row['source'] = (string) $unit->source;
            }
            if (isset($unit->target)) {
                $row['target'] = (string) $unit->target;
            }
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * @return list<array<string, string>>
 */
function xliffRowsWithIdiom(string $xml): array
{
    $document = xmlToArrayIdiom($xml);
    $files    = $document['file'] ?? [];
    if (!is_array($files)) {
        throw new RuntimeException('Unexpected document.');
    }
    if (!array_is_list($files)) {
        $files = [$files];
    }
    $rows = [];
    foreach ($files as $file) {
        $units = $file['body']['trans-unit'] ?? [];
        if (!is_array($units) || !array_is_list($units)) {
            $units = [$units];
        }
        foreach ($units as $unit) {
            if (!is_array($unit)) {
                // Text next to the child elements: the idiom keeps only that text and drops attributes and children.
                throw new RuntimeException('The idiom reduced a record to the string ' . json_encode($unit) . '.');
            }
            $row = ['@id' => $unit['@attributes']['id']];
            foreach (['source', 'target'] as $name) {
                if (!array_key_exists($name, $unit)) {
                    continue;
                }
                $value = $unit[$name];
                if (is_array($value)) {
                    $last  = end($value);
                    $value = $last === false || is_array($last) ? '' : $last;
                }
                $row[$name] = $value;
            }
            $rows[] = $row;
        }
    }

    return $rows;
}

function loadSimpleXml(string $xml): SimpleXMLElement
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $document = simplexml_load_string($xml);
    $error    = libxml_get_last_error();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($document === false) {
        throw new RuntimeException('XML error: ' . ($error === false ? 'unknown' : trim($error->message) . ' in line ' . $error->line));
    }

    return $document;
}

/**
 * XMLReader reports a fatal error as a warning and a false return value;
 * with internal errors switched on the reason is in the error list.
 */
function assertNoXmlError(): void
{
    // XMLReader::read() returns false both at the end and at an error; only this look tells them apart.
    $error = libxml_get_last_error();
    if ($error !== false && $error->level >= LIBXML_ERR_ERROR) {
        libxml_clear_errors();

        throw new RuntimeException('XML error: ' . trim($error->message) . ' in line ' . $error->line);
    }
}

/*
 * CSV with a header line.
 */

/**
 * fgetcsv() with the escape character switched off, which makes it read
 * RFC 4180 quoting.
 *
 * @param resource $stream
 *
 * @return list<array<string, string>>
 */
function csvRowsWithFgetcsv($stream, string $delimiter = ',', ?string $escape = ''): array
{
    $escape ??= '\\';
    $header = fgetcsv($stream, null, $delimiter, '"', $escape);
    if ($header === false || $header === [null]) {
        return [];
    }
    $rows = [];
    while (($fields = fgetcsv($stream, null, $delimiter, '"', $escape)) !== false) {
        if ($fields === [null]) {
            continue;
        }
        $rows[] = array_combine($header, $fields);
    }

    /** @var list<array<string, string>> */
    return $rows;
}

/**
 * @return list<array<string, string>>
 */
function csvRowsFromString(string $csv, string $delimiter = ',', ?string $escape = ''): array
{
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open a memory stream.');
    }
    fwrite($stream, $csv);
    rewind($stream);
    try {
        return csvRowsWithFgetcsv($stream, $delimiter, $escape);
    } finally {
        fclose($stream);
    }
}

/**
 * The idiom that splits lines first: str_getcsv() per line. It cannot read a
 * line break inside a quoted field.
 *
 * @return list<array<string, string>>
 */
function csvRowsWithStrGetcsv(string $csv, string $delimiter = ','): array
{
    $lines   = explode("\n", $csv);
    $header  = str_getcsv(rtrim((string) array_shift($lines), "\r"), $delimiter, '"', '');
    $columns = count($header);
    $rows    = [];
    foreach ($lines as $line) {
        if ($line === '' || $line === "\r") {
            continue;
        }
        $fields = str_getcsv(rtrim($line, "\r"), $delimiter, '"', '');
        if (count($fields) !== $columns) {
            throw new RuntimeException('A line has ' . count($fields) . ' fields, the header has ' . $columns . '.');
        }
        $rows[] = array_combine($header, $fields);
    }

    /** @var list<array<string, string>> */
    return $rows;
}

/**
 * CSV to NDJSON in memory: one json_encode() per record.
 */
function csvToNdjson(string $csv, string $delimiter = ','): string
{
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open a memory stream.');
    }
    fwrite($stream, $csv);
    rewind($stream);
    $header = fgetcsv($stream, null, $delimiter, '"', '');
    $ndjson = '';
    if ($header !== false && $header !== [null]) {
        while (($fields = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($fields !== [null]) {
                $ndjson .= json_encode(array_combine($header, $fields), JSON_PLAIN) . "\n";
            }
        }
    }
    fclose($stream);

    return $ndjson;
}

/**
 * CSV read with one regular expression over the whole text: one match per
 * field, quoted or not, with the separator or line end that follows it.
 * Added after the series of 2026-12-06 because it is faster than fgetcsv();
 * see measure-csv-baselines.php. RFC 4180 quoting only, a comma or another
 * one-byte delimiter, both line endings. Input that the expression does not
 * cover completely, or a record with another number of fields than the
 * header, is refused.
 *
 * @return array{0: list<string>, 1: list<list<string>>} the header and the records
 */
function csvRecordsWithPcre(string $csv, string $delimiter = ','): array
{
    if (strlen($delimiter) !== 1 || str_contains("\"\r\n", $delimiter)) {
        throw new RuntimeException('The delimiter must be one byte other than a quote or a line break.');
    }
    $separator = preg_quote($delimiter, '/');
    $pattern   = '/\G(?:"((?:[^"]++|"")*+)"|([^' . $separator . '"\r\n]*+))(' . $separator . '|\r?\n|\z)/';
    if (preg_match_all($pattern, $csv, $matches) === false) {
        throw new RuntimeException('The regular expression failed: ' . preg_last_error_msg());
    }
    [$whole, $quoted, $plain, $ends] = $matches;
    $count                           = count($whole);
    // The expression matches an empty field at the end of the text; a text
    // that ends with a line break has no such field.
    if ($count > 0 && $ends[$count - 1] === '' && $whole[$count - 1] === '' && ($count === 1 || $ends[$count - 2] !== $delimiter)) {
        --$count;
    }
    $covered = 0;
    for ($index = 0; $index < $count; ++$index) {
        $covered += strlen($whole[$index]);
    }
    if ($covered !== strlen($csv)) {
        throw new RuntimeException('The text is no CSV that this reader can read: ' . $covered . ' of ' . strlen($csv) . ' bytes matched.');
    }
    $records = [];
    $fields  = [];
    for ($index = 0; $index < $count; ++$index) {
        $fields[] = $quoted[$index] !== '' ? str_replace('""', '"', $quoted[$index]) : $plain[$index];
        if ($ends[$index] !== $delimiter) {
            // An empty line is no record, as for fgetcsv() and the native reader.
            if ($fields !== [''] || $whole[$index] !== $ends[$index]) {
                $records[] = $fields;
            }
            $fields = [];
        }
    }
    if ($records === []) {
        return [[], []];
    }
    $header  = array_shift($records);
    $columns = count($header);
    foreach ($records as $record) {
        if (count($record) !== $columns) {
            throw new RuntimeException('A record has ' . count($record) . ' fields, the header has ' . $columns . '.');
        }
    }

    return [$header, $records];
}

/**
 * @return list<array<string, string>>
 */
function csvRowsWithPcre(string $csv, string $delimiter = ','): array
{
    [$header, $records] = csvRecordsWithPcre($csv, $delimiter);
    $rows               = [];
    foreach ($records as $record) {
        $rows[] = array_combine($header, $record);
    }

    return $rows;
}

/**
 * CSV to NDJSON in memory with the regular expression: one json_encode() per
 * record.
 */
function csvToNdjsonWithPcre(string $csv, string $delimiter = ','): string
{
    [$header, $records] = csvRecordsWithPcre($csv, $delimiter);
    $ndjson             = '';
    foreach ($records as $record) {
        $ndjson .= json_encode(array_combine($header, $record), JSON_PLAIN) . "\n";
    }

    return $ndjson;
}

/**
 * CSV file to NDJSON file with constant memory.
 *
 * @return array{rows: int, bytes: int}
 */
function csvFileToNdjson(string $source, string $target, string $delimiter = ','): array
{
    $input  = fopen($source, 'rb');
    $output = fopen($target, 'wb');
    if ($input === false || $output === false) {
        throw new RuntimeException('Cannot open the files.');
    }
    $rows   = 0;
    $bytes  = 0;
    $header = fgetcsv($input, null, $delimiter, '"', '');
    if ($header !== false && $header !== [null]) {
        while (($fields = fgetcsv($input, null, $delimiter, '"', '')) !== false) {
            if ($fields === [null]) {
                continue;
            }
            $written = fwrite($output, json_encode(array_combine($header, $fields), JSON_PLAIN) . "\n");
            if ($written === false) {
                throw new RuntimeException('Cannot write the target file.');
            }
            $bytes += $written;
            ++$rows;
        }
    }
    fclose($input);
    fclose($output);

    return ['rows' => $rows, 'bytes' => $bytes];
}

/*
 * Rows to an XML document.
 */

/**
 * @param list<array<string, int|float|string|bool|null>> $rows
 */
function rowsToXmlWithXmlWriter(array $rows, string $root = 'rows', string $record = 'row'): string
{
    $writer = new XMLWriter();
    $writer->openMemory();
    $writer->startDocument('1.0', 'UTF-8');
    $writer->startElement($root);
    foreach ($rows as $row) {
        $writer->startElement($record);
        foreach ($row as $name => $value) {
            if ($value === null) {
                $writer->writeElement($name);
            } else {
                $writer->writeElement($name, scalarText($value));
            }
        }
        $writer->endElement();
    }
    $writer->endElement();
    $writer->endDocument();

    return $writer->outputMemory();
}

/**
 * @param list<array<string, int|float|string|bool|null>> $rows
 */
function rowsToXmlWithDom(array $rows, string $root = 'rows', string $record = 'row'): string
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $list     = $document->appendChild($document->createElement($root));
    foreach ($rows as $row) {
        $element = $list->appendChild($document->createElement($record));
        foreach ($row as $name => $value) {
            $field = $element->appendChild($document->createElement($name));
            if ($value !== null) {
                $field->appendChild($document->createTextNode(scalarText($value)));
            }
        }
    }
    $xml = $document->saveXML();
    if ($xml === false) {
        throw new RuntimeException('Cannot serialise the document.');
    }

    return $xml;
}

/**
 * @param list<array<string, int|float|string|bool|null>> $rows
 */
function rowsToXmlWithConcatenation(array $rows, string $root = 'rows', string $record = 'row'): string
{
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<" . $root . '>';
    foreach ($rows as $row) {
        $xml .= '<' . $record . '>';
        foreach ($row as $name => $value) {
            $xml .= $value === null
                ? '<' . $name . '/>'
                : '<' . $name . '>' . htmlspecialchars(scalarText($value), ENT_XML1) . '</' . $name . '>';
        }
        $xml .= '</' . $record . '>';
    }

    return $xml . '</' . $root . ">\n";
}

function scalarText(int|float|string|bool $value): string
{
    return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
}

/*
 * HTML: title, link targets, visible text length.
 */

/**
 * DOMDocument::loadHTML(), the HTML parser of libxml2.
 *
 * @return array{title: string|null, links: list<string>, textLength: int}
 */
function htmlExtractWithDom(string $html): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded   = $document->loadHTML($html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($loaded !== true) {
        throw new RuntimeException('Cannot parse the page.');
    }
    $title = $document->getElementsByTagName('title')->item(0)?->textContent;
    $links = [];
    foreach ($document->getElementsByTagName('a') as $anchor) {
        if ($anchor instanceof DOMElement && $anchor->hasAttribute('href')) {
            $links[] = $anchor->getAttribute('href');
        }
    }
    $length = 0;
    $texts  = (new DOMXPath($document))->query('(//body)[1]//text()[not(ancestor::script) and not(ancestor::style)]');
    if ($texts !== false) {
        foreach ($texts as $text) {
            if ($text instanceof DOMText) {
                $length += strlen(str_replace([' ', "\t", "\n", "\r", "\f"], '', $text->data));
            }
        }
    }

    return ['title' => $title, 'links' => $links, 'textLength' => $length];
}

/**
 * Regular expressions and strip_tags(): no parser, common in practice.
 *
 * @return array{title: string|null, links: list<string>, textLength: int}
 */
function htmlExtractWithRegex(string $html): array
{
    $decode = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title  = preg_match('~<title\b[^>]*>(.*?)</title>~is', $html, $match) === 1 ? $decode($match[1]) : null;
    $plain  = (string) preg_replace('~<!--.*?-->|<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>~is', '', $html);
    $links  = [];
    if (preg_match_all('~<a\s[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $plain, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) > 0) {
        foreach ($matches as $found) {
            $links[] = $decode($found[1] ?? $found[2] ?? $found[3] ?? '');
        }
    }
    $body = preg_match('~<body\b[^>]*>(.*)~is', $plain, $match) === 1 ? $match[1] : $plain;
    $text = $decode(strip_tags($body));

    return [
        'title'      => $title,
        'links'      => $links,
        'textLength' => strlen(str_replace([' ', "\t", "\n", "\r", "\f"], '', $text)),
    ];
}

/*
 * Form bodies.
 */

/**
 * The fields of a form as pairs of name and value; nested arrays get the
 * bracket names that PHP reads and http_build_query() writes, such as
 * `items[0][sku]`.
 *
 * @param array<array-key, mixed> $fields
 *
 * @return list<array{0: string, 1: string}>
 */
function formPairs(array $fields, string $prefix = ''): array
{
    $pairs = [];
    foreach ($fields as $key => $value) {
        $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
        if (is_array($value)) {
            array_push($pairs, ...formPairs($value, $name));
        } else {
            $pairs[] = [$name, (string) $value];
        }
    }

    return $pairs;
}

/**
 * application/x-www-form-urlencoded by hand, as http_build_query() writes it.
 *
 * @param array<array-key, mixed> $fields
 */
function formUrlencodedByHand(array $fields): string
{
    $parts = [];
    foreach (formPairs($fields) as [$name, $value]) {
        $parts[] = urlencode($name) . '=' . urlencode($value);
    }

    return implode('&', $parts);
}

/**
 * The elements of a multipart body for Guzzle's MultipartStream: one per
 * field and the file, opened as a stream as an upload of a file does.
 *
 * @param array<array-key, mixed> $fields
 *
 * @return list<array<string, mixed>>
 */
function multipartElements(array $fields, string $file): array
{
    $elements = [];
    foreach (formPairs($fields) as [$name, $value]) {
        $elements[] = ['name' => $name, 'contents' => $value];
    }
    $stream = fopen($file, 'rb');
    if ($stream === false) {
        throw new RuntimeException('Cannot open ' . $file);
    }
    $elements[] = ['name' => 'attachment', 'contents' => $stream, 'filename' => basename($file)];

    return $elements;
}

/**
 * The multipart body that guzzlehttp/psr7 3.x writes for the same elements,
 * built by string concatenation with the file read by file_get_contents().
 * guzzlehttp/psr7 2.x also writes a Content-Length header for every part
 * whose size is known and not zero.
 *
 * @param array<array-key, mixed> $fields
 */
function multipartByHand(array $fields, string $file, string $boundary): string
{
    $quote = static fn (string $value): string => str_replace(["\r", "\n", '"'], ['%0D', '%0A', '%22'], $value);
    $body  = '';
    foreach (formPairs($fields) as [$name, $value]) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . $quote($name) . "\"\r\n\r\n" . $value . "\r\n";
    }
    $contents = file_get_contents($file);
    if ($contents === false) {
        throw new RuntimeException('Cannot read ' . $file);
    }

    return $body . "--{$boundary}\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"" . $quote(basename($file)) . "\"\r\n"
        . "Content-Type: application/pdf\r\n\r\n" . $contents . "\r\n--{$boundary}--\r\n";
}
