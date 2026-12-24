<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

<p align="center">
  <a href="https://www.lufox.de/">
    <img src="Resources/Public/Icons/Extension.svg" alt="Lufox Digital GmbH" width="80" height="80">
  </a>
</p>

<h1 align="center">HTTP Guard für TYPO3</h1>

<p align="center">
  Standardmäßiger SSRF-Schutz für den HTTP-Client von TYPO3.<br>
  Installieren, aktivieren und bestehende RequestFactory-Aufrufe schützen.
</p>

<p align="center"><a href="README.md">English</a> · <strong>Deutsch</strong></p>

<!-- Zeile 1: CI und Abdeckung -->
<p align="center">
  <a href="https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml"><img src="https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml/badge.svg?branch=main" alt="CI-Status auf main"></a>
  <a href="https://app.codecov.io/gh/netresearch/typo3_http_guard"><img src="https://codecov.io/gh/netresearch/typo3_http_guard/graph/badge.svg" alt="Status des Codecov-Dienstes"></a>
</p>

<!-- Zeile 2: Geprüfter Sicherheitsbericht und Release-Herkunft -->
<p align="center">
  <a href="https://securityscorecards.dev/viewer/?uri=github.com/lufox-digital/typo3_http_guard"><img src="https://api.securityscorecards.dev/projects/github.com/lufox-digital/typo3_http_guard/badge" alt="OpenSSF-Scorecard-Bericht"></a>
  <a href="https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091"><img src="https://img.shields.io/badge/provenance-v0.1.1%20verified-blue.svg" alt="Prüfung von Archivherkunft und Signaturen für v0.1.1"></a>
</p>

<!-- Zeile 3: Unterstützte Bereiche, Lizenz und Release-Stand -->
<p align="center">
  <a href="Documentation/Localization.de_DE/Installation/Index.rst"><img src="https://img.shields.io/badge/status-0.1.5%20alpha-orange.svg" alt="Status: 0.1.5 Alpha"></a>
  <a href="Documentation/Localization.de_DE/Development/Index.rst"><img src="https://img.shields.io/badge/PHP-%5E8.2-blue.svg?logo=php" alt="PHP-Constraint: ^8.2"></a>
  <a href="Documentation/Localization.de_DE/Installation/Index.rst"><img src="https://img.shields.io/badge/TYPO3-13%20%7C%2014-orange.svg?logo=typo3" alt="Unterstützte TYPO3-Hauptversionen: 13 und 14"></a>
  <a href="LICENSE.txt"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg" alt="Lizenz: GPL-2.0-or-later"></a>
</p>

<!-- Zeile 4: Veröffentlichte Metadaten des TYPO3 Extension Repository -->
<p align="center">
  <a href="https://packagist.org/packages/netresearch/nr-http-guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/composer/shields.svg" alt="Composer-Paket"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/downloads/shields.svg" alt="TER-Downloads"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/extension/shields.svg" alt="Extension-Schlüssel"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/stability/shields.svg" alt="TER-Stabilität"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/typo3/shields.svg" alt="TYPO3-Hauptversionen im TER"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/version/shields.svg" alt="Veröffentlichte TER-Version"></a>
</p>

