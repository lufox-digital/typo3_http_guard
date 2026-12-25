# Mitwirken

[English](CONTRIBUTING.md) · **Deutsch**

Diese Übersetzung dient dem Verständnis. Bei Abweichungen gilt die
[englische Fassung](CONTRIBUTING.md).

HTTP Guard ist eine TYPO3-Extension mit einem eingebetteten Sicherheitskern.

## Wo anfangen

| Ziel | Einstieg |
| --- | --- |
| HTTP Guard in einem Projekt oder einer Extension verwenden | [Entwicklerleitfaden](Documentation/Localization.de_DE/DeveloperGuide/Index.rst) |
| HTTP Guard einführen und betreiben | [Administrationsleitfaden](Documentation/Localization.de_DE/AdministratorGuide/Index.rst) |
| Die Extension selbst ändern | Dieses Dokument und das Kapitel [Entwicklung](Documentation/Localization.de_DE/Development/Index.rst) |
| Eine Schwachstelle melden | [SECURITY.de.md](SECURITY.de.md), ausschließlich über den vertraulichen Meldeweg |

## Commits und Review

Für Änderungen einen isolierten Branch und einen Pull Request verwenden.
Review-Befunde beheben, das unabhängige Review wiederholen und erst mergen, wenn
alle zutreffenden geschützten Prüfungen erfolgreich durchgelaufen sind. Für
Alpha-Arbeiten ist keine zusätzliche menschliche Abnahme nötig. Ein Agentenreview
wird als Agentenreview festgehalten; es ist nie ein Nachweis für eine
menschliche Sicherheitsprüfung oder einen durchgeführten Pilotbetrieb.

