<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

/**
 * The rows TYPO3 Core writes when it imports the extension index, rebuilt
 * for the measurements from TYPO3 main at commit 9da8f0d (2026-12-05):
 * `ExtensionXmlParser` (ext/xml element handlers) and
 * `BulkExtensionRepositoryWriter::loadIntoDatabase()`.
 *
 * Kept from Core: the handlers and what they convert, the upload date
 * filter, the version number check, the column order. Not kept: Core's
 * `?: ''` before the state, the category and seven text fields, so a value
 * "0" gives state 0 and category 0 here where Core stores 999 and 4; the
 * synthetic index holds no such value. Left out: the
 * observer dispatch and the 25 getter calls per imported version (the row
 * is built from the properties directly, which favours this PHP path), and
 * the compressed stream: the parser is fed in chunks of 4096 bytes as in
 * Core, but from a string in memory.
 */
final class CoreIndexReader
{
    /** strtotime('2017-04-04T00:00:00+00:00'): Core imports only later uploads. */
    public const MINIMUM_UPLOAD_DATE = 1491264000;

    /** Column order of `BulkExtensionRepositoryWriter::$fieldNames`. */
    public const COLUMNS = [
        'extension_key', 'version', 'integer_version', 'current_version', 'alldownloadcounter', 'downloadcounter',
        'title', 'ownerusername', 'author_name', 'author_email', 'authorcompany', 'last_updated', 'md5hash',
        'artifact_sha256', 'remote', 'state', 'review_state', 'category', 'description', 'serialized_dependencies',
        'update_comment', 'documentation_link', 'distribution_image', 'distribution_welcome_image', 'composer_name',
    ];

    /**
     * Rows per INSERT statement in Core (`$maxRowsPerChunk`) on MySQL and
     * PostgreSQL. On SQLite Core lowers it to 39 (999 bound parameters / 25
     * columns); the series used 50 there too.
     */
    public const ROWS_PER_CHUNK = 50;

    private const STATES = [
        'alpha'              => 0, 'beta' => 1, 'stable' => 2, 'experimental' => 3, 'test' => 4, 'obsolete' => 5,
        'excludeFromUpdates' => 6, 'deprecated' => 7,
    ];

    private const CATEGORIES = [
        'be'  => 0, 'module' => 1, 'fe' => 2, 'plugin' => 3, 'misc' => 4, 'services' => 5, 'templates' => 6,
        'doc' => 8, 'example' => 9, 'distribution' => 10,
    ];

    private const VERSION_PATTERN       = '/^(0|[1-9]\d{0,2})\.(0|[1-9]\d{0,2})\.(0|[1-9]\d{0,2})$/';
    private const IMAGE_PATTERN         = '/^https:\/\/extensions\.typo3\.org[a-zA-Z0-9._\/]+Distribution\.png$/';
    private const WELCOME_IMAGE_PATTERN = '/^https:\/\/extensions\.typo3\.org[a-zA-Z0-9._\/]+DistributionWelcome\.png$/';

    private string $elementData              = '';
    private string $authorcompany            = '';
    private string $authoremail              = '';
    private string $authorname               = '';
    private string $category                 = '';
    private string $composerName             = '';
    private string $dependencies             = '';
    private string $description              = '';
    private int $extensionDownloadCounter    = 0;
    private string $extensionKey             = '';
    private int $lastuploaddate              = 0;
    private string $ownerusername            = '';
    private int $reviewstate                 = 0;
    private string $state                    = '';
    private string $t3xfilemd5               = '';
    private string $artifactSha256           = '';
    private string $title                    = '';
    private string $uploadcomment            = '';
    private string $version                  = '';
    private int $versionDownloadCounter      = 0;
    private string $documentationLink        = '';
    private string $distributionImage        = '';
    private string $distributionWelcomeImage = '';

    /** @var callable(list<int|string>): void */
    private $consumer;

    /**
     * Parses the index and hands every row Core would insert to `$consumer`.
     *
     * @param callable(list<int|string>): void $consumer
     */
    public function read(string $xml, callable $consumer, string $remote = 'ter'): void
    {
        $this->consumer = $consumer;
        $this->resetProperties(true);
        $parser = xml_parser_create();
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        xml_parser_set_option($parser, XML_OPTION_SKIP_WHITE, 0);
        xml_parser_set_option($parser, XML_OPTION_TARGET_ENCODING, 'utf-8');
        xml_set_element_handler(
            $parser,
            $this->startElement(...),
            function ($parser, string $elementName) use ($remote): void {
                $this->endElement($elementName, $remote);
            },
        );
        xml_set_character_data_handler($parser, $this->characterData(...));
        feedXmlParser($parser, $xml, 4096);
    }

