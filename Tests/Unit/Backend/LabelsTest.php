<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Backend\View\Labels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locale;

final class LabelsTest extends TestCase
{
    private const FILE = 'LLL:EXT:nr_http_guard/Resources/Private/Language/locallang_mod.xlf:';

    private mixed $language = null;
    private mixed $user     = null;
    private string $zone    = 'UTC';

    protected function setUp(): void
    {
        $this->language = $GLOBALS['LANG'] ?? null;
        $this->user     = $GLOBALS['BE_USER'] ?? null;
        $this->zone     = date_default_timezone_get();
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['LANG']    = $this->language;
        $GLOBALS['BE_USER'] = $this->user;
        if ($this->language === null) {
            unset($GLOBALS['LANG']);
        }
        if ($this->user === null) {
            unset($GLOBALS['BE_USER']);
        }
        date_default_timezone_set($this->zone);
    }

    public function testALabelIsReadFromTheModuleLanguageFile(): void
    {
        self::assertSame(self::FILE, Labels::FILE);
        $service = $this->createMock(LanguageService::class);
        $service->expects(self::exactly(2))->method('sL')->willReturnMap([[self::FILE . 'tab.overview', 'Overview'], [self::FILE . 'missing', '']]);
        $labels = new Labels($this->factory($service));

        self::assertSame('Overview', $labels->get('tab.overview', 'fallback'));
        self::assertSame('fallback', $labels->get('missing', 'fallback'));
    }

    public function testAMissingLabelWithoutFallbackIsEmptyAndAFailingLanguageServiceIsNotFatal(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('sL')->willThrowException(new RuntimeException('language file is broken'));
        $labels = new Labels($this->factory($service));

        self::assertSame('', $labels->get('tab.overview'));
        self::assertSame('fallback', $labels->get('tab.overview', 'fallback'));
        self::assertSame('1 of 2', $labels->format('tab.overview', [1, 2], '%d of %d'));
    }

    public function testPlaceholdersAreFilledAndABrokenTranslationIsShownAsItIs(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('sL')->willReturnMap(
            [
                [self::FILE . 'summary', '%1$s to %2$s of %3$s'],
                [self::FILE . 'broken', '%s and %s and %s'],
                [self::FILE . 'plain', 'no placeholder'],
            ],
        );
        $labels = new Labels($this->factory($service));

        self::assertSame('1 to 25 of 51', $labels->format('summary', ['1', '25', '51']));
        self::assertSame('%s and %s and %s', $labels->format('broken', ['only one']));
        self::assertSame('no placeholder', $labels->format('plain', []));
        self::assertSame('7 days', $labels->format('unknown', [7], '%d days'));
    }

    /** @return iterable<string,array{0:Locale|null,1:string,2:string}> */
    public static function locales(): iterable
    {
        // The separator of a region depends on the ICU version: any grouped form counts there.
        $grouped = '/^1[.,\x{00A0}\x{202F} ]234[.,\x{00A0}\x{202F} ]567$/u';
        yield 'English' => [new Locale('en'), '/^1,234,567$/', 'en'];
        yield 'English with region' => [new Locale('en-GB'), '/^1,234,567$/', 'en'];
        yield 'German' => [new Locale('de'), '/^1\.234\.567$/', 'de'];
        yield 'German with region' => [new Locale('de-AT'), $grouped, 'de'];
        yield 'another language reads the English manual' => [new Locale('fr'), $grouped, 'en'];
        yield 'no locale' => [null, '/^1,234,567$/', 'en'];
    }

    #[DataProvider('locales')]
    public function testNumbersFollowTheLanguageOfTheUser(?Locale $locale, string $number, string $manual): void
    {
        $service = $this->createMock(LanguageService::class);
        // The locale is read once and then remembered.
        $service->expects(self::once())->method('getLocale')->willReturn($locale);
        $labels = new Labels($this->factory($service));

        self::assertMatchesRegularExpression($number, $labels->number(1234567));
        self::assertSame('0', $labels->number(0));
        self::assertSame('999', $labels->number(999));
        self::assertSame($manual, $labels->manualLanguage());
        self::assertSame($manual, $labels->manualLanguage());
    }

    public function testAnUnusableLocaleFallsBackToEnglish(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('getLocale')->willThrowException(new RuntimeException('no locale'));
        $labels = new Labels($this->factory($service));

        self::assertSame('en', $labels->manualLanguage());
        self::assertSame('12,345', $labels->number(12345));
        self::assertSame('-12,345', $labels->number(-12345));
    }

    public function testTimesAreShownInTheTimeZoneOfTheServerAndAnUnknownTimeIsEmpty(): void
    {
        $labels = new Labels($this->factory($this->createStub(LanguageService::class)));
        date_default_timezone_set('Europe/Berlin');
        self::assertSame('2026-10-09 14:20', $labels->time(1_791_548_400));
        self::assertSame('1970-01-01 01:00', $labels->time(1));
        date_default_timezone_set('UTC');
        self::assertSame('2026-10-09 12:20', $labels->time(1_791_548_400));
        self::assertSame('', $labels->time(0));
        self::assertSame('', $labels->time(-1));
    }

    public function testTheLanguageServiceOfTheRequestIsPreferredAndCreatedOnlyOnce(): void
    {
        $global = $this->createStub(LanguageService::class);
        $global->method('sL')->willReturn('from the request');
        $GLOBALS['LANG'] = $global;
        $factory         = $this->createMock(LanguageServiceFactory::class);
        $factory->expects(self::never())->method('createFromUserPreferences');
        $labels = new Labels($factory);

        self::assertSame('from the request', $labels->get('a'));
        self::assertSame('from the request', $labels->get('b'));
    }

    public function testWithoutARequestLanguageTheUserPreferencesDecide(): void
    {
        $user               = $this->createStub(BackendUserAuthentication::class);
        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['LANG']    = 'not a language service';
        $service            = $this->createStub(LanguageService::class);
        $service->method('sL')->willReturn('for the user');
        $factory = $this->createMock(LanguageServiceFactory::class);
        $factory->expects(self::once())->method('createFromUserPreferences')->with(self::identicalTo($user))->willReturn($service);
        $labels = new Labels($factory);

        self::assertSame('for the user', $labels->get('a'));
        self::assertSame('for the user', $labels->get('b'));
    }

    public function testWithoutABackendUserTheDefaultLanguageIsUsed(): void
    {
        $GLOBALS['BE_USER'] = 'not a backend user';
        $service            = $this->createStub(LanguageService::class);
        $service->method('sL')->willReturn('default');
        $factory = $this->createMock(LanguageServiceFactory::class);
        $factory->expects(self::once())->method('createFromUserPreferences')->with(null)->willReturn($service);

        self::assertSame('default', (new Labels($factory))->get('a'));
    }

    private function factory(LanguageService $service): LanguageServiceFactory
    {
        $factory = $this->createStub(LanguageServiceFactory::class);
        $factory->method('createFromUserPreferences')->willReturn($service);

        return $factory;
    }
}
