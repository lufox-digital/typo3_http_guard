<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use ErrorException;
use RuntimeException;
use Throwable;

/**
 * Small inputs on which the PHP implementations and the native path can
 * disagree. Every case is run through all implementations of its domain;
 * the report lists the outcome of each and which ones differ from the
 * native path. A difference is a result of the research, not a failure of
 * the run.
 */

/**
 * The key is the serialized outcome, so equal outcomes are compared
 * exactly and not through a digest.
 *
 * @return array{text: string, key: string}
 */
function outcome(callable $run): array
{
    set_error_handler(static function (int $severity, string $message): bool {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        $value = $run();
        $text  = shorten($value, 300);
        $key   = serialize($value);
    } catch (Throwable $failure) {
        // Paths in messages are kept relative to the repository root.
        $message = str_replace(dirname(__DIR__, 4) . '/', '', $failure->getMessage());
        $text    = 'error: ' . trim(shorten(strtok($message, "\n") ?: $failure::class, 220), '"');
        $key     = 'error';
    } finally {
        restore_error_handler();
    }

    return ['text' => $text, 'key' => $key];
}

/**
 * @param array<string, callable(): mixed> $implementations the first one is the reference
 *
 * @return array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}
 */
function edgeCase(string $domain, string $label, string $input, array $implementations): array
{
    $outcomes  = [];
    $differing = [];
    $reference = null;
    foreach ($implementations as $name => $run) {
        $result          = outcome($run);
        $outcomes[$name] = $result['text'];
        $reference ??= $result;
        // Two refusals count as the same outcome; the wording of the reasons is not compared.
        if ($result['key'] !== $reference['key']) {
            $differing[] = $name;
        }
    }

    return ['domain' => $domain, 'case' => $label, 'input' => shorten($input, 200), 'outcomes' => $outcomes, 'differing' => $differing];
}

/**
 * What a consumer of a written document gets: its rows, or the fact that no
 * XML parser reads it. Documents with the same rows count as equal here;
 * whether they are the same bytes is part of the workload comparison.
 *
 * @return list<array<string, string>>|string
 */
function writtenRows(string $xml): array|string
{
    try {
        return xmlDocumentRows($xml);
    } catch (RuntimeException $failure) {
        return 'writes a document that libxml2 does not read (' . $failure->getMessage() . '): ' . $xml;
    }
}

function xliffDocument(string $units, string $prolog = ''): string
{
    return $prolog . '<xliff version="1.2"><file source-language="en" datatype="plaintext" original="x"><body>' . $units . '</body></file></xliff>';
}

/**
 * @return list<array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}>
 */
function xmlEdgeCases(PayloadNative $native): array
{
    $unit  = static fn (string $inner, string $attributes = ' id="a"'): string => '<trans-unit' . $attributes . '>' . $inner . '</trans-unit>';
    $deep  = str_repeat('<g>', 300) . 'deep' . str_repeat('</g>', 300);
    $cases = [
        'predefined entities and character references' => xliffDocument($unit('<source>&lt;a&gt; &amp; &quot;q&quot; &apos;s&apos; &#228; &#x20AC;</source>')),
        'CDATA section'                                => xliffDocument($unit('<source><![CDATA[<b>bold</b> & more]]></source>')),
        'CDATA next to text'                           => xliffDocument($unit('<source>a <![CDATA[<b>]]> c</source>')),
        'UTF-8 byte order mark'                        => "\xEF\xBB\xBF" . xliffDocument($unit('<source>s</source>')),
        'invalid UTF-8 in text'                        => xliffDocument($unit("<source>a\xFFb</source>")),
        'empty elements'                               => xliffDocument($unit('<source/><target></target>')),
        'missing child element'                        => xliffDocument($unit('<source>only</source>')),
        'repeated child name'                          => xliffDocument($unit('<source>s</source><target>first</target><target>second</target>')),
        'inline elements in text'                      => xliffDocument($unit('<source>One <g id="1">bold</g> word<x id="2"/>.</source>')),
        'default namespace on the root'                => '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2"><file><body>' . $unit('<source>s</source>') . '</body></file></xliff>',
        'prefixed elements'                            => '<x:xliff version="1.2" xmlns:x="urn:oasis:names:tc:xliff:document:1.2"><x:file><x:body><x:trans-unit id="a"><x:source>s</x:source></x:trans-unit></x:body></x:file></x:xliff>',
        'internal entity of a DOCTYPE'                 => xliffDocument($unit('<source>by &nr;</source>'), '<!DOCTYPE xliff [<!ENTITY nr "Netresearch">]>'),
        'nested entities of a DOCTYPE'                 => xliffDocument($unit('<source>&c;</source>'), '<!DOCTYPE xliff [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]>'),
        'external entity of a DOCTYPE (file)'          => xliffDocument($unit('<source>&ext;</source>'), '<!DOCTYPE xliff [<!ENTITY ext SYSTEM "file:///etc/hostname">]>'),
        'entity that is not declared'                  => xliffDocument($unit('<source>a&nbsp;b</source>')),
        'encoding declaration ISO-8859-1'              => xliffDocument($unit("<source>caf\xE9</source>"), '<?xml version="1.0" encoding="ISO-8859-1"?>'),
        'attribute with line break, tab and reference' => xliffDocument($unit('<source>s</source>', " id=\"a&#10;b&amp;c\n\td\"")),
        'more attributes on the record'                => xliffDocument($unit('<source>s</source>', ' id="a" xml:space="preserve" approved="yes"')),
        'whitespace around text'                       => xliffDocument($unit("<source>  padded \n</source>")),
        'CR and CRLF in text'                          => xliffDocument($unit("<source>l1\r\nl2\rl3</source>")),
        'comment and processing instruction in text'   => xliffDocument($unit('<source>a<!-- c -->b<?pi x?>c</source>')),
        'text directly in the record'                  => xliffDocument($unit('direct<source>s</source>tail')),
        'record inside a record'                       => xliffDocument($unit('<source>s</source><trans-unit id="inner"><source>t</source></trans-unit>', ' id="outer"')),
        'element nesting 300 deep'                     => xliffDocument($unit('<source>' . $deep . '</source>')),
        'text node of 11 MB'                           => xliffDocument($unit('<source>' . str_repeat('0123456789', 1100000) . '</source>')),
        'unclosed element'                             => '<xliff><file><body>' . $unit('<source>s</source>'),
        'mismatched end tag'                           => xliffDocument($unit('<source>s</target>')),
        'second root element'                          => xliffDocument($unit('<source>s</source>')) . '<more/>',
        'text after the root element'                  => xliffDocument($unit('<source>s</source>')) . 'tail',
        'bare ampersand'                               => xliffDocument($unit('<source>Fish & Chips</source>')),
        'less-than sign in an attribute value'         => xliffDocument($unit('<source>s</source>', ' id="a<b"')),
        'repeated attribute'                           => xliffDocument($unit('<source>s</source>', ' id="a" id="b"')),
        'character reference to U+0001'                => xliffDocument($unit('<source>a&#1;b</source>')),
        'raw control character U+0001'                 => xliffDocument($unit("<source>a\x01b</source>")),
        'empty document'                               => '',
    ];
    $findings = [];
    foreach ($cases as $label => $xml) {
        $findings[] = edgeCase('xml', $label, $xml, [
            'native'                    => static fn (): array => $native->xmlRows($xml, 'trans-unit'),
            'php: ext/xml SAX handlers' => static fn (): array => xliffRowsWithSax($xml),
            'php: XMLReader'            => static fn (): array => xliffRowsWithXmlReader($xml),
            'php: SimpleXML'            => static fn (): array => xliffRowsWithSimpleXml($xml),
            'php: SimpleXML JSON idiom' => static fn (): array => xliffRowsWithIdiom($xml),
        ]);
    }

    return $findings;
}

/**
 * @return list<array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}>
 */
function csvEdgeCases(PayloadNative $native): array
{
    $cases = [
        'backslash before the closing quote' => "id,path\n1,\"C:\\dir\\\"\n2,\"x\"\n",
        'backslash and doubled quote'        => "id,text\n1,\"a \\\"\"b\"\"\"\n",
        'quote inside an unquoted field'     => "id,text\n1,a\"b\n",
        'text after the closing quote'       => "id,text\n1,\"a\"b\n",
        'space before the opening quote'     => "id,text\n1, \"a,b\"\n",
        'space after the closing quote'      => "id,text,more\n1,\"a\" ,b\n",
        'UTF-8 byte order mark'              => "\xEF\xBB\xBFid,text\n1,a\n",
        'byte order mark and quoted header'  => "\xEF\xBB\xBF\"id\",\"text\"\n1,a\n",
        'CR line endings only'               => "id,text\r1,a\r2,b\r",
        'CRLF line endings'                  => "id,text\r\n1,a\r\n2,b\r\n",
        'empty line between records'         => "id,text\n1,a\n\n2,b\n",
        'no line break at the end'           => "id,text\n1,a",
        'record with fewer fields'           => "id,text,more\n1,a\n",
        'record with more fields'            => "id,text\n1,a,b\n",
        'repeated header name'               => "id,text,id\n1,a,2\n",
        'invalid UTF-8 in a field'           => "id,text\n1,caf\xE9\n",
        'quote that is never closed'         => "id,text\n1,\"open\n2,b\n",
        'NUL byte in a field'                => "id,text\n1,a\x00b\n",
        'line break in a quoted field'       => "id,text\n1,\"two\nlines\"\n2,b\n",
        'empty quoted and unquoted fields'   => "id,text,more\n1,\"\",\n",
        'field of spaces'                    => "id,text\n1,   \n",
        'header only'                        => "id,text\n",
        'empty input'                        => '',
    ];
    $findings = [];
    foreach ($cases as $label => $csv) {
        $findings[] = edgeCase('csv', $label, $csv, [
            'native'                              => static fn (): mixed => json_decode($native->csvJson($csv), true, 8, JSON_THROW_ON_ERROR),
            "php: fgetcsv, escape ''"             => static fn (): array => csvRowsFromString($csv),
            'php: fgetcsv, default escape'        => static fn (): array => csvRowsFromString($csv, ',', null),
            "php: str_getcsv per line, escape ''" => static fn (): array => csvRowsWithStrGetcsv($csv),
        ]);
    }

    return $findings;
}

/**
 * @return list<array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}>
 */
function jsonEdgeCases(PayloadNative $native): array
{
    $nested = str_repeat('[', 600) . str_repeat(']', 600);
    $cases  = [
        'repeated member name'                        => '[{"a":1,"x":0,"a":2}]',
        'large integer and float spellings'           => '[{"a":12345678901234567890,"b":1.0,"x":1e2}]',
        'member that is not kept, 600 levels'         => '[{"a":1,"x":' . $nested . '}]',
        'kept member, 600 levels'                     => '[{"a":' . $nested . '}]',
        'kept member, 100 levels'                     => '[{"a":' . str_repeat('[', 100) . str_repeat(']', 100) . '}]',
        'invalid UTF-8 in a member that is not kept'  => "[{\"a\":1,\"x\":\"caf\xE9\"}]",
        'invalid UTF-8 in a kept member'              => "[{\"a\":\"caf\xE9\"}]",
        'lone surrogate in a member that is not kept' => '[{"a":1,"x":"\ud800"}]',
        'lone surrogate in a kept member'             => '[{"a":"\ud800"}]',
        'escaped member name'                         => '[{"\u0061":1,"b":"\u00e4\n"}]',
        'trailing comma'                              => '[{"a":1,}]',
        'comment'                                     => '[{"a":1} /* c */]',
        'element that is not an object'               => '[{"a":1},2]',
        'object instead of an array'                  => '{"a":1}',
        'number with a leading zero'                  => '[{"a":01}]',
        'number with a leading zero, not kept'        => '[{"a":1,"x":01}]',
        'NaN literal'                                 => '[{"a":NaN}]',
        'byte order mark'                             => "\xEF\xBB\xBF[{\"a\":1}]",
        'text after the document'                     => '[{"a":1}] x',
        'empty document'                              => '',
        'members missing in an object'                => '[{"x":1},{"b":2}]',
    ];
    $findings = [];
    foreach ($cases as $label => $json) {
        $findings[] = edgeCase('json-project', $label, $json, [
            'native'                                 => static fn (): mixed => json_decode($native->jsonProject($json, ['a', 'b']), true, 512, JSON_THROW_ON_ERROR),
            'php: json_decode + array_intersect_key' => static function () use ($json): array {
                /** @var mixed $document */
                $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($document) || !array_is_list($document)) {
                    throw new ErrorException('The document is not a list.');
                }
                $rows = [];
                foreach ($document as $row) {
                    if (!is_array($row)) {
                        throw new ErrorException('An element is not an object.');
                    }
                    $rows[] = array_intersect_key($row, ['a' => true, 'b' => true]);
                }

                return $rows;
            },
        ]);
    }

    return $findings;
}