    /**
     * @return list<list<int|string>>
     */
    public function rows(string $xml, string $remote = 'ter'): array
    {
        $rows = [];
        $this->read($xml, static function (array $row) use (&$rows): void {
            $rows[] = $row;
        }, $remote);

        return $rows;
    }

    /**
     * The same row from the strings the native function returns for one
     * `version` element, or null when Core would skip the version.
     *
     * @param array<string, string> $fields
     *
     * @return list<int|string>|null
     */
    public static function rowFromStrings(array $fields, string $remote = 'ter'): ?array
    {
        $uploaded = (int) ($fields['lastuploaddate'] ?? 0);
        $version  = $fields['@version'];
        if ($uploaded <= self::MINIMUM_UPLOAD_DATE || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            return null;
        }
        $image   = $fields['distributionImage'] ?? '';
        $welcome = $fields['distributionImageWelcome'] ?? '';
        $name    = '';
        if (isset($fields['composerinfo'])) {
            $composerInfo = json_decode($fields['composerinfo'], true);
            $name         = is_array($composerInfo) ? ($composerInfo['name'] ?? '') : '';
        }

        return [
            $fields['extension@extensionkey'],
            $version,
            self::integerVersion($version),
            0,
            (int) ($fields['extension/downloadcounter'] ?? 0),
            (int) ($fields['downloadcounter'] ?? 0),
            $fields['title'] ?? '',
            $fields['ownerusername'] ?? '',
            $fields['authorname'] ?? '',
            $fields['authoremail'] ?? '',
            $fields['authorcompany'] ?? '',
            $uploaded,
            $fields['t3xfilemd5'] ?? '',
            $fields['artifactsha256'] ?? '',
            $remote,
            self::stateValue($fields['state'] ?? ''),
            (int) ($fields['reviewstate'] ?? 0),
            self::categoryValue($fields['category'] ?? ''),
            $fields['description'] ?? '',
            isset($fields['dependencies']) ? self::convertDependencies($fields['dependencies']) : '',
            $fields['uploadcomment'] ?? '',
            $fields['documentation_link'] ?? '',
            preg_match(self::IMAGE_PATTERN, $image) === 1 ? $image : '',
            preg_match(self::WELCOME_IMAGE_PATTERN, $welcome) === 1 ? $welcome : '',
            $name,
        ];
    }

    private static function convertDependencies(string $serialized): string
    {
        $newDependencies = [];
        // Core's ExtensionXmlParser makes this call too; allowed_classes => false admits no object.
        // nosemgrep: php.lang.security.unserialize-use.unserialize-use
        $dependenciesArray = @unserialize($serialized, ['allowed_classes' => false]);
        if (is_array($dependenciesArray)) {
            foreach ($dependenciesArray as $version) {
                if (!empty($version['kind']) && !empty($version['extensionKey'])) {
                    $newDependencies[$version['kind']][$version['extensionKey']] = $version['versionRange'];
                }
            }
        }

        return serialize($newDependencies);
    }

    /** `VersionNumberUtility::convertVersionStringToArray()['version_int']` for a checked version number. */
    private static function integerVersion(string $version): int
    {
        [$major, $minor, $patch] = explode('.', $version);

        return (int) $major * 1000000 + (int) $minor * 1000 + (int) $patch;
    }

    /** `ExtensionState::fromValue()`. */
    private static function stateValue(string $state): int
    {
        if ($state !== '' && (string) (int) $state === $state) {
            return in_array((int) $state, self::STATES, true) ? (int) $state : 999;
        }

        return self::STATES[$state] ?? 999;
    }

    /** `ExtensionCategory::fromValue()`. */
    private static function categoryValue(string $category): int
    {
        if ($category !== '' && (string) (int) $category === $category) {
            return in_array((int) $category, self::CATEGORIES, true) ? (int) $category : 4;
        }

        return self::CATEGORIES[$category] ?? 4;
    }

