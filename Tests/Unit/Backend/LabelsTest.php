<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Backend\View\Labels;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locale;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

final class LabelsTest extends TestCase
{
    use PackageStubs;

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
        // The expected times do not depend on the PHP configuration of the developer.
        date_default_timezone_set('UTC');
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

    /** A name that ICU does not know would format figures by the rules of the server. */
    #[DataProvider('malformedLocales')]
    public function testAMalformedLocaleFallsBackToEnglish(string $locale): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('getLocale')->willReturn(new class ($locale) extends Locale {
            public function __construct(private readonly string $text)
            {
                parent::__construct();
            }

            public function __toString(): string
            {
                return $this->text;
            }
        });
        $labels = new Labels($this->factory($service));

        self::assertSame(['en', '1,234,567'], [$labels->manualLanguage(), $labels->number(1234567)]);
    }

    /** @return iterable<string,array{string}> */
    public static function malformedLocales(): iterable
    {
        yield 'characters before it' => ['@de'];

        yield 'characters after it' => ['de@'];

        yield 'line break after it' => ["de\n"];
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

    /** The package manager is a static property of the Core: the test has a process of its own. */
    #[RunInSeparateProcess]
    public function testTheVersionForTheManualIsTheInstalledOne(): void
    {
        $labels = new Labels($this->factory($this->createStub(LanguageService::class)));
        ExtensionManagementUtility::setPackageManager($this->packageManager([]));
        self::assertSame('', $labels->manualVersion());

        $packages = $this->packageManager(['nr_http_guard' => ['path' => '/app/vendor/netresearch/nr-http-guard']]);
        ExtensionManagementUtility::setPackageManager($packages);
        // A package without a version number, which the Core reports as an error.
        self::assertSame('', $labels->manualVersion());

        $packages->getPackage('nr_http_guard')->getPackageMetaData()->setVersion('0.2.1');
        self::assertSame('0.2.1', $labels->manualVersion());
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
        self::assertSame(['2026-10-09', '', ''], [$labels->date(1_791_548_400), $labels->date(0), $labels->date(-1)]);
    }

    /** @return iterable<string,array{string,float,string}> */
    public static function percentages(): iterable
    {
        yield 'English' => ['en', 12.34, '12.3%'];

        yield 'rounded up' => ['en', 12.35, '12.4%'];

        yield 'without a superfluous decimal' => ['en', 50.0, '50%'];

        yield 'everything' => ['en', 100.0, '100%'];

        yield 'nothing' => ['en', 0.0, '0%'];

        yield 'German separator and space' => ['de', 12.34, "12,3\u{00A0}%"];
    }

    #[DataProvider('percentages')]
    public function testPercentagesFollowTheLanguageOfTheUser(string $language, float $percentage, string $expected): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('getLocale')->willReturn(new Locale($language));
        self::assertSame($expected, (new Labels($this->factory($service)))->percent($percentage));
    }

    /** The axis of a chart has no space for the year, whatever its place in the format is. */
    #[DataProvider('axisFormats')]
    public function testTheAxisShowsTheHourOrTheDayWithoutTheYear(string $day, string $clock, string $expectedDay, string $expectedClock): void
    {
        $labels   = new Labels($this->factory($this->createStub(LanguageService::class)));
        $original = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        try {
            $GLOBALS['TYPO3_CONF_VARS'] = ['SYS' => ['ddmmyy' => $day, 'hhmm' => $clock]];
            self::assertSame([$expectedDay, $expectedClock], [$labels->slot(1_791_548_400, true), $labels->slot(1_791_548_400, false)]);
        } finally {
            $GLOBALS['TYPO3_CONF_VARS'] = $original;
        }
    }

    /** @return iterable<string,array{string,string,string,string}> */
    public static function axisFormats(): iterable
    {
        yield 'default' => ['Y-m-d', 'H:i', '10-09', '12:20'];

        yield 'German' => ['d.m.Y', 'H:i', '09.10.', '12:20'];

        yield 'British' => ['d/m/y', 'g:i A', '09/10', '12:20 PM'];

        yield 'American' => ['M j, Y', 'H.i', 'Oct 9', '12.20'];

        yield 'only a year' => ['Y', 'H:i', '10-09', '12:20'];
    }

    /** The unit tests run without a started TYPO3: the paths belong to a process of their own. */
    #[RunInSeparateProcess]
    public function testATextNamesThePathsOfThisInstallation(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('sL')->willReturn('Edit {policyFile}, then run {typo3} http-guard:config-check. {other}');
        $labels = new Labels($this->factory($service));
        self::assertSame('Edit config/system/additional.php, then run vendor/bin/typo3 http-guard:config-check. {other}', $labels->get('a'));

        $context = new ApplicationContext('Testing');
        Environment::initialize($context, true, true, '/app', '/app/public', '/app/var', '/app/config', '/app/typo3', 'UNIX');
        self::assertSame('Edit config/system/additional.php, then run vendor/bin/typo3 http-guard:config-check. {other}', $labels->get('a'));
        Environment::initialize($context, true, false, '/app', '/app', '/app/typo3temp/var', '/app/typo3conf', '/app/typo3', 'UNIX');
        self::assertSame('Edit typo3conf/system/additional.php, then run typo3/sysext/core/bin/typo3 http-guard:config-check. {other}', $labels->get('a'));
        // A configuration outside of the project is named with its whole path.
        Environment::initialize($context, true, true, '/app', '/app/public', '/app/var', '/etc/typo3', '/app/typo3', 'UNIX');
        self::assertStringStartsWith('Edit /etc/typo3/system/additional.php,', $labels->get('a'));
    }

    /** @return iterable<string,array{0:mixed,1:string,2:string}> */
    public static function dateFormats(): iterable
    {
        yield 'formats of the installation' => [['SYS' => ['ddmmyy' => 'd.m.Y', 'hhmm' => 'H.i']], '09.10.2026', '09.10.2026 12.20'];
        yield 'day only' => [['SYS' => ['ddmmyy' => 'd.m.Y', 'hhmm' => '']], '09.10.2026', '09.10.2026 12:20'];
        yield 'unusable values' => [['SYS' => ['ddmmyy' => 7, 'hhmm' => ['H']]], '2026-10-09', '2026-10-09 12:20'];
        yield 'no system settings' => [['SYS' => 'none'], '2026-10-09', '2026-10-09 12:20'];
        yield 'no configuration' => [null, '2026-10-09', '2026-10-09 12:20'];
    }

    #[DataProvider('dateFormats')]
    public function testDatesFollowTheFormatOfTheInstallation(mixed $configuration, string $day, string $time): void
    {
        $labels   = new Labels($this->factory($this->createStub(LanguageService::class)));
        $original = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        try {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame([$day, $time], [$labels->date(1_791_548_400), $labels->time(1_791_548_400)]);
        } finally {
            $GLOBALS['TYPO3_CONF_VARS'] = $original;
        }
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