/**
 * @return list<array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}>
 */
function rowsToXmlEdgeCases(PayloadNative $native): array
{
    $cases = [
        'float values'                    => [['a' => 1.0, 'b' => 0.1 + 0.2, 'c' => 1.0e25, 'd' => 1.5]],
        'integer limits'                  => [['a' => PHP_INT_MAX, 'b' => -7]],
        'booleans, null and empty string' => [['a' => true, 'b' => false, 'c' => null, 'd' => '']],
        'markup characters'               => [['a' => 'Fish & Chips <b> "q" \'s\' ]]>']],
        'CR, LF and TAB'                  => [['a' => "l1\r\nl2\rl3\tend"]],
        'control character U+0007'        => [['a' => "bell\x07"]],
        'U+FFFF'                          => [['a' => "x\u{FFFF}y"]],
        'U+2028 line separator'           => [['a' => "x\u{2028}y"]],
        'invalid UTF-8'                   => [['a' => "caf\xE9"]],
        'name with a space'               => [['a b' => 1]],
        'name that starts with a digit'   => [['1a' => 1]],
        'name with a non-ASCII letter'    => [['größe' => 1]],
        'name with a colon'               => [['xml:lang' => 'de']],
        'list instead of a map'           => [[1, 2]],
        'nested array as a value'         => [['a' => ['b' => 1]]],
        'no rows'                         => [],
    ];
    $findings = [];
    foreach ($cases as $label => $rows) {
        $input      = (string) json_encode($rows, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $findings[] = edgeCase('rows-to-xml', $label, $input, [
            'native (after json_encode)'            => static fn (): array|string => writtenRows($native->jsonToXml(json_encode($rows, JSON_PLAIN), 'rows', 'row')),
            'php: XMLWriter'                        => static fn (): array|string => writtenRows(rowsToXmlWithXmlWriter($rows)),
            'php: DOMDocument'                      => static fn (): array|string => writtenRows(rowsToXmlWithDom($rows)),
            'php: concatenation + htmlspecialchars' => static fn (): array|string => writtenRows(rowsToXmlWithConcatenation($rows)),
        ]);
    }

    return $findings;
}

/**
 * @return list<array{domain: string, case: string, input: string, outcomes: array<string, string>, differing: list<string>}>
 */
function htmlEdgeCases(PayloadNative $native): array
{
    $page  = static fn (string $body, string $head = '<meta charset="utf-8"><title>t</title>'): string => '<!DOCTYPE html><html><head>' . $head . '</head><body>' . $body . '</body></html>';
    $cases = [
        'no charset declaration, UTF-8 text'    => $page('<p>Größe</p><a href="/ü">ä</a>', '<title>Übersicht</title>'),
        'charset in http-equiv only'            => $page('<p>Größe</p>', '<meta http-equiv="Content-Type" content="text/html; charset=utf-8"><title>Übersicht</title>'),
        'charset in meta charset only'          => $page('<p>Größe</p>', '<meta charset="utf-8"><title>Übersicht</title>'),
        'misnested inline elements'             => $page('<b>one <i>two</b> three</i> <a href="/x">x</a>'),
        'paragraph closed by a block element'   => $page('<p>one<div>two</div><p>three<section>four</section>'),
        'text directly in a table'              => $page('<table><tr><td>cell</td></tr>stray <a href="/t">link</a></table>'),
        'markup in a script string'             => $page('<script>var s = "</p><a href=\'/s\'>x</a>";</script><p>visible</p>'),
        'end tag text in a script string'       => $page('<script>var s = "<\/script><a href=/s2>x</a>";</script><p>visible</p>'),
        'comment with a link'                   => $page('<!-- <a href="/c">c</a> --><p>visible</p>'),
        'unquoted and upper-case attributes'    => $page('<A HREF=/u>u</A><a href=\'/v\'>v</a><a HrEf="/w" href="/w2">w</a>'),
        'references in attribute and text'      => $page('<a href="/q?a=1&amp;b=2&copy=3">&copy 2026 &amp; &nbsp;&hellip;&#150;&#x41;</a>'),
        'link in template, noscript, textarea'  => $page('<template><a href="/tpl">t</a></template><noscript><a href="/ns">n</a></noscript><textarea><a href="/ta">x</a></textarea>'),
        'link and title in SVG'                 => $page('<svg><title>drawing</title><a href="/svg">s</a><a xlink:href="/xl">x</a></svg>', '<meta charset="utf-8">'),
        'two titles and a title in the body'    => $page('<title>body title</title><p>x</p>', '<meta charset="utf-8"><title>first</title><title>second</title>'),
        'markup in the title'                   => $page('<p>x</p>', '<meta charset="utf-8"><title>a <b>b</b> &amp; c</title>'),
        'no html, head or body tags'            => '<title>t</title><p>text <a href="/n">n</a>',
        'content after the end of the document' => $page('<p>in</p>') . '<p>after <a href="/after">a</a></p>',
        'nested anchors'                        => $page('<a href="/1">one <a href="/2">two</a></a>'),
        'custom elements'                       => $page('<my-card><a href="/card">card</a><span slot="x">s</span></my-card>'),
        'CDATA section in HTML'                 => $page('<p>a<![CDATA[ hidden <a href="/cd">x</a> ]]>b</p>'),
        'self-closing syntax on a div'          => $page('<div/><p>after</p><br/><a href="/sc"/>text</a>'),
        'NUL byte and invalid UTF-8'            => $page("<p>a\x00b caf\xE9</p>"),
        'style element in the body'             => $page('<style>p { color: red }</style><p>visible</p>'),
        'plaintext element'                     => $page('<p>before</p><plaintext><a href="/pt">not markup</a>'),
        'empty input'                           => '',
    ];
    $findings = [];
    foreach ($cases as $label => $html) {
        $findings[] = edgeCase('html', $label, $html, [
            'native'                     => static fn (): array => $native->htmlExtract($html),
            'php: DOMDocument::loadHTML' => static fn (): array => htmlExtractWithDom($html),
            'php: regular expressions'   => static fn (): array => htmlExtractWithRegex($html),
        ]);
    }

    return $findings;
}