Entwickelt von der [Lufox Digital GmbH](https://www.lufox.de/).

**HTTP Guard** (Extension-Schlüssel `nr_http_guard`, Composer-Paket
`netresearch/nr-http-guard`) ist eine TYPO3-Extension, die ausgehende
HTTP-Anfragen vor Server-Side Request Forgery (SSRF) schützt. Sie prüft die
Anfragen, die die `RequestFactory` von TYPO3 über den Handler-Stack von TYPO3
sendet, einschließlich der DNS-Ergebnisse und Redirects, und lehnt Verbindungen
zu privaten Adressen, Loopback-Adressen, Cloud-Metadatenadressen und anderen
nicht öffentlichen Adressen ab, bevor sie aufgebaut werden. Mit Guzzle 7 wird
eine Anfrage mit eigener Option `handler` nicht geprüft; siehe
[Grenzen](#grenzen).

**Interaktiver Policy-Explorer:**
[Deutsch](https://lufox-digital.github.io/typo3_http_guard/?lang=de) ·
[English](https://lufox-digital.github.io/typo3_http_guard/?lang=en).
URL- und IP-Klassifizierungen, begrenzte Endpunktfreigaben und Sperrregeln
lassen sich im Browser erkunden. Der Simulator verwendet den versionierten
Adresskorpus der Extension und kontaktiert eingegebene Ziele nie. Siehe die
[Entwicklung des Explorers](Website/README.md) (englisch).

## Inhalt

- [Was HTTP Guard leistet](#was-http-guard-leistet)
- [Eckdaten](#eckdaten)
- [Funktionsweise in fünf Schritten](#funktionsweise-in-fünf-schritten)
- [Funktionen](#funktionen)
- [Schnellstart](#schnellstart)
- [Beispiel für Entwicklerinnen und Entwickler](#beispiel-für-entwicklerinnen-und-entwickler)
- [Dokumentation](#dokumentation)
- [Häufige Fragen](#häufige-fragen)
- [Grenzen](#grenzen)
- [Voraussetzungen](#voraussetzungen)
- [Sicherheit und Release-Status](#sicherheit-und-release-status)
- [Mitwirken](#mitwirken)
- [Entwicklung](#entwicklung)
- [Mitwirkende](#mitwirkende)
- [Lizenz](#lizenz)

## Was HTTP Guard leistet

Nach Installation und Aktivierung ergänzt **HTTP Guard** den Standard-HTTP-Client
von TYPO3 (`TYPO3\CMS\Core\Http\RequestFactory`) um einen Schutz vor Server-Side
Request Forgery (SSRF). Bestehende Aufrufe über die registrierte Factory werden
automatisch geschützt. Für den Standardschutz sind weder Änderungen an der
Anwendung noch eine eigene Policy-Konfiguration nötig.

Ruft eine Anwendung URLs aus Benutzereingaben, Importen oder externen Daten ab,
sperrt der Standardmodus `enforce` private Adressen, Loopback-Adressen,
Cloud-Metadatenziele und Adressbereiche für besondere Zwecke, bevor eine
Verbindung beginnt.
DNS-Ergebnisse und Redirects werden ebenfalls geprüft; erlaubte Verbindungen
werden an die geprüften IP-Adressen gebunden.

Interne Integrationen benötigen Endpunktprofile und Clients, die ausdrücklich an
diese Profile gebunden sind. Ein Profil gibt gewöhnlichen RequestFactory-Aufrufen
keinen internen Zugriff; eine Profil-ID aus einer Benutzereingabe erteilt diese
Berechtigung nicht.

Der Extension-Schlüssel lautet `nr_http_guard`, der Name des Composer-Pakets
`netresearch/nr-http-guard`. Sicherheitskern, Policydaten und Handbuch sind in
dieser einen Extension enthalten.

## Eckdaten

| Thema | Angabe |
| --- | --- |
| Zweck | Egress-Kontrolle und SSRF-Schutz für ausgehende HTTP- und HTTPS-Anfragen einer TYPO3-Installation |
| Extension-Schlüssel und Paket | `nr_http_guard`, Composer-Paket `netresearch/nr-http-guard` |
| Release-Status | Version 0.1.5, eine Alpha-Version zur Evaluierung |
| Unterstützte Versionen | TYPO3 `^13.4.12` oder `^14.3`, PHP `^8.2`, Guzzle `^7.15.2` oder `^8.2`, `ext-curl` |
| Geschützte Pfade | Die `RequestFactory` von TYPO3 nach der Registrierung, gebundene PSR-18-Clients und Public Fetch |
| Modi | `enforce` (Standard, blockiert), `observe` (meldet, sendet abgelehnte Anfragen trotzdem) und `disabled` |
| Konfiguration | `$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`; für öffentliche Anfragen optional, für interne Endpunkte erforderlich |
| Öffentliche PHP-API | `Netresearch\HttpGuard\EndpointClientFactoryInterface`, `Netresearch\HttpGuard\PublicFetchClientInterface`, `Netresearch\HttpGuard\OutboundPolicyExceptionInterface`; für Roh-URLs `Netresearch\HttpGuard\TargetNormalizer::assertRawUri()` |
| Kommandozeile | `http-guard:doctor`, `http-guard:config-check`, `http-guard:policy-check`, `http-guard:legacy-report` |
| Entscheidungsprotokoll | Logging-Framework von TYPO3, Komponente `Netresearch.HttpGuard`, mit stabilen Ursachencodes |
| Nicht unterstützt | HTTP-Proxys, der PHP-Stream-Handler, HTTP/3 und andere Protokolle als HTTP und HTTPS |
| Lizenz | GPL-2.0-or-later; der eingebettete Sicherheitskern steht unter der MIT-Lizenz |

## Funktionsweise in fünf Schritten

1. **Registrieren.** Nach dem Start von TYPO3 setzt die Extension je eine
   Guard-Middleware vor und hinter die Guzzle-Middlewares des Projekts und
   dekoriert `RequestFactory`.
2. **Normalisieren.** Jedes Anfrageziel wird streng geparst. Nur HTTP und HTTPS
   werden akzeptiert; Zugangsdaten in der URL, Fragmente, Backslashes,
   Steuerzeichen und nicht kanonische IPv4-Schreibweisen wie `127.1` oder
   `0x7f.0.0.1` werden abgelehnt. Andere Schreibweisen einer IPv6-Adresse und
   ein abschließender Punkt werden vor der Prüfung normalisiert.
3. **Auflösen und klassifizieren.** Der Hostname wird vom eigenen DNS-Resolver
   des Guards oder aus statischen Policy-Einträgen aufgelöst. Jede ermittelte
   Adresse wird anhand versionierter Adressregeln klassifiziert. Eine einzige
   verbotene Adresse führt zur Ablehnung der gesamten Anfrage.
4. **Binden und senden.** Eine erlaubte Anfrage wird mit cURL gesendet und an
   die geprüften Adressen gebunden. Es gibt keinen Rückfall auf einen anderen
   Transport.
5. **Erneut prüfen und melden.** Redirect-Schritte und neue Versuche durchlaufen
   dieselben Prüfungen erneut. Entscheidungen werden als bereinigte Ereignisse
   mit einem stabilen Ursachencode gemeldet.

## Funktionen

- Strenge Normalisierung der Ziele und Klassifizierung von IPv4- und
  IPv6-Adressen, einschließlich gemappter IPv6-Adressen und der Sperre von
  Metadatenadressen.
- Kontrollierte DNS-Auflösung mit vollständiger Auswertung von CNAME-Ketten,
  Prüfung der gesamten Adressmenge, begrenzten Abfragen und Wiederholung über
  TCP bei abgeschnittenen Antworten.
- Bindung des cURL-Ziels an die geprüften Adressen und Policyprüfungen für
  Redirects, Wiederholungen und den Start der Übertragung; nicht unterstützte
  Proxys und Transportoptionen werden abgelehnt (fail closed).
- Gebundene PSR-18-Clients für Endpunkte und eine Public-Fetch-API ohne
  Zugangsdaten.
- Die Modi `enforce`, `observe` und `disabled`, Konfigurationsprüfung,
  Offline-Diagnose und bereinigte Entscheidungsereignisse.
- Klassische TYPO3-Installation aus einem Extension-ZIP ohne Composer-Befehl und
  ohne separate HTTP-Guard-Bibliothek.

## Schnellstart

> **Wichtig:** Der Schutz beginnt im Modus `enforce`, sobald die Extension aktiv
> ist. Bestehende Integrationen, die interne Hosts aufrufen, Redirects auf einen
> anderen Origin folgen, einen HTTP-Proxy benötigen oder nicht unterstützte
> Anfrageoptionen verwenden, funktionieren dann nicht mehr: Der Guard lehnt ihre
> Anfragen ab. Zuerst auf einem Staging-System installieren; das
> [Vorgehen zur Einführung](Documentation/Localization.de_DE/AdministratorGuide/Setup.rst)
> beschreibt eine Beobachtungsphase.

### Composer-Projekte

Die veröffentlichte 0.1-Reihe von
[Packagist](https://packagist.org/packages/netresearch/nr-http-guard)
installieren:

```bash
composer require netresearch/nr-http-guard:^0.1
```

Composer registriert die Extension automatisch. In einem neuen Projekt zuerst
`typo3 setup` ausführen: Versionen bis 0.1.5 brechen diesen Befehl ab, solange
die Extension installiert ist. Version 0.1.5 ist eine Alpha-Version zur
Evaluierung; die Voraussetzungen für Core und Transport nennt die
[Installationsanleitung](Documentation/Localization.de_DE/Installation/Index.rst).

### Klassisches TYPO3

`nr_http_guard` aus dem
[TYPO3 Extension Repository](https://extensions.typo3.org/extension/nr_http_guard)
installieren. Die Extension im Extension Manager aktivieren und die System- und
Dependency-Injection-Caches neu aufbauen.

Für eine manuelle Installation aus den
[GitHub-Releases](https://github.com/lufox-digital/typo3_http_guard/releases)
das Quellarchiv entpacken und den Inhalt seines Ordners `nr-http-guard/` nach
`typo3conf/ext/nr_http_guard/` kopieren, dann die Extension aktivieren und die
Caches neu aufbauen. Für den ZIP-Import des Extension Managers das TER-Paket
verwenden.

Das unterstützte offizielle TYPO3-Archiv liefert die Laufzeit-Dependencies von
Drittanbietern. Die `composer.json` der Extension beibehalten: TYPO3 verwendet
ihre Metadaten zum Laden der Klassen auch im klassischen Modus. Eine separate
HTTP-Guard-Bibliothek ist nicht nötig.

### Installation prüfen

Der standardmäßige SSRF-Schutz ist nach Installation und Aktivierung aktiv. Für
gewöhnliche öffentliche HTTP-Anfragen ist keine Endpunktkonfiguration nötig.

Installation und Laufzeit in einem Composer-Projekt prüfen:

```bash
vendor/bin/typo3 cache:flush
vendor/bin/typo3 http-guard:config-check
vendor/bin/typo3 http-guard:doctor
```

`doctor` endet mit dem Exitcode 0 und meldet `"protected":true`, wenn der
unterstützte geschützte Modus aktiv ist. Der Exitcode 2 kennzeichnet einen
ausdrücklich ungeschützten Modus, der Exitcode 3 eine ungültige Konfiguration,
einen konfigurierten Proxy oder eine nicht unterstützte Fähigkeit.

Eine URL anhand der Policy bewerten, ohne eine Anfrage zu senden:

```bash
vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
```

```json
{"mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}
```

Bei einer Ablehnung endet der Befehl mit dem Exitcode 2. Die gezeigte Ausgabe
gehört zur Standardpolicy; der Wert von `policyRevision` ändert sich mit der
Policy.

Klassische Installationen verwenden stattdessen den CLI-Einstieg ihres Core.
Diese Diagnosebefehle senden keine HTTP-Anfrage an ein Ziel. Der
[Anleitung zur Einführung](Documentation/Localization.de_DE/AdministratorGuide/Setup.rst)
folgen und sowohl ein öffentliches Ziel als auch ein abgelehntes internes Ziel
über den tatsächlichen Client-Pfad der Anwendung testen.

## Beispiel für Entwicklerinnen und Entwickler

Die Beispiele stammen aus dem
[Entwicklerleitfaden](Documentation/Localization.de_DE/DeveloperGuide/Index.rst)
und seinen [Rezepten](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst).
Sie wurden zuletzt am 24. Dezember 2026 mit dem Code des Commits `b6454cd`
ausgeführt, unter TYPO3 13.4 mit Guzzle 7 und unter TYPO3 14.3 mit Guzzle 8.

### Öffentliche Ziele: Bestehender Code funktioniert weiter

Ein gewöhnlicher `RequestFactory`-Aufruf wird automatisch geschützt und darf nur
öffentliche Internetadressen erreichen. Die Ablehnung durch die Policy getrennt
abfangen: Die Exception implementiert das PSR-18-Interface
`ClientExceptionInterface`, ist aber keine Guzzle-Exception.

```php
use GuzzleHttp\Exception\GuzzleException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use RuntimeException;

try {
    $response = $this->requestFactory->request(
        'https://api.example.org/v1/status',
        'GET',
        ['timeout' => 10, 'connect_timeout' => 3, 'http_errors' => false],
    );
} catch (OutboundPolicyExceptionInterface $exception) {
    // Von der Policy abgelehnt, zum Beispiel "address_forbidden". Ein Hostname, den
    // der Guard nicht auflösen kann, kommt hier als "resolution_unverified" an.
    throw new RuntimeException('Request denied: ' . $exception->reasonCode(), 1765000021, $exception);
} catch (GuzzleException $exception) {
    // Verbindungsfehler, TLS-Fehler oder Timeout.
    throw new RuntimeException('The status API could not be reached.', 1765000022, $exception);
}
```

### Interne Systeme: Endpunktprofil und gebundener Client

Ein internes Ziel benötigt ein Endpunktprofil in der Projektkonfiguration, zum
Beispiel in `config/system/additional.php`:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    'resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]],
    'tls' => ['requireVerification' => true],
    'endpoints' => [
        'erp-orders' => [
            'origin' => 'https://erp.internal.example:8443',
            'allowedCidrs' => ['10.23.4.12/32'],
            'methods' => ['GET', 'POST'],
            'redirects' => 'none',
            'allowLoopback' => false,
            'purpose' => 'Bestellabgleich mit dem internen ERP',
            'owner' => 'ERP-Team',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
    ],
];
```

Dieses Beispiel weist das ganze Policy-Array zu. Eine spätere Zuweisung des
ganzen Arrays ersetzt es ohne Fehlermeldung. Enthält `additional.php` bereits
eine Policy, gehören die Einträge für `endpoints` und `resolver.staticHosts` in
dieses Array und nicht in ein zweites.

In der Service-Konfiguration einen PSR-18-Client an das Profil binden. Die
Profil-ID steht einmal in vertrauenswürdiger Konfiguration und wird nie aus
einer Anfrage übernommen:

```yaml
services:
  vendor.site_package.erp_client:
    class: Psr\Http\Client\ClientInterface
    factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
    arguments: ['erp-orders']

  Vendor\SitePackage\Service\ErpOrderService:
    arguments:
      $erpClient: '@vendor.site_package.erp_client'
```

Der Service sendet seine Anfragen anschließend mit
`$this->erpClient->sendRequest($request)`. Das Profil öffnet die interne Adresse
nicht für gewöhnliche `RequestFactory`-Aufrufe: Dieselbe URL ohne den gebundenen
Client wird mit `address_forbidden` abgelehnt.

### Nicht vertrauenswürdige URLs: Public Fetch

Für eine URL aus einer Benutzereingabe, aus der Redaktion oder aus einem Import
`Netresearch\HttpGuard\PublicFetchClientInterface` injizieren und `fetch()`
aufrufen. Public Fetch sendet nur GET- und HEAD-Anfragen, ohne Zugangsdaten,
Cookies oder eigene Header, und darf Redirects auf andere öffentliche Origins
folgen. Den unveränderten URL-String prüfen, bevor ein PSR-7-URI-Objekt erzeugt
wird; die [Rezepte](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst)
zeigen die vollständige Klasse.

## Dokumentation

Das [englische Handbuch](https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/)
und die [deutsche Übersetzung](https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/)
stehen auf docs.typo3.org. Englisch ist die Hauptsprache.

Beide Handbücher sind auch unter
[Documentation](Documentation/Localization.de_DE/Index.rst) und im Extension-ZIP
enthalten.

| Ziel | Kapitel |
| --- | --- |
| Die Extension installieren und unterstützte Versionen prüfen | [Installation](Documentation/Localization.de_DE/Installation/Index.rst), [Kompatibilität](Documentation/Localization.de_DE/Installation/Compatibility.rst) |
| Die Konzepte verstehen und eine Extension integrieren | [Entwicklerleitfaden](Documentation/Localization.de_DE/DeveloperGuide/Index.rst), [Rezepte](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst), [Tests](Documentation/Localization.de_DE/DeveloperGuide/Testing.rst), [Fehlersuche](Documentation/Localization.de_DE/DeveloperGuide/Troubleshooting.rst) |
| Einführen, sicher konfigurieren und auditieren | [Administrationsleitfaden](Documentation/Localization.de_DE/AdministratorGuide/Index.rst), [Einführung](Documentation/Localization.de_DE/AdministratorGuide/Setup.rst), [sichere Konfiguration](Documentation/Localization.de_DE/AdministratorGuide/SecureConfiguration.rst), [Auditing](Documentation/Localization.de_DE/AdministratorGuide/Auditing.rst), [Stolperfallen](Documentation/Localization.de_DE/AdministratorGuide/Pitfalls.rst), [Vorfallsbehandlung](Documentation/Localization.de_DE/AdministratorGuide/IncidentResponse.rst) |
| Eine Option oder ein Feld eines Endpunktprofils nachschlagen | [Policy-Konfiguration](Documentation/Localization.de_DE/Configuration/Index.rst), [Optionen](Documentation/Localization.de_DE/Configuration/Options.rst), [Endpunktprofile](Documentation/Localization.de_DE/Configuration/Endpoints.rst) |
| Einen Befehl, ein Ereignisfeld oder einen Ursachencode nachschlagen | [Befehle](Documentation/Localization.de_DE/Operations/Cli.rst), [Entscheidungsereignisse](Documentation/Localization.de_DE/Operations/DecisionEvents.rst), [Ursachencodes](Documentation/Localization.de_DE/Operations/Reasons.rst) |
| Die Client-APIs verwenden | [Client-APIs und Umgang mit Roh-URLs](Documentation/Localization.de_DE/Api/Index.rst) |
| Betreiben, die Policy ändern und zurückrollen | [Diagnose, Betrieb und Rollback](Documentation/Localization.de_DE/Operations/Index.rst) |
| Das Schutzmodell und seine Grenzen verstehen | [Schutzmodell und Grenzen](Documentation/Localization.de_DE/Security/Index.rst) |
| Eine kurze Antwort oder einen Begriff finden | [FAQ](Documentation/Localization.de_DE/Faq/Index.rst), [Glossar](Documentation/Localization.de_DE/Glossary/Index.rst) |
| An der Extension selbst arbeiten | [Entwicklung und Verifikation](Documentation/Localization.de_DE/Development/Index.rst), [Architekturentscheidungen](Documentation/Localization.de_DE/Adr/Index.rst) |

## Häufige Fragen

### Was ist SSRF?

Server-Side Request Forgery: Ein Angreifer bringt den Server dazu, eine Anfrage
an ein Ziel seiner Wahl zu senden, typischerweise an einen internen Dienst, an
`localhost` oder an eine Cloud-Metadatenadresse wie `169.254.169.254`. Typische
Einfallstore sind URL-Felder, Importe und Redirects.

### Muss ich bestehenden Code ändern?

Nicht für Anfragen an öffentliche Ziele über die `RequestFactory`. Im Modus
`enforce` werden Aufrufe interner Hosts, Redirects auf einen anderen Origin,
Proxys und nicht unterstützte Anfrageoptionen wie `stream`, `curl` oder `debug`
abgelehnt und erfordern eine Änderung.

### Wie erlaube ich eine Anfrage an ein internes System?

Ein Endpunktprofil mit dem Origin, den Methoden und einem engen Adressbereich
anlegen und einen daran gebundenen Client mit
`EndpointClientFactoryInterface::forEndpoint()` injizieren. Ein Profil öffnet
die interne Adresse nie für gewöhnliche Anfragen.

### Funktioniert die Extension hinter einem HTTP-Proxy?

Nein. Eine gesetzte TYPO3-Einstellung `HTTP.proxy`, eine Anfrageoption `proxy`
oder eine Proxyvariable in der Prozessumgebung (`HTTP_PROXY`, `HTTPS_PROXY`,
`ALL_PROXY` oder `NO_PROXY` in beliebiger Groß- und Kleinschreibung) führt zu
`proxy_unsupported`.

### Schützt die Extension jede ausgehende Verbindung von TYPO3?

Nein. Sie schützt den registrierten HTTP-Pfad von TYPO3. Siehe
[Grenzen](#grenzen).

### Kann ich testen, ohne etwas zu blockieren?

Ja. Im Modus `observe` bewertet der Guard Ziel und Optionen jeder Anfrage und
sendet die Anfrage trotzdem. Er protokolliert `would_deny` für eine Anfrage, die
`enforce` ablehnen würde, und `unverifiable` für einen Proxy, eine nicht
unterstützte Anfrageoption oder Laufzeitumgebung und einen Hostnamen, der sich
nicht auflösen lässt; in beiden Fällen schlägt die Anfrage im Modus `enforce`
fehl. Einen Redirect, den `enforce` ablehnen würde, protokolliert er als
`would_deny` mit `redirect_forbidden` und folgt ihm; Versionen bis 0.1.5 melden
in diesem Modus keine Redirects. Der Modus bietet weder Schutz noch eine Bindung
an geprüfte Adressen. Schritt 3 der
[Anleitung zur Einführung](Documentation/Localization.de_DE/AdministratorGuide/Setup.rst)
erklärt, wie die Ereignisse auszuwerten sind.

### Gibt es ein Backend-Modul oder ein Dashboard?

Nein. Entscheidungen werden als Logereignisse geschrieben; Statistiken
entstehen aus diesen Logs. Siehe
[Auditing](Documentation/Localization.de_DE/AdministratorGuide/Auditing.rst).

### Ist die Extension reif für den Produktivbetrieb?

HTTP Guard ist eine Alpha-Version zur Evaluierung. Weder eine menschliche
Sicherheitsprüfung noch ein repräsentativer Pilotbetrieb bei einem Betreiber ist
abgeschlossen. Siehe
[Sicherheit und Release-Status](#sicherheit-und-release-status).

Weitere Fragen beantwortet die
[FAQ des Handbuchs](Documentation/Localization.de_DE/Faq/Index.rst).

## Grenzen

- **Alpha-Status.** Jede veröffentlichte Version ist für die Evaluierung gedacht.
- **Nur der HTTP-Pfad von TYPO3.** Der Guard deckt den registrierten
  `RequestFactory`-Pfad, von der Factory erzeugte Clients, gebundene Clients und
  Public Fetch ab. Mit `new \GuzzleHttp\Client()` erzeugte Clients, direkte
  cURL- oder Socket-Aufrufe, SDKs von Drittanbietern mit eigenem HTTP-Stack und
  Anfragen im frühen Bootstrap erfasst er nicht. Übergibt eine Anfrage unter
  Guzzle 7 eine eigene Anfrageoption `handler`, ersetzt sie damit den
  Handler-Stack und ist ebenfalls nicht geschützt. Dasselbe gilt für Anfragen,
  nachdem Code das ganze Array `HTTP.handler` nach dem Start von TYPO3 ersetzt
  hat.
- **Nur HTTP und HTTPS.** Andere Protokolle wie FTP, SFTP, SSH, SMTP oder
  Datenbankverbindungen werden nicht geprüft.
- **Keine Proxyunterstützung.** Anfragen über einen HTTP-Proxy werden abgelehnt.
- **Keine Größen- oder Zeitgrenzen.** HTTP Guard begrenzt weder die Größe der
  Antwort noch die Gesamtdauer. `timeout` und `connect_timeout` setzen; der
  Standardwert `0` von TYPO3 für `HTTP.timeout` bedeutet: keine Begrenzung.
- **Eingeschränkte Redirects.** Gewöhnliche Anfragen folgen Redirects nur
  innerhalb desselben Schemas, Hosts und Ports. Gebundene Clients folgen nie
  Redirects. Mit Guzzle 7 gilt das in Versionen bis 0.1.5 nur für die
  Statuscodes 301, 302, 303, 307 und 308. Alle Unterschiede der
  veröffentlichten Versionen nennt das
  [Kapitel zur Sicherheit](Documentation/Localization.de_DE/Security/Index.rst).
- **Eigene DNS-Auflösung.** Hostnamen, die nur in `/etc/hosts` stehen oder eine
  Suchdomäne benötigen, werden nicht aufgelöst. Sie gehören in
  `resolver.staticHosts`.
- **Neue Verbindung je Anfrage.** Der kontrollierte Transport verwendet
  Verbindungen nicht wieder.
- **`observe` und `disabled` schützen nicht.** `http-guard:doctor` meldet diese
  Modi mit dem Exitcode 2.
- **Keine Statistikoberfläche.** Es gibt weder ein Backend-Modul noch ein
  Dashboard noch einen Metrik-Endpunkt; Zähler existieren nur im Speicher des
  PHP-Prozesses.
- **Unveränderliche Policy-Snapshots.** Nach einer Policyänderung die Caches neu
  aufbauen und langlebige Worker neu starten.

Die vollständige Liste steht unter
[Schutzmodell und Grenzen](Documentation/Localization.de_DE/Security/Index.rst).

## Voraussetzungen

Die Composer-Bereiche sind **TYPO3 `^13.4.12 || ^14.3`** und **PHP `^8.2`**.
Core 13.4.12 ist das erste 13.4-Release, dessen `RequestFactory::request()` das
von der geschützten Factory benötigte Argument `$context` annimmt.
Versionen bis 0.1.4 benötigen TYPO3 `^13.4.36 || ^14.3.8`, und ihre
Laufzeitprüfung lehnt ältere Core-Patch-Releases ab; siehe die
[Kompatibilitätsmatrix](Documentation/Localization.de_DE/Installation/Compatibility.rst).
PHP muss zusätzlich die Anforderungen des gewählten Core erfüllen. Kompatible
Updates innerhalb dieser Bereiche lassen sich ohne neue HTTP-Guard-Version
installieren und betreiben. Die Laufzeitprüfung kontrolliert die tatsächliche
API der Core-Elternklasse, die Middleware-Struktur und die cURL-Fähigkeiten; bei
inkompatiblen APIs oder nicht unterstützten Transportpfaden schlägt die Anfrage
fehl, bevor sie gesendet wird.

Der geschützte Transport unterstützt diese Dependency-Bereiche:

| Guzzle | Promises | PSR-7 |
|---|---|---|
| `^7.15.2` | `^2.5.1` | `^2.13.0` |
| `^8.2` | `^3.0.2` | `^3.1` |

Diese Untergrenzen stellen die benötigten Transport-APIs bereit. Jede Lease kann
nur ein natives Handle erzeugen, unabhängig von den privaten
Wiederholungszählern von Guzzle. Composer muss innerhalb der unterstützten
Hauptversionen einen vollständigen, kompatiblen Satz von Dependencies finden.
TYPO3 selbst erlaubt Guzzle 8 erst ab 13.4.35 und 14.3.7; mit älteren Releases
installiert Composer Guzzle 7.

Der [Prüfbericht](Documentation/Localization.de_DE/Development/Verification.rst)
trennt feste Testläufe mit Angabe des Quellstands von den aktuellen
Kompatibilitätsprüfungen. Frühere Testläufe des Sicherheitskerns umfassen PHP
8.2–8.5; das heißt nicht, dass jede künftige PHP-Version oder jede Kombination
aus Framework und PHP bereits getestet wurde. Die klassischen
Extension-Metadaten erlauben TYPO3 13.4.12–14.3.99 und PHP 8.2.0–8.99.99. Ihre
TYPO3-Obergrenze ist enger als die Caret-Bereiche von Composer. Die
zusammenhängende TER-Schreibweise kann die getrennte Untergrenze für Core 14
nicht ausdrücken; die Laufzeitprüfung lehnt Core 14.0–14.2 ab. Die
PHP-Anforderungen des Core und die Fähigkeitsprüfungen zur Laufzeit gelten
weiterhin.

Der aufgezeichnete Stand mit semantischen Versionsbereichen hat fünf vollständige
Unit- und Native-Läufe unter PHP 8.5.10 mit jeweils **201 Tests und 2.405
Assertions** bestanden; sie decken vier unterschiedliche Kombinationen von
SDK-Versionen ab, darunter beide unterstützten SDK-Untergrenzen. Der Prüfbericht
hält die tatsächlichen
Versionen, die Quell-Hashes und die getrennten Ergebnisse der Core-Prozesse
fest.

Der Host benötigt außerdem `ext-curl`, `curl_multi_exec`, eine unterstützte
libcurl und Zugriff auf kontrollierte DNS-Server oder konfigurierte statische
Hosteinträge. Proxyvariablen des Prozesses werden nicht unterstützt. Alle
Anforderungen an die Laufzeitumgebung nennen die
[Installationsvoraussetzungen](Documentation/Localization.de_DE/Installation/Index.rst).

## Sicherheit und Release-Status

Version 0.1.5 ist eine Alpha-Version zur Evaluierung. In der Alpha-Phase
erfordern Entwicklung und Merges unabhängige Agentenreviews, behobene Befunde
und erfolgreiche einschlägige Prüfungen. Eine zusätzliche menschliche Freigabe
oder ein Pilotbetrieb bei einem Betreiber ist dafür nicht erforderlich. Weder
eine menschliche Sicherheitsprüfung noch ein repräsentativer Pilotbetrieb ist
abgeschlossen; beide werden für die Bewertung eines Produktivbetriebs empfohlen.
Der [Abgleich der Prüfungen](Documentation/Localization.de_DE/Development/Reconciliation.rst)
nennt jeden eingefrorenen Prüfpunkt, die Korrekturen mit ihrem Quellstand und
die Grenzen externer Veröffentlichungen. Er trennt Infection-Läufe über den
gesamten Quellcode von gezielten Vertragstests: Ein erfolgreicher gezielter Lauf
belegt nicht, dass die Mutationsziele von 90 % insgesamt erreicht sind.

Der öffentliche Codecov-Bericht für den main-Commit `27a958a` ist vollständig:
**82,06 % Zeilenabdeckung**, mit 2.141 Treffern bei 2.609 gemessenen Zeilen in
63 Dateien. Eine Zweigabdeckung belegt dieser Bericht nicht. Das öffentliche
Scorecard-Ergebnis gilt nur für seinen eigenen Quellstand. Die Registrierung bei
OpenSSF Best Practices/Baseline steht noch aus: Die öffentlichen Suchen nach der
genauen Repository-URL und dem Projektnamen liefern keine Projekt-ID, und ein
angemeldeter Zugang zur Registrierung ist derzeit nicht verfügbar.
Projektmetadaten und belegte Antworten sind vorbereitet; eine erreichte
Badge-Stufe wird nicht angegeben.

Das [Release v0.1.1](https://github.com/lufox-digital/typo3_http_guard/releases/tag/v0.1.1)
stellt signierte Archive, ergänzende SBOMs und Prüfsummen bereit. Sein
[reiner Verifikationslauf](https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091)
hat die vorhandenen Signaturen und die Archivherkunft geprüft, ohne erneut zu
veröffentlichen. Prüfbefehle und Umfang beschreibt die
[Release-Herkunft](Documentation/Localization.de_DE/Development/ReleaseProvenance.rst);
dies ist keine Zertifizierung nach SLSA Level 3.

Der Guard deckt den dokumentierten registrierten TYPO3-Pfad und von der Factory
erzeugte Clients ab. Direkte cURL-Aufrufe, eigene Sockets, Anfragen im frühen
Bootstrap und unabhängige SDK-Clients benötigen eine eigene Integration. Die
optionale Migration von nr-vault ist im
[API-Kapitel](Documentation/Localization.de_DE/Api/Index.rst) mit einem
unveränderlichen Referenzpatch dokumentiert; die Extension schützt Vault nicht
automatisch. Policy-Snapshots sind unveränderlich; Änderungen erfordern deshalb
neu erzeugte Clients und einen Neustart langlebiger Worker.

Schwachstellen vertraulich über das
[Meldeformular von GitHub](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new)
melden.

## Mitwirken

[CONTRIBUTING.de.md](CONTRIBUTING.de.md) beschreibt die Entwicklungsumgebung,
lokale Hooks, Review und signierte Conventional Commits mit DCO-Sign-off.
Schwachstellen über den vertraulichen Meldeweg melden, den
[SECURITY.de.md](SECURITY.de.md) beschreibt.

## Entwicklung

Die Entwicklungswerkzeuge mit `composer install` installieren; sie liegen unter
`.Build/vendor/`. CaptainHook installiert einen Hook für Commit-Nachrichten,
einen Pre-Commit-Hook für Secrets und Qualität der vorgemerkten Änderungen und
einen Pre-Push-Hook, der die Unit-Tests ausführt. `composer check:harness`,
`composer check:secrets` und `composer check:local` führen die entsprechenden
Repository-Prüfungen aus. Maßgeblich für Merges bleibt die CI.

Die folgenden Zahlen sind die Aufzeichnung vom 10. Oktober 2026 (Commit
`45273b9`); spätere Änderungen haben Tests ergänzt. Die integrierte
Offline-Unit-Suite lief unter PHP 8.5.11 mit **1.535 Tests und 7.199
Assertions** fehlerfrei durch, sowohl mit Core 13/Guzzle 7 als auch mit
Core 14/Guzzle 8. Die Analyse auf Level 10 für den Kern, Core 13 und Core 14,
die Architekturprüfung und Rector meldeten keine Befunde. Der aufgezeichnete
Dry-Run der Stilprüfung schlug in **196 Dateien** aus den getrennten Bereichen
Extension/Tests/Werkzeuge und eingebetteter Kern keine Änderungen vor. Diese
lokalen Ergebnisse gelten nur für ihren Quellstand und sind von den
abschließenden Remote-Prüfungen getrennt.
Der vollständige lokale Qualitätslauf und die 118 Tool-Kontrollen liefen mit 850
unveränderten Arbeitsdateien und 21.601 unveränderten installierten
Dependency-Dateien erfolgreich durch. Dieser eingefrorene Stand liegt vor den
generierten Berichten und Handbüchern sowie vor den Korrekturen der
Prüfsummenkontrolle und der Baseline; für diese späteren Korrekturen gibt es
eigene aktuelle Prüfbelege.

Der abgeschlossene native Lauf über den gesamten Quellcode erreichte die
unveränderten Ziele von 90 %/90 %: **90,43 % MSI und 91,54 % Covered MSI** über
3.794 Mutanten, ohne übersprungene oder ignorierte Mutanten. Alle 263 gemessenen
Eingaben und 21.601 installierten Dependency-Dateien bleiben unverändert;
3.424 Mutanten werden durch Tests erkannt. Frühere Werte gelten nur für ihren
damaligen Quellumfang. Die benannte GitHub-Policy-Referenz liegt bei
**0,604912 ms p95** (Grenze: 2 ms) auf ihrem getrennt aufgezeichneten Quell- und
Laufzeitstand.
Der Bericht je ID enthält alle 940 ursprünglichen IDs und die historischen
Ergebnisse. Siehe den
[Abgleich der Prüfungen](Documentation/Localization.de_DE/Development/Reconciliation.rst).

Der TYPO3-Adapter liegt unter `Classes/`, sein eingebetteter Sicherheitskern
unter `Classes/HttpGuard/`. Beide Namespaces gehören zu dieser einen Extension.
Unit-Tests, kontrollierte Wire-Fixtures und Reproduktionsläufe beschreibt das
Kapitel [Entwicklung und Tests](Documentation/Localization.de_DE/Development/Index.rst).

Das Handbuch enthält die
[aktuelle Verifikation](Documentation/Localization.de_DE/Development/Verification.rst)
und die
[ursprünglichen Anforderungs-IDs](Documentation/Localization.de_DE/Development/Requirements.rst).
Gepflegte Zusammenfassungen mit Angabe des Quellstands liegen unter
`Build/Reports/Assessment/`; das Handbuch verlinkt unveränderliche historische
Spezifikationen und Ausführungsprotokolle.

[GitHub-Issues](https://github.com/lufox-digital/typo3_http_guard/issues) für
Fehler und Funktionswünsche verwenden. Änderungen an unterstützten Versionen,
Transportoptionen oder Policy-Berechtigungen erfordern ein Review des
betroffenen Quellcodes und Testnachweise.

## Mitwirkende

Gepflegt von der [Lufox Digital GmbH](https://www.lufox.de/).
Die [GitHub-Contributors](https://github.com/lufox-digital/typo3_http_guard/graphs/contributors)
zeigen die tatsächlichen Beiträge zum Projekt. Mitwirkung und Review beschreibt
[CONTRIBUTING.de.md](CONTRIBUTING.de.md).

## Lizenz

Die Extension steht unter [GPL-2.0-or-later](LICENSE.txt). Der eingebettete
Sicherheitskern behält seine [MIT-Lizenz](LICENSE-HttpGuard.txt) und seine
Copyright-Hinweise. Die Lizenzzuordnung des Pakets steht in
[LICENSES.md](LICENSES.md) (englisch).

Das Lufox-Icon unter Resources/Public/Icons/Extension.svg wird unter der Lizenz
der Extension, GPL-2.0-or-later, verbreitet. Lufox und sein Logo sind Marken der
Lufox Digital GmbH; die Lizenz gewährt keine Markenrechte.

Copyright (c) 2026 [Lufox Digital GmbH](https://www.lufox.de/).