Conventional Commits und kryptografisch signierte Commits verwenden. Einen
passenden Trailer `Signed-off-by:` gemäß dem
[Developer Certificate of Origin](https://developercertificate.org/) anfügen,
zum Beispiel mit `git commit -S -s`. Das Problem, das resultierende Verhalten,
aussagekräftige Prüfungen und verbleibende Einschränkungen beschreiben.
Aufgezeichnete Originale und historische Berichte unverändert lassen.

Eine Änderung, die beim Einsatz der Extension bemerkbar ist, braucht im selben
Pull Request einen Eintrag in drei Dateien: `CHANGELOG.md`,
`Documentation/Changelog.rst` und
`Documentation/Localization.de_DE/Changelog.rst`. Er gehört unter
„Unveröffentlicht“ (englisch „Unreleased“), in `CHANGELOG.md` ans Ende der
passenden Liste. Änderungen am Build, an den Tests und an der Website bekommen
keinen Eintrag. Die drei Dateien nennen dieselben Releases mit denselben Daten;
ein Build-Test vergleicht sie.

Es gilt der [Verhaltenskodex von Lufox](https://github.com/lufox-digital/.github/blob/main/CODE_OF_CONDUCT.md).
Für Fehler und Funktionswünsche
[GitHub-Issues](https://github.com/lufox-digital/typo3_http_guard/issues)
verwenden. Schwachstellen vertraulich über [SECURITY.de.md](SECURITY.de.md)
melden. Die Zuständigkeiten regelt [CODEOWNERS](.github/CODEOWNERS); der derzeit
verifizierte Maintainer ist [@CybotTM](https://github.com/CybotTM).
KI-Mitwirkende lesen außerdem [AGENTS.md](AGENTS.md) und die jeweils geltenden
bereichsbezogenen Anweisungen.

## Entwicklungsumgebung

PHP und Dependencies innerhalb der
[unterstützten Bereiche](Documentation/Localization.de_DE/Installation/Index.rst),
Composer, Git, Bash und Python 3 mit Unterstützung für virtuelle Umgebungen
verwenden:

```bash
git clone https://github.com/lufox-digital/typo3_http_guard.git
cd typo3_http_guard
composer install
```

Die Entwicklungswerkzeuge werden unter `.Build/vendor/` installiert; sie gehören
nicht zum Extension-Paket. Im Wurzelverzeichnis ist keine `composer.lock`
versioniert. Kurzlebige Fixtures für die Kompatibilitätsprüfungen haben eigene
reproduzierbare Dependency-Graphen.

Die Python-Prüfungen für den Build und die Normalisierung der Coverage benötigen
zusätzlich `jq` und die Entwicklungs-Dependencies aus `Build/requirements.txt`.
Letztere in einer isolierten Umgebung installieren:

```bash
python3 -m venv .Build/python
.Build/python/bin/python -m pip install --requirement Build/requirements.txt
source .Build/python/bin/activate
python3 -m unittest discover -s Tests/Build -p 'test_*.py'
```

Diese Python-Dependencies gehören nicht zum TER-Paket. Die CI erzeugt eine eigene
temporäre Umgebung, bevor sie dieselben Prüfungen ausführt.

Gewöhnliche Entwicklungsinstallationen aktivieren CaptainHook. Der
Commit-Message-Hook prüft Conventional Commits und DCO; der Pre-Commit-Hook
prüft vorgemerkte Blobs auf Secrets, bevor die deterministischen lokalen
Qualitätsprüfungen laufen; der Pre-Push-Hook führt die Unit-Tests aus
(`composer ci:test:php:unit`). Fehlende erforderliche Werkzeuge oder eine
fehlgeschlagene Prüfung führen zu einem Fehler. Jeder isolierte Checkout
benötigt seine eigene Installation der Dependencies und der Hooks: Ohne
`.Build/vendor` lehnt er Commits und Pushes ab. `composer install` lässt
vorhandene Hooks unverändert. Ältere Hooks übergingen fehlende Werkzeuge; sie
lassen sich mit
`bash Build/Scripts/captainhook.sh install --force --only-enabled --configuration=Build/captainhook.json`
erneuern. Kurzlebige Fixture-Installationen in der CI dürfen Skripte oder Plugins
ausdrücklich deaktivieren; das gilt nicht als bestandener Test der lokalen Hooks.

```bash
composer check:harness
composer check:secrets
composer check:local
```

`composer check:harness` startet außerdem die Befehle, die diese Anleitung,
`AGENTS.md`, das README, die Fixture-Anleitung und die Entwicklungsseite des
Handbuchs nennen, jeden aber nur so weit, bis er seine Argumente angenommen hat.
Die Prüfung schlägt fehl, wenn ein dort genanntes Skript, eine Option, ein
Make-Ziel oder ein Composer-Skript nicht existiert.

Die Secret-Prüfung der vorgemerkten Änderungen liest geänderte Blobs des
Git-Index, einschließlich Umbenennungen und ungewöhnlicher Dateinamen. Sie
verwendet die installierten typisierten Token-Detektoren und eine Prüfung auf
private PEM-Schlüssel. Sie garantiert nicht, jedes Secret-Format zu erkennen.
Exakte Ausnahmen für synthetische Fixtures sind an Pfad und Hash gebunden; ein
veränderter oder kopierter Schlüssel wird abgelehnt. Die CI durchsucht die
Historie zusätzlich mit dem umfassenderen Scanner.

## Lokale Verifikation

| Befehl | Umfang | Benötigt |
| --- | --- | --- |
| `composer ci:test:php:cgl` | PHP-Stil, Dry-Run | – |
| `composer ci:test:php:rector` | PHP-Modernisierung, Dry-Run | – |
| `composer ci:test:php:phpstan` | Statische Analyse mit ausgewählten Profilen für den Kern und echte Core-Versionen | – |
| `composer ci:test:php:unit` | Offline-Unit-Tests für Adapter und Kern | Keine Proxyvariablen in der Umgebung; siehe [Stolperfallen in Testumgebungen](Documentation/Localization.de_DE/DeveloperGuide/Testing.rst) |
| `composer ci:test:php:functional` | Kontrollierte Tests des nativen Transports | Docker, `flock`, `openssl`, `curl`, Python 3, IPv6 auf dem Loopback-Interface und die freien Ports 18090, 18091, 18443 und 18444 |
| `composer ci:test:php:backend` | Guard und Backend-Modul in einem gestarteten TYPO3 mit SQLite | PHP-Extension `pdo_sqlite` |
| `composer ci:test:php:architecture` | Deklarierte Architekturgrenzen | – |
| `composer ci:test:php:mutation` | Mutationsanalyse von ganz `Classes/` mit Infection | Xdebug oder PCOV |
| `composer ci:test:php:fuzz` | Deterministische Eingabe- und Eigenschaftsprüfungen | – |
| `composer ci:test:php:performance` | Aufgezeichneter Benchmark für Normalisierung, Klassifizierung und Policy | – |

Welche Eingaben nötig sind und wie sich die Ergebnisse reproduzieren lassen,
beschreiben das Kapitel
[Entwicklung](Documentation/Localization.de_DE/Development/Index.rst), die
[echten Core-Fixtures](Build/Fixtures/README.md) (englisch) und der
[Prüfbericht](Documentation/Localization.de_DE/Development/Verification.rst).
Dass es einen Befehl gibt, belegt noch kein Ergebnis. Tests, Coverage,
Architekturkontrollen, gezielte Sicherheitsmutanten, Infection-Werte und
Performance-Messungen getrennt halten.

Native Tests benötigen eigene Docker-Ziele und müssen nacheinander laufen, wenn
sie sich TCP-/HTTP-Zähler teilen. Sie dürfen keine produktiven Endpunkte
kontaktieren. Offline-Unit-Tests benötigen keinen Datenbankserver; die Tests der
Schaltzentrale verwenden eine SQLite-Datenbank im Speicher und die PHP-Extension
`pdo_sqlite`, die `require-dev` nennt. Auch die Suite, die TYPO3 startet, nutzt
SQLite; die CI führt sie zusätzlich auf MySQL und PostgreSQL aus. Die Variablen
für einen anderen Datenbankserver nennt der Kommentar in
`Build/phpunit-backend.xml`.

Das englische und das deutsche Handbuch mit dem
[dokumentierten Renderer](Documentation/Localization.de_DE/Development/Index.rst)
rendern. Das Extension-ZIP zweimal bauen und die Archive vergleichen.
Entwicklungswerkzeuge, Agentenanweisungen, Nachweise und synthetische private
Schlüssel müssen außerhalb des installierbaren Pakets bleiben.

## Änderungen an der Dokumentation

Das Handbuch liegt unter `Documentation/` (Englisch, die Hauptsprache) und unter
`Documentation/Localization.de_DE/` (Deutsch). Beide Sprachen im selben Pull
Request ändern; neue und geänderte Seiten erhalten in beiden Sprachen
denselben Platz im Seitenbaum und dieselben Referenzlabels. Datierte
Nachweisseiten unter `Documentation/Development/` sind historische
Aufzeichnungen und werden nicht umgeschrieben; das deutsche Handbuch fasst sie
zusammen, hat keine Seite `VerificationSnapshots` und führt drei ihrer Labels
nicht. `README.md`, `CONTRIBUTING.md` und `SECURITY.md` haben deutsche Fassungen
mit der Endung `.de.md`; sie werden gemeinsam aktualisiert. `AGENTS.md`,
`CHANGELOG.md`, `LICENSES.md` und an Werkzeuge gebundene Dateien werden nur auf
Englisch gepflegt.

Vollständige Beispieldateien des englischen Handbuchs liegen als `_Name.php`
oder `_Name.yaml` neben der Seite und werden mit `literalinclude` eingebunden.
Die deutschen Seiten enthalten dieselben Beispiele direkt als `code-block`
statt als zweite Datei: SonarCloud analysiert `Documentation/` als Quellcode
und meldet eine kopierte Beispieldatei als duplizierten neuen Code. Nur
Kommentare und beschreibende Werte wie `purpose` und `owner` übersetzen; der
übrige Code bleibt in beiden Sprachen identisch.

Nur beschreiben, was der Code des Branches tut: Befehle, Optionsnamen,
Standardwerte und Ursachencodes am Quelltext oder durch Ausführen prüfen und
keine unveröffentlichten oder geplanten Funktionen als verfügbar darstellen.
Die deutsche Terminologie folgt dem
[Glossar](Documentation/Localization.de_DE/Glossary/Index.rst).

## Sicherheitsrelevante Änderungen

Folgende Eigenschaften beibehalten: die Endpunktbindung, unveränderliche
Policy-Snapshots, Fähigkeitsprüfungen, die im Zweifel ablehnen (fail closed),
einen eigenen kontrollierten Transport je Versuch und die Ablehnung vor dem
nativen Senden. Eine Lease darf höchstens ein natives Handle erzeugen, auch bei
verdeckten SDK-Wiederholungen und wenn die Vorbereitung des Bodys erneut
aufgerufen wird. Kontrollen nicht abschwächen und keine Transport-Fallbacks
hinzufügen.

Kompatible Patches und Minor-Versionen innerhalb der erlaubten Versionsbereiche
benötigen kein Extension-Release. Änderungen an Untergrenzen, unterstützten
Hauptversionen, Transportverhalten, Adressdaten oder öffentlichen APIs erfordern
einen Vergleich des Quellcodes und die zutreffenden Policy-, Wire-, Core- und
Mutationstests. Dass Composer eine Auflösung findet, belegt allein noch kein
natives Verhalten. Zu neuen Ergebnissen den genauen Quellstand und die genauen
Versionen festhalten.

Renovate ist für Updates von Composer und Actions zuständig. Die
Schwachstellenwarnungen von GitHub bleiben aktiviert; eine separate
Dependabot-Konfiguration für Versionsupdates wird nicht verwendet. Historische
Nachweise und eingefrorene Fixture-Locks sind von der Update-Erkennung
ausgenommen. Updates für Core, SDK und bekannte Schwachstellen erfordern eine
Freigabe im Dashboard und eine Kompatibilitätsprüfung; automatisch gemergt
werden sie nicht. Feste Fixtures sorgen für reproduzierbare Teststände. Vier
native Matrixeinträge mit gleitenden Versionen für Core 13/14 und Guzzle 7/8
laufen bei Pull Requests und einmal pro Woche, getrennt von historischen
Messungen.

Renovate hebt auch die exakten Versionen von TYPO3, Guzzle, Promises und PSR-7 in
`ci.yml`, `verification.yml` und `security.yml` an, nach derselben Freigabe und in
einem Pull Request für alle drei Dateien. Composer lehnt eine solche Version ab,
sobald eine Sicherheitsmeldung sie nennt. Dann schlägt jeder Pull Request fehl,
bis die Versionen angehoben sind; dieses Update deshalb zuerst freigeben.

Die Versionen in den Manifesten unter `Build/Fixtures` von Hand anheben, wie
[das README dort](Build/Fixtures/README.md) (englisch) es beschreibt. Der
wöchentliche Security-Lauf schlägt fehl, wenn Composer eines davon ablehnt.

Derselbe Lauf vergleicht die mitgelieferten Adressregister der IANA mit den
heutigen und schlägt fehl, wenn ein Block hinzugekommen, entfallen oder geändert
ist. Ein neuer Block mit besonderem Zweck gilt als öffentlich, bis die
mitgelieferte Kopie ihn enthält. Einen solchen Fehlschlag wie eine
Sicherheitsmeldung behandeln:
[Das README des Korpus](Resources/Private/HttpGuard/data/security-corpus/README.md)
(englisch) beschreibt, wie die Register erneuert werden.

## Veröffentlichung und Produktivbetrieb

Ein Release mit einem eigenen Pull Request vorbereiten. Er setzt die neue
Version in `composer.json` und in den anderen Dateien, die sie nennen; die
Python-Tests vergleichen diese Stellen. In `CHANGELOG.md` und auf beiden
Changelog-Seiten des Handbuchs bekommt der Abschnitt mit den unveröffentlichten
Änderungen die Version und das Datum. Der Release-Workflow bricht ab, wenn
`composer.json` eine andere Version nennt als der Tag; Packagist bietet den Tag
trotzdem an.

Einen Git-Tag bekommt nur der letzte Commit eines Pushs auf `main`, und erst
dann, wenn CI, Verification, Security und CodeQL für diesen Push erfolgreich
waren. Packagist bietet einen Tag an, sobald er gepusht ist, und wartet auf
keinen Workflow. `release.yml` und `ter-publish.yml` lehnen jeden anderen
Commit ab; Läufe von Pull Requests, der Merge-Queue und des Zeitplans zählen
nicht. Ist ein Lauf aus einem Grund außerhalb des Codes fehlgeschlagen, zuerst
seine fehlgeschlagenen Jobs und danach den Release-Workflow erneut starten.

Vor einem Release die Aussagen in `.bestpractices.json` über Einstellungen und
Releases mit GitHub vergleichen und die Daten dieser Einträge erneuern.

Das erste Release mit den Namen von Lufox, Version 0.2.0, benötigt weitere
Schritte auf Packagist, im TER und auf docs.typo3.org, einige davon, bevor die
Namen `main` erreichen.
[ADR-0022](Documentation/Localization.de_DE/Adr/ADR-0022-LufoxNames.rst#adr-0022-consequences)
führt sie auf.

Ein Beitrag berechtigt weder zu einem neuen Release noch zu einem Deployment.
Veröffentlichte Alpha-Artefakte und ihre Verifikation dokumentiert die
[Release-Herkunft](Documentation/Localization.de_DE/Development/ReleaseProvenance.rst).
Die Prüfung von Signatur und Herkunft, die Veröffentlichung in Registries und
das gehostete Handbuch sind voneinander unabhängige Ergebnisse. Eine unabhängige
menschliche Prüfung und ein repräsentativer Pilotbetrieb werden für die
Bewertung eines Produktivbetriebs empfohlen; keines von beiden ist
abgeschlossen, und keines ist eine zusätzliche Freigabebedingung für
Alpha-Arbeiten.
