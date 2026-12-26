<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/lufox_horizontal_blau-weiss.svg">
  <img src=".github/assets/lufox_horizontal_schwarz-blau.svg" alt="Lufox" height="32">
</picture>

# HTTP Guard für TYPO3

[![CI](https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml)
[![Codecov](https://codecov.io/gh/lufox-digital/typo3_http_guard/graph/badge.svg)](https://app.codecov.io/gh/lufox-digital/typo3_http_guard)
[![OpenSSF Scorecard](https://api.securityscorecards.dev/projects/github.com/lufox-digital/typo3_http_guard/badge)](https://securityscorecards.dev/viewer/?uri=github.com/lufox-digital/typo3_http_guard)
[![PHP ^8.2](https://img.shields.io/badge/PHP-%5E8.2-2563EB?style=flat&logo=php&logoColor=white)](Documentation/Localization.de_DE/Installation/Compatibility.rst)
[![TYPO3 13 | 14](https://img.shields.io/badge/TYPO3-13%20%7C%2014-2563EB?style=flat&logo=typo3&logoColor=white)](Documentation/Localization.de_DE/Installation/Compatibility.rst)
[![TER version](https://typo3-badges.dev/badge/lf_http_guard/version/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![TER stability](https://typo3-badges.dev/badge/lf_http_guard/stability/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![TER downloads](https://typo3-badges.dev/badge/lf_http_guard/downloads/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![Composer package](https://typo3-badges.dev/badge/lf_http_guard/composer/shields.svg)](https://packagist.org/packages/lufox/lf-http-guard)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-2563EB?style=flat)](LICENSE.txt)

HTTP Guard ist eine TYPO3-Extension der [Lufox Digital
GmbH](https://www.lufox.de/), die den HTTP-Client von TYPO3 vor Server-Side
Request Forgery (SSRF) schützt.

[English](README.md) · **Deutsch**

Die Extension (Schlüssel `lf_http_guard`, Composer-Paket
`lufox/lf-http-guard`) prüft die Anfragen, die die `RequestFactory` von
TYPO3 über den Handler-Stack von TYPO3 sendet, einschließlich der DNS-Ergebnisse
und Redirects, und lehnt Verbindungen zu privaten Adressen, Loopback-Adressen,
Cloud-Metadatenadressen und anderen nicht öffentlichen Adressen ab, bevor sie
aufgebaut werden. Bestehende Aufrufe sind geschützt, ohne dass Code oder
Konfiguration zu ändern sind. Mit Guzzle 7 wird eine Anfrage mit eigener Option
`handler` nicht geprüft; siehe [Grenzen](#grenzen).

Für FTP, FTPS, SFTP, SSH und Sockets bietet HTTP Guard Clients, die an ein
konfiguriertes [Verbindungsprofil](#ftp-ssh-und-sockets-verbindungsprofil)
gebunden sind.

**Interaktiver Policy-Explorer:**
[Deutsch](https://lufox-digital.github.io/typo3_http_guard/?lang=de) ·
[English](https://lufox-digital.github.io/typo3_http_guard/?lang=en).
URL- und IP-Klassifizierungen, begrenzte Endpunktfreigaben und Sperrregeln
lassen sich im Browser erkunden. Der Simulator verwendet den versionierten
Adresskorpus der Extension und kontaktiert eingegebene Ziele nie. Siehe die
[Entwicklung des Explorers](Website/README.md) (englisch).

## Inhalt

- [Wie schütze ich TYPO3 vor SSRF?](#wie-schütze-ich-typo3-vor-ssrf)
- [Eckdaten](#eckdaten)
- [Schnellstart](#schnellstart)
- [Schaltzentrale](#schaltzentrale)
- [Beispiel für Entwicklerinnen und Entwickler](#beispiel-für-entwicklerinnen-und-entwickler)
- [Dokumentation](#dokumentation)
- [Grenzen](#grenzen)
- [Voraussetzungen](#voraussetzungen)
- [Sicherheit und Release-Status](#sicherheit-und-release-status)
- [Mitwirken](#mitwirken)
- [Entwicklung](#entwicklung)
- [Mitwirkende](#mitwirkende)
- [Lizenz](#lizenz)

## Wie schütze ich TYPO3 vor SSRF?

Server-Side Request Forgery (SSRF) ist ein Angriff, bei dem jemand einen Server
dazu bringt, eine Anfrage an ein Ziel nach Wahl des Angreifers zu senden,
typischerweise an einen internen Dienst, an `localhost` oder an eine
Cloud-Metadatenadresse wie `169.254.169.254`. Typische Einfallstore sind
URL-Felder, Importe und Redirects.

Drei Maßnahmen zusammen sichern ausgehende HTTP-Anfragen (Requests) von TYPO3
ab:

1. **Das Ziel jeder Anfrage prüfen.** HTTP Guard übernimmt das für Anfragen über
   die `RequestFactory` von TYPO3.
2. **Die Hostnamen begrenzen, wo die Ziele bekannt sind**, zum Beispiel für
   Webhooks, mit der TYPO3-Einstellung `HTTP.allowed_hosts`.
3. **Ausgehende Verbindungen im Netzwerk filtern.** Nur eine Firewall oder ein
   Egress-Filter erfasst auch Code, der den HTTP-Client von TYPO3 nicht
   verwendet.

Die [FAQ des Handbuchs](Documentation/Localization.de_DE/Faq/Index.rst) vergleicht
die drei und beantwortet weitere Fragen, zum Beispiel zu Proxys, zum Testen und
zum Produktivbetrieb. Das
[Kapitel zur Sicherheit](Documentation/Localization.de_DE/Security/Index.rst)
nennt die Angriffe, die HTTP Guard verhindert, und beschreibt den Ablauf der
Prüfung.

## Eckdaten

| Thema | Angabe |
| --- | --- |
| Zweck | Egress-Kontrolle und SSRF-Schutz für ausgehende HTTP- und HTTPS-Anfragen einer TYPO3-Installation; gebundene Clients für FTP, SSH, TCP und TLS |
| Extension-Schlüssel und Paket | `lf_http_guard`, Composer-Paket `lufox/lf-http-guard` |
| Früherer Name | `nr_http_guard`, Composer-Paket `netresearch/nr-http-guard`, für die Releases der Reihen 0.1 und 0.2; siehe [Umstieg](Documentation/Localization.de_DE/Installation/Renaming.rst) |
| Release-Status | Version 0.2.0, eine Alpha-Version zur Evaluierung. Diese Seite beschreibt den aktuellen Stand des Repositorys; [was bis 0.2.0 anders ist](Documentation/Localization.de_DE/Security/Index.rst#security-versions), steht im Handbuch |
| Unterstützte Versionen | TYPO3 13.4 LTS und 14.3 LTS, PHP 8.2 oder neuer, Guzzle 7 und 8; siehe [Voraussetzungen](#voraussetzungen) |
| Geschützte Pfade | Die `RequestFactory` von TYPO3 nach der Registrierung, gebundene PSR-18-Clients, Public Fetch und die Clients der Verbindungsprofile |
| Modi | `enforce` (Standard, blockiert), `observe` (meldet, sendet abgelehnte Anfragen trotzdem) und `disabled` |
| Konfiguration | `$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`; für öffentliche Anfragen optional, für interne Endpunkte und für Verbindungen außerhalb von HTTP erforderlich |
| Öffentliche PHP-API | `EndpointClientFactoryInterface`, `PublicFetchClientInterface`, `ConnectionClientFactoryInterface` und `OutboundPolicyExceptionInterface` im Namespace `Lufox\HttpGuard`; für Roh-URLs `TargetNormalizer::assertRawUri()`. Der Code kennzeichnet jeden öffentlichen Typ mit `@api`; [das Handbuch listet sie auf](Documentation/Localization.de_DE/Api/Index.rst) |
| Kommandozeile | `http-guard:doctor`, `http-guard:config-check`, `http-guard:policy-check`, `http-guard:connection-check`, `http-guard:legacy-report`, `http-guard:statistics-prune` |
| Backend-Modul | System > HTTP Guard, für Administratoren; es zeichnet erst auf, wenn das eingeschaltet wurde, siehe [Schaltzentrale](#schaltzentrale) |
| Entscheidungsprotokoll | Logging-Framework von TYPO3, Komponente `Lufox.HttpGuard`, mit stabilen Ursachencodes |
| Nicht unterstützt | HTTP-Proxys, der PHP-Stream-Handler und HTTP/3 |
| Lizenz | GPL-2.0-or-later; der eingebettete Sicherheitskern steht unter der MIT-Lizenz |

## Schnellstart

> [!WARNING]
> Der Schutz beginnt im Modus `enforce`, sobald die Extension aktiv ist.
> Bestehende Integrationen, die interne Hosts aufrufen, Redirects auf einen
> anderen Origin folgen, einen HTTP-Proxy benötigen oder nicht unterstützte
> Anfrageoptionen verwenden, funktionieren dann nicht mehr: Der Guard lehnt ihre
> Anfragen ab. Zuerst auf einem Staging-System installieren; die
> [Anleitung zur Einführung](Documentation/Localization.de_DE/AdministratorGuide/Setup.rst)
> beschreibt eine Beobachtungsphase.

### Composer-Projekte

Die Extension von
[Packagist](https://packagist.org/packages/lufox/lf-http-guard)
installieren:

```bash
composer require lufox/lf-http-guard:^0.3
```

Composer registriert die Extension automatisch. Eine Installation von
`nr_http_guard`, so der frühere Name der Reihen 0.1 und 0.2, erhält kein Update
auf den neuen Namen: [Umstieg von nr_http_guard auf
lf_http_guard](Documentation/Localization.de_DE/Installation/Renaming.rst).

### Klassisches TYPO3

In TYPO3 ab 13.4.34 oder 14.3.6 `lf_http_guard` aus dem
[TYPO3 Extension Repository](https://extensions.typo3.org/extension/lf_http_guard)
installieren, im Extension Manager aktivieren und die System- und
Dependency-Injection-Caches neu aufbauen. Ältere TYPO3-Pakete enthalten eine
Guzzle-Version, die HTTP Guard nicht unterstützt.

Für eine manuelle Installation aus den
[GitHub-Releases](https://github.com/lufox-digital/typo3_http_guard/releases)
das Quellarchiv entpacken und den Inhalt seines Ordners `lf-http-guard/` nach
`typo3conf/ext/lf_http_guard/` kopieren, dann die Extension aktivieren und die
Caches neu aufbauen. Die `composer.json` der Extension beibehalten: TYPO3
braucht sie auch im klassischen Modus. Eine separate Bibliothek ist nicht nötig.

### Installation prüfen

In einem Composer-Projekt die Tabelle der [Schaltzentrale](#schaltzentrale)
anlegen, die Caches neu aufbauen und die Diagnose ausführen. Eine klassische
Installation verwendet `php typo3/sysext/core/bin/typo3` statt
`vendor/bin/typo3`:

```bash
vendor/bin/typo3 extension:setup
vendor/bin/typo3 cache:flush
vendor/bin/typo3 http-guard:config-check
vendor/bin/typo3 http-guard:doctor
```

`doctor` endet mit dem Exitcode 0 und meldet `"protected":true`, wenn der
unterstützte geschützte Modus aktiv ist. Der Exitcode 2 kennzeichnet einen
ausdrücklich ungeschützten Modus, der Exitcode 3 eine ungültige Konfiguration,
einen konfigurierten Proxy, eine nicht unterstützte Fähigkeit oder eine
HTTP-Einstellung von TYPO3, mit der jede Anfrage scheitert.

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

Keiner dieser Befehle sendet eine Anfrage an ein Ziel. Wie der Guard echte
Anfragen behandelt, zeigt das
[Skript mit zwei Anfragen](Documentation/Localization.de_DE/Installation/Index.rst#installation-check-request)
aus der Installationsanleitung.

## Schaltzentrale

Das Backend-Modul **HTTP Guard** (System > HTTP Guard) zeigt Administratoren,
welche ausgehenden Anfragen gegen die Policy verstießen und warum, welche
Extension sie gesendet hat, wohin sie gingen und was zu tun ist. Es umfasst
HTTP-Anfragen und die Verbindungen der Verbindungsprofile. Seine Listen nennen
die Zahlen je Extension, Ziel und Profil, bei Extensions und Zielen mit einer
Einstufung des Risikos und deren Gründen, und lassen sich als CSV exportieren.
Versionen bis 0.2.0 enthalten das Modul nicht.

- **Standardmäßig ausgeschaltet.** Das Modul zeichnet nichts auf, bis ein
  Administrator die Extension-Einstellung `statisticsEnabled` einschaltet.
- **Zähler, keine Anfragen.** Es speichert Stundensummen ohne URL, Pfad, Header
  oder Body. In der Standardkonfiguration speichert es auch kein Ziel; das
  Handbuch nennt drei Wege, Ziele aufzuzeichnen.
- **Hinweise, keine Urteile.** Die aufrufende Extension wird aus dem
  Aufrufstapel abgeleitet, das ist eine Heuristik. Eine Einstufung sagt, was
  zuerst zu prüfen ist.
- **Nur was den Guard passiert.** Code, der die geschützten Clients umgeht,
  hinterlässt keine Entscheidung; ungeschützte Verbindungen kann das Modul
  deshalb nicht zeigen.

Einrichtung, Ansichten, Einstufungen, gespeicherte Daten und Grenzen
beschreibt das [Kapitel zur
Schaltzentrale](Documentation/Localization.de_DE/ControlCenter/Index.rst).

## Beispiel für Entwicklerinnen und Entwickler

Der [Entwicklerleitfaden](Documentation/Localization.de_DE/DeveloperGuide/Index.rst)
und seine [Rezepte](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst)
erklären diese Beispiele ausführlich. Sie wurden zuletzt am 26. Dezember 2026
mit dem Code des Commits `032554d` ausgeführt, mit TYPO3 13.4 und Guzzle 7 und
mit TYPO3 14.3 und Guzzle 8.

### Öffentliche Ziele: Bestehender Code funktioniert weiter

Ein gewöhnlicher `RequestFactory`-Aufruf wird automatisch geschützt und darf nur
öffentliche Internetadressen erreichen. Code, der die Exceptions von Guzzle
abfängt, behandelt eine Ablehnung wie einen Server, der nicht erreichbar ist.
Soll er sie anders behandeln, zuerst die Ablehnung abfangen.

```php
use GuzzleHttp\Exception\GuzzleException;
use Lufox\HttpGuard\OutboundPolicyExceptionInterface;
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
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']['endpoints']['erp-orders'] = [
    'origin' => 'https://erp.internal.example:8443',
    'allowedCidrs' => ['10.23.4.12/32'],
    'methods' => ['GET', 'POST'],
    'purpose' => 'Bestellabgleich mit dem internen ERP',
    'owner' => 'ERP-Team',
];
```

Das [Kapitel zur Konfiguration](Documentation/Localization.de_DE/Configuration/Index.rst)
zeigt eine vollständige Policy mit statischem Hosteintrag, verpflichtender
TLS-Prüfung und Reviewdatum.

In der `Configuration/Services.yaml` der eigenen Extension einen PSR-18-Client
an das Profil binden. Die Profil-ID steht einmal in vertrauenswürdiger
Konfiguration und wird nie aus einer Anfrage übernommen:

```yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true

  vendor.site_package.erp_client:
    class: Psr\Http\Client\ClientInterface
    # Erst bei der ersten Anfrage binden: Ein fehlendes oder abgelaufenes Profil scheitert dann im try-Block des Services.
    lazy: Psr\Http\Client\ClientInterface
    factory: ['@Lufox\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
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
`Lufox\HttpGuard\PublicFetchClientInterface` injizieren und `fetch()`
aufrufen. Public Fetch sendet nur GET- und HEAD-Anfragen, ohne Zugangsdaten,
Cookies oder eigene Header, und darf Redirects auf andere öffentliche Origins
folgen. Standardmäßig endet ein Abruf bei 10 MiB oder nach 30 Sekunden. Ein
Fragment vom URL-String entfernen und den Rest prüfen, bevor ein
PSR-7-URI-Objekt erzeugt wird; die
[Rezepte](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst)
zeigen die vollständige Klasse.

### FTP, SSH und Sockets: Verbindungsprofil

Eine Verbindung, die kein HTTP spricht, ist nur geschützt, wenn Code sie für ein
konfiguriertes Verbindungsprofil bezieht. Es nennt Schema, Host, Port und die
erlaubten Netze. Ohne ein solches Profil ändert sich nichts.
`Lufox\HttpGuard\ConnectionClientFactoryInterface` injizieren:

- `fileTransfer()` liefert einen Client für Dateien über `ftp`, `ftpes`
  (explizites TLS) und `ftps` (implizites TLS). Er prüft Pfade, verwendet nur den
  passiven Modus und öffnet die Datenverbindung zur Adresse der
  Steuerverbindung.
- `openSocket()` liefert einen verbundenen Stream für `tcp` oder `tls`.
- `openSshSocket()` liefert einen für `ssh` oder `sftp`, sobald der
  Host-Schlüssel, den die SSH-Bibliothek meldet, zu den im Profil hinterlegten
  Schlüsseln gehört.
  Eine Bibliothek wie phpseclib 3 führt auf diesem Stream SFTP und Befehle über
  SSH aus; HTTP Guard enthält keine SSH-Implementierung.

`http-guard:connection-check` listet die Profile auf und bewertet eines, ohne
eine Verbindung zu öffnen. Das Kapitel
[Weitere ausgehende Verbindungen](Documentation/Localization.de_DE/Connections/Index.rst)
enthält die Konfiguration, vollständige Klassen und die Grenzen.

## Dokumentation

Das [englische Handbuch](https://docs.typo3.org/p/lufox/lf-http-guard/main/en-us/)
und die [deutsche Übersetzung](https://docs.typo3.org/p/lufox/lf-http-guard/main/de-de/)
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
| Sehen, welche Extension welches Ziel kontaktiert | [Schaltzentrale](Documentation/Localization.de_DE/ControlCenter/Index.rst), [Ansichten](Documentation/Localization.de_DE/ControlCenter/Views.rst), [Einstufung](Documentation/Localization.de_DE/ControlCenter/Levels.rst), [aufgezeichnete Daten und Einstellungen](Documentation/Localization.de_DE/ControlCenter/Statistics.rst) |
| Ein Interface oder eine Anfrageoption nachschlagen | [Client-API](Documentation/Localization.de_DE/Api/Index.rst) |
| Über FTP, FTPS, SFTP, SSH, TCP oder TLS verbinden | [Weitere ausgehende Verbindungen](Documentation/Localization.de_DE/Connections/Index.rst), [Verbindungsprofile](Documentation/Localization.de_DE/Connections/Configuration.rst), [Verwendung](Documentation/Localization.de_DE/Connections/Usage.rst), [SFTP und SSH](Documentation/Localization.de_DE/Connections/Ssh.rst), [Betrieb](Documentation/Localization.de_DE/Connections/Operations.rst) |
| Wissen, was geschützt ist und was nicht | [Sicherheit](Documentation/Localization.de_DE/Security/Index.rst) |
| Eine kurze Antwort oder einen Begriff finden | [FAQ](Documentation/Localization.de_DE/Faq/Index.rst), [Glossar](Documentation/Localization.de_DE/Glossary/Index.rst) |
| An der Extension selbst arbeiten | [Entwicklung und Tests](Documentation/Localization.de_DE/Development/Index.rst), [Architekturentscheidungen](Documentation/Localization.de_DE/Adr/Index.rst) |

## Grenzen

- **Alpha-Status.** Jede veröffentlichte Version ist für die Evaluierung gedacht.
- **Nur der HTTP-Pfad von TYPO3.** Der Guard deckt den registrierten
  `RequestFactory`-Pfad, den HTTP-Client im Container von TYPO3, von der Factory
  erzeugte Clients, gebundene Clients und Public Fetch ab. Während TYPO3 startet,
  lehnt der Modus `enforce` die Anfragen der ersten beiden ab, und die anderen
  Modi senden sie. Mit `new \GuzzleHttp\Client()` erzeugte Clients, andere
  Clients, die Code während des Starts erzeugt, direkte cURL- oder Socket-Aufrufe
  und SDKs von Drittanbietern mit eigenem HTTP-Stack erfasst er nicht; ein
  [Rezept](Documentation/Localization.de_DE/DeveloperGuide/HowTo.rst#developer-howto-migrate)
  beschreibt die Umstellung eines eigenen Guzzle-Clients. Übergibt eine Anfrage
  mit Guzzle 7 eine eigene Anfrageoption `handler`, ersetzt sie damit den
  Handler-Stack und ist ebenfalls nicht geschützt.
- **Eine ersetzte Handler-Liste.** Hat Code nach dem Start von TYPO3 das ganze
  Array `HTTP.handler` ersetzt, lehnen die `RequestFactory` und der HTTP-Client
  des Containers ihre Anfragen im Modus `enforce` ab. Ein Client, den Code danach
  mit der `GuzzleClientFactory` von TYPO3 erzeugt, sendet ohne den Guard. In
  Versionen bis 0.1.5 sendet auch die `RequestFactory` ohne ihn.
- **Andere Protokolle nur über Verbindungsprofile.** FTP-, SSH- und
  Socket-Verbindungen, die Code selbst öffnet, werden nicht geprüft, und für
  SMTP, LDAP, Datenbanken oder Redis gibt es keinen Client.
- **Keine Proxyunterstützung.** Anfragen über einen HTTP-Proxy werden abgelehnt.
- **Größen- und Zeitgrenzen nur bei Public Fetch.** Bei allen anderen
  HTTP-Anfragen begrenzt HTTP Guard weder die Größe der Antwort noch die
  Gesamtdauer. `timeout` und `connect_timeout` setzen; der Standardwert `0` von
  TYPO3 für `HTTP.timeout` bedeutet: keine Begrenzung.
- **Eingeschränkte Redirects.** Gewöhnliche Anfragen folgen Redirects nur
  innerhalb desselben Schemas, Hosts und Ports. Gebundene Clients folgen nie
  Redirects. Versionen bis 0.1.5 setzen die Grenze für gewöhnliche Anfragen mit
  Guzzle 7 nur bei den Statuscodes 301, 302, 303, 307 und 308 durch; jeder
  anderen 3xx-Antwort mit `Location` folgen sie auch zu einem anderen Origin.
  Alle Unterschiede der veröffentlichten Versionen nennt das
  [Kapitel zur Sicherheit](Documentation/Localization.de_DE/Security/Index.rst).
- **Eigene DNS-Auflösung.** Hostnamen, die nur in `/etc/hosts` stehen oder eine
  Suchdomäne benötigen, werden nicht aufgelöst. Sie gehören in
  `resolver.staticHosts`.
- **Neue Verbindung je Anfrage.** Der kontrollierte Transport verwendet
  Verbindungen nicht wieder.
- **`observe` und `disabled` schützen nicht.** `http-guard:doctor` meldet diese
  Modi mit dem Exitcode 2.
- **Kein Metrik-Endpunkt und kein Dashboard-Widget.** Die Zahlen der
  [Schaltzentrale](#schaltzentrale) stehen nur in ihrem Modul und ihren Exporten.
  Ein Monitoringsystem muss das Entscheidungsprotokoll auswerten.
- **Ein laufender Prozess behält seine Policy.** Nach einer Policyänderung die
  Caches neu aufbauen und langlebige Worker neu starten.

Die vollständige Liste steht im
[Kapitel zur Sicherheit](Documentation/Localization.de_DE/Security/Index.rst).

## Voraussetzungen

| Komponente | Version |
| --- | --- |
| TYPO3 | 13.4 ab 13.4.12 oder 14 ab 14.3.0; ohne Composer ab 13.4.34 oder 14.3.6 |
| PHP | 8.2 oder neuer; die eingesetzte TYPO3-Version kann mehr verlangen |
| Guzzle | 7 ab 7.15.2 oder 8 ab 8.5.5; ohne Composer liefert TYPO3 es mit, 8 ab 8.2.0 |
| PHP-Extension `curl` | mit `curl_multi_exec` und libcurl 7.59.0 oder neuer; für Dateiübertragungen 7.60.0 mit FTP-Unterstützung, für `ftpes` 7.79.0 |
| PHP-Extension `openssl` | nur für `tls`-Sockets |
| DNS | Server, die die PHP-Prozesse erreichen, oder statische Hosteinträge in der Policy |
| HTTP-Proxy | nicht unterstützt; keine Proxyvariablen in der Umgebung von PHP |

Versionen bis 0.1.4 benötigen mindestens TYPO3 13.4.36 oder 14.3.8. Die genauen
Versionsbereiche, die Prüfungen zur Laufzeit und die getesteten Kombinationen
nennt die
[Kompatibilitätsmatrix](Documentation/Localization.de_DE/Installation/Compatibility.rst).

## Sicherheit und Release-Status

Version 0.2.0 ist eine Alpha-Version zur Evaluierung. Weder eine menschliche
Sicherheitsprüfung noch ein Pilotbetrieb bei einem Betreiber ist abgeschlossen;
beide werden vor einem Produktivbetrieb empfohlen. Wie Änderungen in der
Alpha-Phase geprüft werden, beschreibt [SECURITY.de.md](SECURITY.de.md).

Test- und Releasenachweise:
[Entwicklung und Tests](Documentation/Localization.de_DE/Development/Index.rst). Die
Seite
[Release-Herkunft](Documentation/Localization.de_DE/Development/ReleaseProvenance.rst)
nennt die Befehle, mit denen sich die Signaturen, Attestationen, SBOMs und Prüfsummen eines
Releases prüfen lassen.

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

Der TYPO3-Adapter liegt unter `Classes/`, sein eingebetteter Sicherheitskern
unter `Classes/HttpGuard/`. Beide Namespaces gehören zu dieser einen Extension.
Das Kapitel
[Entwicklung und Tests](Documentation/Localization.de_DE/Development/Index.rst)
beschreibt die Testsuiten, die Architektur und die aufgezeichneten Ergebnisse.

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

Die Extension steht unter [GPL-2.0-or-later](LICENSE.txt), ihr eingebetteter
Sicherheitskern unter der [MIT-Lizenz](LICENSE-HttpGuard.txt);
[LICENSES.md](LICENSES.md) (englisch) ordnet die Lizenzen den Dateien zu.

Das Lufox-Icon unter Resources/Public/Icons/Extension.svg wird unter der Lizenz
der Extension, GPL-2.0-or-later, verbreitet. Lufox und sein Logo sind Marken der
Lufox Digital GmbH; die Lizenz gewährt keine Markenrechte.

Copyright (c) 2026 [Lufox Digital GmbH](https://www.lufox.de/)
