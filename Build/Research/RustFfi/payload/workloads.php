<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

/**
 * Deterministic inputs of the payload measurements. Every generator seeds the
 * Mersenne Twister itself, so a size always yields the same bytes.
 */
const PAYLOAD_SEED = 20261206;

const WORDS = [
    'Antwort', 'Größe', 'Übertragung', 'request', 'response', 'payload', 'Zeile', 'Tabelle', 'import', 'export',
    'Schlüssel', 'value', 'Prüfung', 'client', 'server', 'Fehler', 'retry', 'timeout', 'Datensatz', 'mapping',
    'Feld', 'Liste', 'Übersicht', 'detail', 'status', 'Bestellung', 'invoice', 'Lager', 'Preis', 'Straße',
    'naïve', 'café', 'jalapeño', 'fjord', 'Æther', 'łódź', '東京', 'данные', 'ελληνικά', 'emoji 😀',
];

/** Fragments that need escaping in XML, JSON or CSV. */
const AWKWARD = [
    'Fish & Chips', 'a < b', 'b > a', 'he said "yes"', "it's", 'C:\\exports\\', 'comma, separated', "two\nlines",
    '100 %', 'tab	stop', '<b>bold</b>', 'AT&T', '5 > 3 && 2 < 4', '"quoted"', 'semi;colon', 'back\\slash',
];

function words(int $count): string
{
    $parts = [];
    for ($index = 0; $index < $count; ++$index) {
        $parts[] = WORDS[mt_rand(0, count(WORDS) - 1)];
    }

    return implode(' ', $parts);
}

/** Text of about `$count` words; one in `$awkwardEvery` texts holds a fragment that needs escaping. */
function text(int $count, int $awkwardEvery = 6): string
{
    $text = words($count);
    if (mt_rand(1, $awkwardEvery) === 1) {
        $text .= ' ' . AWKWARD[mt_rand(0, count(AWKWARD) - 1)] . ' ' . words(2);
    }

    return $text;
}

function hex(int $length): string
{
    $hex = '';
    while (strlen($hex) < $length) {
        $hex .= dechex(mt_rand(0x10000000, 0x7FFFFFFF));
    }

    return substr($hex, 0, $length);
}

/**
 * An error response in the form of RFC 9457 (problem details), about 0.3 kB.
 */
function problemDocument(): string
{
    return '{"type":"https://api.example.test/problems/validation-error","title":"Your request is not valid.",'
        . '"status":422,"detail":"The field \'email\' must be a valid e-mail address.","instance":"/orders/4711",'
        . '"errors":[{"pointer":"/data/attributes/email","detail":"must be a valid e-mail address"}]}';
}

/**
 * One object of a list response with 30 members: scalars, text, two nested
 * objects and three lists, about 1 kB as JSON.
 *
 * @return array<string, mixed>
 */
function product(int $id): array
{
    return [
        'id'            => $id,
        'sku'           => 'SKU-' . str_pad((string) $id, 8, '0', STR_PAD_LEFT),
        'title'         => text(4),
        'slug'          => 'produkt-' . $id . '-' . hex(6),
        'description'   => text(28, 3),
        'price'         => mt_rand(100, 999999) / 100,
        'currency'      => ['EUR', 'USD', 'CHF'][mt_rand(0, 2)],
        'stock'         => mt_rand(0, 5000),
        'active'        => mt_rand(0, 9) !== 0,
        'created_at'    => gmdate('Y-m-d\TH:i:s\Z', 1500000000 + mt_rand(0, 200000000)),
        'updated_at'    => gmdate('Y-m-d\TH:i:s\Z', 1700000000 + mt_rand(0, 60000000)),
        'categories'    => [words(1), words(1), words(2)],
        'attributes'    => ['color' => words(1), 'size' => ['S', 'M', 'L', 'XL'][mt_rand(0, 3)], 'material' => words(2), 'weight' => mt_rand(1, 90000) / 1000, 'fragile' => mt_rand(0, 1) === 1],
        'images'        => ['https://cdn.example.test/img/' . hex(16) . '.jpg', 'https://cdn.example.test/img/' . hex(16) . '.webp'],
        'rating'        => mt_rand(10, 50) / 10,
        'reviews'       => mt_rand(0, 2500),
        'brand'         => words(1),
        'ean'           => (string) mt_rand(1000000, 9999999) . (string) mt_rand(100000, 999999),
        'width'         => mt_rand(1, 2000),
        'height'        => mt_rand(1, 2000),
        'depth'         => mt_rand(1, 2000),
        'tax_class'     => ['standard', 'reduced', 'zero'][mt_rand(0, 2)],
        'manufacturer'  => ['name' => text(2), 'country' => ['DE', 'AT', 'CH', 'PL', 'NL'][mt_rand(0, 4)], 'url' => 'https://www.example.test/' . hex(8)],
        'origin'        => ['DE', 'CN', 'US', 'IT', 'VN'][mt_rand(0, 4)],
        'url'           => 'https://shop.example.test/p/' . $id . '?ref=list&page=' . mt_rand(1, 40),
        'tags'          => [words(1), words(1), words(1), words(1)],
        'variants'      => null,
        'notes'         => text(10, 2),
        'checksum'      => hex(40),
        'last_modified' => 1700000000 + mt_rand(0, 60000000),
    ];
}