    /**
     * @param array<string, string> $attrs
     */
    private function startElement(mixed $parser, string $elementName, array $attrs): void
    {
        switch ($elementName) {
            case 'extension':
                $this->extensionKey = $attrs['extensionkey'];
                break;
            case 'version':
                $this->version = $attrs['version'];
                break;
            default:
                $this->elementData = '';
        }
    }

    private function endElement(string $elementName, string $remote): void
    {
        switch ($elementName) {
            case 'extension':
                $this->resetProperties(true);
                break;
            case 'version':
                if ($this->lastuploaddate > self::MINIMUM_UPLOAD_DATE && preg_match(self::VERSION_PATTERN, $this->version) === 1) {
                    ($this->consumer)([
                        $this->extensionKey,
                        $this->version,
                        self::integerVersion($this->version),
                        0,
                        $this->extensionDownloadCounter,
                        $this->versionDownloadCounter,
                        $this->title,
                        $this->ownerusername,
                        $this->authorname,
                        $this->authoremail,
                        $this->authorcompany,
                        $this->lastuploaddate,
                        $this->t3xfilemd5,
                        $this->artifactSha256,
                        $remote,
                        self::stateValue($this->state),
                        $this->reviewstate,
                        self::categoryValue($this->category),
                        $this->description,
                        $this->dependencies,
                        $this->uploadcomment,
                        $this->documentationLink,
                        $this->distributionImage,
                        $this->distributionWelcomeImage,
                        $this->composerName,
                    ]);
                }
                $this->resetProperties();
                break;
            case 'downloadcounter':
                // downloadcounter can be a child node of extension or version
                if ($this->version === '') {
                    $this->extensionDownloadCounter = (int) $this->elementData;
                } else {
                    $this->versionDownloadCounter = (int) $this->elementData;
                }
                break;
            case 'title':
                $this->title = $this->elementData;
                break;
            case 'description':
                $this->description = $this->elementData;
                break;
            case 'state':
                $this->state = $this->elementData;
                break;
            case 'reviewstate':
                $this->reviewstate = (int) $this->elementData;
                break;
            case 'category':
                $this->category = $this->elementData;
                break;
            case 'lastuploaddate':
                $this->lastuploaddate = (int) $this->elementData;
                break;
            case 'uploadcomment':
                $this->uploadcomment = $this->elementData;
                break;
            case 'dependencies':
                $this->dependencies = self::convertDependencies($this->elementData);
                break;
            case 'authorname':
                $this->authorname = $this->elementData;
                break;
            case 'authoremail':
                $this->authoremail = $this->elementData;
                break;
            case 'authorcompany':
                $this->authorcompany = $this->elementData;
                break;
            case 'ownerusername':
                $this->ownerusername = $this->elementData;
                break;
            case 't3xfilemd5':
                $this->t3xfilemd5 = $this->elementData;
                break;
            case 'artifactsha256':
                $this->artifactSha256 = $this->elementData;
                break;
            case 'documentation_link':
                $this->documentationLink = $this->elementData;
                break;
            case 'distributionImage':
                if (preg_match(self::IMAGE_PATTERN, $this->elementData) === 1) {
                    $this->distributionImage = $this->elementData;
                }
                break;
            case 'distributionImageWelcome':
                if (preg_match(self::WELCOME_IMAGE_PATTERN, $this->elementData) === 1) {
                    $this->distributionWelcomeImage = $this->elementData;
                }
                break;
            case 'composerinfo':
                $composerInfo       = json_decode($this->elementData, true);
                $this->composerName = is_array($composerInfo) ? ($composerInfo['name'] ?? '') : '';
                break;
        }
    }

    private function resetProperties(bool $resetAll = false): void
    {
        // Resetting "version" is mandatory: "downloadcounter" is a child of extension and of version.
        $this->version        = $this->authorcompany = $this->authorname = $this->authoremail = $this->category = $this->composerName = $this->dependencies = $this->state = '';
        $this->description    = $this->ownerusername = $this->t3xfilemd5 = $this->artifactSha256 = $this->title = $this->uploadcomment = $this->documentationLink = $this->distributionImage = $this->distributionWelcomeImage = '';
        $this->lastuploaddate = $this->reviewstate = $this->versionDownloadCounter = 0;
        if ($resetAll) {
            $this->extensionKey             = '';
            $this->extensionDownloadCounter = 0;
        }
    }

    private function characterData(mixed $parser, string $data): void
    {
        $this->elementData .= $data;
    }
}