/**
 * A list response as an API returns it: an envelope with the array under
 * `data`. Characters above U+007F and slashes are written as they are, as
 * most servers send them.
 */
function productList(int $objects): string
{
    mt_srand(PAYLOAD_SEED + 1);
    $data = [];
    for ($id = 1; $id <= $objects; ++$id) {
        $data[] = product($id);
    }

    return json_encode(
        ['meta' => ['total' => $objects, 'page' => 1, 'per_page' => $objects, 'generated' => '2026-12-06T00:00:00Z'], 'data' => $data, 'links' => ['self' => 'https://api.example.test/products?page=1', 'next' => null]],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
}

function xmlText(string $text): string
{
    return htmlspecialchars($text, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
}

/**
 * An extension index in the layout of the TYPO3 Extension Repository file
 * `extensions.xml`, with the elements TYPO3 Core reads from it
 * (ExtensionXmlParser, TYPO3 main at 9da8f0d). About 1.3 kB per version.
 *
 * Seven of ten versions carry an upload date before 2017-04-04, which Core
 * skips; one in a hundred has a version number Core refuses.
 */
function terIndex(int $versions): string
{
    mt_srand(PAYLOAD_SEED + 2);
    $states     = ['alpha', 'beta', 'stable', 'stable', 'stable', 'experimental', 'test', 'obsolete', 'excludeFromUpdates', 'n/a'];
    $categories = ['be', 'module', 'fe', 'plugin', 'misc', 'services', 'templates', 'doc', 'example', 'distribution', ''];
    $names      = ['news', 'forms', 'shop', 'search', 'gallery', 'blog', 'events', 'maps', 'seo', 'tools'];
    $xml        = "<?xml version=\"1.0\" encoding=\"utf-8\" standalone=\"yes\" ?>\n<extensions>\n";
    $written    = 0;
    $extension  = 0;
    while ($written < $versions) {
        ++$extension;
        $key   = $names[mt_rand(0, count($names) - 1)] . '_' . $extension;
        $count = min($versions - $written, mt_rand(0, 99) < 70 ? mt_rand(1, 8) : mt_rand(9, 40));
        $owner = 'user' . mt_rand(1, 4000);
        $xml .= "\t<extension extensionkey=\"" . $key . "\">\n\t\t<downloadcounter>" . mt_rand(0, 4000000) . "</downloadcounter>\n";
        $major = 0;
        $minor = 0;
        for ($index = 0; $index < $count; ++$index) {
            if (mt_rand(0, 5) === 0) {
                ++$major;
                $minor = 0;
            } else {
                ++$minor;
            }
            $version = $major . '.' . $minor . '.' . mt_rand(0, 12);
            if (mt_rand(0, 99) === 0) {
                $version .= ['-dev', 'rc1', '.0'][mt_rand(0, 2)];
            }
            $uploaded     = mt_rand(0, 9) < 7 ? mt_rand(1100000000, 1491263999) : mt_rand(1491264001, 1790000000);
            $dependencies = [['kind' => 'depends', 'extensionKey' => 'typo3', 'versionRange' => mt_rand(6, 13) . '.4.0-' . mt_rand(10, 14) . '.4.99']];
            for ($dependency = mt_rand(0, 3); $dependency > 0; --$dependency) {
                $dependencies[] = ['kind' => ['depends', 'conflicts', 'suggests'][mt_rand(0, 2)], 'extensionKey' => 'ext' . mt_rand(1, 900), 'versionRange' => mt_rand(1, 9) . '.0.0-' . mt_rand(9, 12) . '.99.99'];
            }
            $distribution = mt_rand(0, 49) === 0;
            $xml .= "\t\t<version version=\"" . $version . "\">\n"
                . "\t\t\t<title>" . xmlText(text(3, 8)) . "</title>\n"
                . "\t\t\t<description>" . xmlText(text(24, 3)) . "</description>\n"
                . "\t\t\t<state>" . $states[mt_rand(0, count($states) - 1)] . "</state>\n"
                . "\t\t\t<reviewstate>" . (mt_rand(0, 30) === 0 ? -1 : 0) . "</reviewstate>\n"
                . "\t\t\t<category>" . $categories[mt_rand(0, count($categories) - 1)] . "</category>\n"
                . "\t\t\t<downloadcounter>" . mt_rand(0, 90000) . "</downloadcounter>\n"
                . "\t\t\t<lastuploaddate>" . $uploaded . "</lastuploaddate>\n"
                . "\t\t\t<uploadcomment>" . xmlText(text(14, 3) . "\n\n" . text(16, 3)) . "</uploadcomment>\n"
                . "\t\t\t<dependencies>" . xmlText(serialize($dependencies)) . "</dependencies>\n"
                . "\t\t\t<composerinfo>" . (mt_rand(0, 2) === 0 ? '' : xmlText('{"name":"vendor' . mt_rand(1, 500) . '/' . str_replace('_', '-', $key) . '"}')) . "</composerinfo>\n"
                . "\t\t\t<authorname>" . xmlText(text(2, 20)) . "</authorname>\n"
                . "\t\t\t<authoremail>" . $owner . "@example.test</authoremail>\n"
                . "\t\t\t<authorcompany>" . (mt_rand(0, 1) === 0 ? '' : xmlText(text(2, 10))) . "</authorcompany>\n"
                . "\t\t\t<ownerusername>" . $owner . "</ownerusername>\n"
                . "\t\t\t<t3xfilemd5>" . hex(32) . "</t3xfilemd5>\n"
                . "\t\t\t<artifactsha256>" . hex(64) . "</artifactsha256>\n"
                . "\t\t\t<documentation_link>" . (mt_rand(0, 3) === 0 ? '' : 'https://docs.example.test/p/' . $key . '/' . $version . '/en-us/?a=1&amp;b=2') . "</documentation_link>\n"
                . ($distribution ? "\t\t\t<distributionImage>https://extensions.typo3.org/fileadmin/ter/" . $key . "/Distribution.png</distributionImage>\n"
                    . "\t\t\t<distributionImageWelcome>https://extensions.typo3.org/fileadmin/ter/" . $key . "/DistributionWelcome.png</distributionImageWelcome>\n" : '')
                . "\t\t</version>\n";
            ++$written;
        }
        $xml .= "\t</extension>\n";
    }

    return $xml . "</extensions>\n";
}

/**
 * An XLIFF 1.2 file with one `trans-unit` per translation; identifiers in
 * the form `component|type|placeholder`.
 */
function xliff(int $units): string
{
    mt_srand(PAYLOAD_SEED + 3);
    $xml = "<?xml version=\"1.0\" encoding=\"utf-8\" standalone=\"yes\" ?>\n"
        . "<xliff version=\"1.2\" xmlns=\"urn:oasis:names:tc:xliff:document:1.2\">\n"
        . "\t<file source-language=\"en\" target-language=\"de\" datatype=\"plaintext\" original=\"messages\" date=\"2026-12-06T00:00:00Z\" product-name=\"research\">\n"
        . "\t\t<header/>\n\t\t<body>\n";
    for ($unit = 1; $unit <= $units; ++$unit) {
        $id = 'component' . ($unit % 97) . '|' . ['label', 'message', 'button', 'error'][$unit % 4] . '|placeholder.' . $unit;
        $xml .= "\t\t\t<trans-unit id=\"" . $id . "\">\n"
            . "\t\t\t\t<source>" . xmlText(text(mt_rand(2, 12), 5)) . "</source>\n"
            . "\t\t\t\t<target>" . xmlText(text(mt_rand(2, 12), 5)) . "</target>\n"
            . "\t\t\t</trans-unit>\n";
    }

    return $xml . "\t\t</body>\n\t</file>\n</xliff>\n";
}

function csvField(string $value): string
{
    return strpbrk($value, ",\"\r\n") === false ? $value : '"' . str_replace('"', '""', $value) . '"';
}

/**
 * RFC 4180 CSV with a header line and ten columns. Fields with separators,
 * quotes and line breaks are quoted; all other fields are not.
 */
function csvTable(int $rows): string
{
    mt_srand(PAYLOAD_SEED + 4);
    $csv = "id,sku,name,description,price,stock,category,updated,email,comment\n";
    for ($row = 1; $row <= $rows; ++$row) {
        $fields = [
            (string) $row,
            'SKU-' . str_pad((string) $row, 8, '0', STR_PAD_LEFT),
            text(3, 8),
            text(12, 3),
            number_format(mt_rand(100, 999999) / 100, 2, '.', ''),
            (string) mt_rand(0, 5000),
            words(1),
            gmdate('Y-m-d H:i:s', 1700000000 + mt_rand(0, 60000000)),
            'kunde' . mt_rand(1, 90000) . '@example.test',
            mt_rand(0, 3) === 0 ? '' : text(6, 2),
        ];
        $csv .= implode(',', array_map(csvField(...), $fields)) . "\n";
    }

    return $csv;
}

/**
 * Rows as a database driver returns them: integers, text, a decimal as a
 * string and NULL. Ten columns.
 *
 * @return list<array<string, int|string|null>>
 */
function tableRows(int $rows): array
{
    mt_srand(PAYLOAD_SEED + 5);
    $result = [];
    for ($row = 1; $row <= $rows; ++$row) {
        $result[] = [
            'uid'    => $row,
            'pid'    => mt_rand(1, 400),
            'title'  => text(4, 6),
            'teaser' => text(18, 2),
            'price'  => number_format(mt_rand(100, 999999) / 100, 2, '.', ''),
            'stock'  => mt_rand(0, 5000),
            'hidden' => mt_rand(0, 9) === 0 ? 1 : 0,
            'crdate' => 1700000000 + mt_rand(0, 60000000),
            'slug'   => '/produkte/' . hex(10),
            'note'   => mt_rand(0, 4) === 0 ? null : text(5, 3),
        ];
    }

    return $result;
}

function htmlText(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * An HTML5 page of about `$bytes` bytes with a head, navigation, articles
 * with inline links, a list, a table, inline script and style, comments and
 * character references. Every element is closed as the standard asks.
 */
function htmlPage(int $bytes): string
{
    mt_srand(PAYLOAD_SEED + 6);
    $html = "<!DOCTYPE html>\n<html lang=\"de\">\n<head>\n<meta charset=\"utf-8\">\n"
        . "<meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\">\n"
        . '<title>' . htmlText('Übersicht & Ergebnisse – ' . words(3)) . "</title>\n"
        . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
        . "<link rel=\"stylesheet\" href=\"/assets/site.css?v=42\">\n"
        . "<style>body { font-family: sans-serif; } a > b { color: #036; } /* p < div */</style>\n"
        . "<script>window.dataLayer = window.dataLayer || []; var markup = \"<a href='/not-a-link'>x<\\/a>\";</script>\n"
        . "</head>\n<body class=\"page\">\n<header><nav><ul>\n";
    for ($item = 1; $item <= 8; ++$item) {
        $html .= '<li><a href="/bereich/' . $item . '/?lang=de&amp;page=' . $item . '">' . htmlText(words(2)) . "</a></li>\n";
    }
    $html .= "</ul></nav></header>\n<main>\n";
    $article = 0;
    while (strlen($html) < $bytes) {
        ++$article;
        $html .= '<article id="a' . $article . '"><h2>' . htmlText(text(4)) . "</h2>\n"
            . '<p class="lead">' . htmlText(text(30, 2)) . ' <a href="https://www.example.test/artikel/' . $article . '">' . htmlText(words(3)) . "</a>.</p>\n"
            . '<p>' . htmlText(text(40, 2)) . ' &ndash; <em>' . htmlText(words(2)) . '</em> &amp; <strong>' . htmlText(words(2)) . "</strong>&nbsp;&copy; 2026<br>\n"
            . htmlText(text(20)) . " <a href='/kontakt?betreff=" . $article . "&amp;quelle=artikel' title=\"Kontakt\">" . htmlText(words(1)) . "</a></p>\n"
            . "<!-- <a href=\"/kommentar\">kein Link</a> -->\n"
            . '<ul><li>' . htmlText(text(6)) . '</li><li>' . htmlText(text(6)) . ' <a name="anker' . $article . '">' . htmlText(words(1)) . "</a></li></ul>\n"
            . '<table><thead><tr><th>' . htmlText(words(1)) . '</th><th>' . htmlText(words(1)) . "</th></tr></thead>\n<tbody>"
            . '<tr><td>' . mt_rand(1, 999) . '</td><td><a href="/tabelle/' . $article . '/1">' . htmlText(words(2)) . '</a></td></tr>'
            . '<tr><td>' . mt_rand(1, 999) . '</td><td>' . htmlText(text(5)) . "</td></tr></tbody></table>\n"
            . '<figure><img src="/bilder/' . hex(12) . '.jpg" alt="' . htmlText(text(3)) . '"><figcaption>' . htmlText(text(5)) . "</figcaption></figure>\n"
            . '<script type="application/ld+json">{"@type":"Article","headline":"' . hex(12) . "\",\"url\":\"https://www.example.test/x\"}</script>\n"
            . "</article>\n";
    }

    return $html . "</main>\n<footer><p>&copy; 2026 Beispiel GmbH &middot; <a href=\"/impressum\">Impressum</a> &middot; <a href=\"/datenschutz\">Datenschutz</a></p></footer>\n</body>\n</html>\n";
}

/**
 * The fields of a contact or order form as an application receives them:
 * fourteen text fields and `$items` line items of five fields each. All
 * values are strings, as PHP reads them from a request.
 *
 * @return array<string, string|list<array<string, string>>>
 */
function formFields(int $items): array
{
    mt_srand(PAYLOAD_SEED + 8);
    $fields = [
        'salutation' => 'Frau',
        'first_name' => words(1),
        'last_name'  => words(2),
        'email'      => 'kundin.' . hex(6) . '@example.test',
        'phone'      => '+49 341 ' . mt_rand(1000000, 9999999),
        'company'    => text(3, 4),
        'street'     => words(2) . ' ' . mt_rand(1, 200),
        'zip'        => (string) mt_rand(10000, 99999),
        'city'       => words(1),
        'country'    => 'DE',
        'subject'    => text(6, 3),
        'message'    => text(120, 2),
        'privacy'    => '1',
        'newsletter' => '0',
    ];
    for ($item = 0; $item < $items; ++$item) {
        $fields['items'][] = [
            'sku'      => 'SKU-' . hex(8),
            'title'    => text(4, 6),
            'quantity' => (string) mt_rand(1, 20),
            'price'    => number_format(mt_rand(100, 99999) / 100, 2, '.', ''),
            'note'     => mt_rand(0, 3) === 0 ? text(8, 2) : '',
        ];
    }

    return $fields;
}

/**
 * `$bytes` bytes of a file attachment, such as a PDF or an image: a block of
 * 64 kB from the seeded generator, repeated.
 */
function attachment(int $bytes): string
{
    mt_srand(PAYLOAD_SEED + 9);
    $block = '';
    while (strlen($block) < 65536) {
        $block .= pack('N', mt_rand());
    }

    return substr(str_repeat($block, intdiv($bytes, 65536) + 1), 0, $bytes);
}
