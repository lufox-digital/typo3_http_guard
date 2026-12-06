# Mitwirken

[English](CONTRIBUTING.md) · **Deutsch**

Diese Übersetzung dient dem Verständnis. Bei Abweichungen gilt die
[englische Fassung](CONTRIBUTING.md).

HTTP Guard ist eine TYPO3-Extension mit einem eingebetteten Sicherheitskern. Für
Änderungen einen isolierten Branch und einen Pull Request verwenden.
Review-Befunde beheben, das unabhängige Review wiederholen und erst mergen, wenn
die anwendbaren geschützten Prüfungen bestehen. Vom Benutzer freigegebene
Alpha-Arbeiten benötigen keine zusätzliche menschliche Abnahme. Ein
Agenten-Review wird als Agenten-Review festgehalten; es ist nie ein Nachweis für
ein menschliches Sicherheitsreview oder einen durchgeführten Betreiberpilot.

## Wo anfangen

| Ziel | Einstieg |
| --- | --- |
| HTTP Guard in einem Projekt oder einer Extension verwenden | [Entwicklerleitfaden](Documentation/Localization.de_DE/DeveloperGuide/Index.rst) |
| HTTP Guard einführen und betreiben | [Administrationsleitfaden](Documentation/Localization.de_DE/AdministratorGuide/Index.rst) |
| Die Extension selbst ändern | Dieses Dokument und das Kapitel [Entwicklung](Documentation/Localization.de_DE/Development/Index.rst) |
| Eine Schwachstelle melden | [SECURITY.de.md](SECURITY.de.md), ausschließlich über den vertraulichen Meldeweg |

## Commits und Review

Conventional Commits und kryptografisch signierte Commits verwenden. Einen
passenden Trailer `Signed-off-by:` gemäß dem
[Developer Certificate of Origin](https://developercertificate.org/) anfügen,
zum Beispiel mit `git commit -S -s`. Das Problem, das resultierende Verhalten,
die aussagekräftige Validierung und verbleibende Einschränkungen beschreiben.
Erfasste Originale und historische Berichte unverändert lassen.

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
verwenden. `composer install` im Entwicklungs-Checkout ausführen. Die
Entwicklungswerkzeuge werden unter `.Build/vendor/` installiert; sie gehören
nicht zum Extension-Paket. Das Wurzelverzeichnis der Bibliothek führt keine
`composer.lock`. Wegwerf-Fixtures für die Qualifizierung behalten ihre eigenen
reproduzierbaren Graphen.

Die Python-Build-Kontrollen und die Normalisierung der Abdeckung benötigen
zusätzlich die Entwicklungs-Dependencies aus `Build/requirements.txt`. Sie in
einer isolierten Umgebung installieren:

```bash
python3 -m venv .Build/python
.Build/python/bin/python -m pip install --requirement Build/requirements.txt
source .Build/python/bin/activate
python3 -m unittest discover -s Tests/Build -p 'test_*.py'
```

Diese Python-Dependencies gehören nicht zum TER-Paket. CI erzeugt eine eigene
temporäre Umgebung, bevor es dieselben Build-Kontrollen ausführt.

Gewöhnliche Entwicklungsinstallationen aktivieren CaptainHook. Der
Commit-Message-Hook prüft Conventional Commits und DCO; der Pre-Commit-Hook
prüft vorgemerkte Blobs auf Secrets, bevor die deterministischen lokalen
Qualitätsprüfungen laufen. Fehlende erforderliche Werkzeuge oder eine
fehlgeschlagene Prüfung führen zu einem Fehler. Jeder isolierte Checkout
benötigt seine eigene Installation der Dependencies und der Hooks.
CI-Fixture-Installationen dürfen Skripte oder Plugins für ihren Wegwerfzweck
ausdrücklich deaktivieren; das ist kein bestandener Test der lokalen Hooks.

```bash
composer check:harness
composer check:secrets
composer check:local
```

Die Secret-Prüfung der vorgemerkten Änderungen liest geänderte Blobs des
Git-Index, einschließlich Umbenennungen und ungewöhnlicher Dateinamen. Sie
verwendet die installierten typisierten Token-Detektoren und eine Prüfung auf
private PEM-Schlüssel. Sie garantiert nicht, jedes Secret-Format zu erkennen.
Exakte Ausnahmen für synthetische Fixtures sind an Pfad und Hash gebunden; ein
veränderter oder kopierter Schlüssel wird abgelehnt. CI führt zusätzlich den
umfassenderen Scanner über die Historie aus.

## Lokale Verifikation

| Befehl | Umfang |
| --- | --- |
| `composer ci:test:php:cgl` | PHP-Stil, Probelauf |
| `composer ci:test:php:rector` | PHP-Modernisierung, Probelauf |
| `composer ci:test:php:phpstan` | Kuratierte statische Profile für den Kern und die tatsächlichen Cores |
| `composer ci:test:php:unit` | Offline-Unit-Tests für Adapter und Kern |
| `composer ci:test:php:functional` | Kontrollierte Tests des nativen Transports |
| `composer ci:test:php:architecture` | Deklarierte Architekturgrenzen |
| `composer ci:test:php:mutation` | Abgegrenzte Mutationsanalyse mit Infection |
| `composer ci:test:php:fuzz` | Deterministische Eingabe- und Eigenschaftsprüfungen |
| `composer ci:test:php:performance` | Aufgezeichneter Benchmark für Normalisierung, Klassifizierung und Policy |

Eingaben und tatsächliche Reproduktion beschreiben das Kapitel
[Entwicklung](Documentation/Localization.de_DE/Development/Index.rst), die
[echten Core-Fixtures](Build/Fixtures/README.md) (englisch) und die
[quellgebundene Verifikation](Documentation/Localization.de_DE/Development/Verification.rst).
Dass ein Befehl existiert, ist kein Ausführungsergebnis. Tests, Abdeckung,
Architekturkontrollen, gezielte Sicherheitsmutanten, Infection-Werte und
Performance-Messungen getrennt halten.

Native Tests benötigen dedizierte Docker-Ziele und müssen seriell laufen, wenn
sie TCP-/HTTP-Zähler teilen. Sie dürfen keine produktiven Endpunkte
kontaktieren. Offline-Unit-Tests benötigen keine Datenbank. Das englische und
das deutsche Handbuch mit dem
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
nicht. `README.md`, `CONTRIBUTING.md`
und `SECURITY.md` haben deutsche Fassungen mit der Endung `.de.md`; sie werden
gemeinsam aktualisiert. `AGENTS.md`, `CHANGELOG.md`, `LICENSES.md` und an
Werkzeuge gebundene Dateien werden nur auf Englisch gepflegt.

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

Endpunktbindung, unveränderliche Policystände, ablehnende Fähigkeitsprüfungen
(fail closed), kontrollierte Transporte je Versuch und die Ablehnung vor dem
nativen Senden erhalten. Eine Lease darf höchstens ein natives Handle erzeugen,
auch bei verdeckten SDK-Wiederholungen und wiedereintretender Body-Vorbereitung.
Kontrollen nicht abschwächen und keine Transport-Fallbacks hinzufügen.

Kompatible Patches und Minor-Versionen innerhalb der semantischen Bereiche
benötigen kein Extension-Release. Änderungen an Untergrenzen, unterstützten
Hauptversionen, Transportverhalten, Adressdaten oder öffentlichen APIs erfordern
einen Quellvergleich und die anwendbaren Policy-, Wire-, Core- und
Mutationstests. Ein erfolgreicher Composer-Solver allein belegt kein natives
Verhalten. Für neue Ergebnisse die exakten Quell- und Versionsbindungen
festhalten.

Renovate ist für Updates von Composer und Actions zuständig. Die
Schwachstellenwarnungen von GitHub bleiben aktiviert; eine separate
Dependabot-Konfiguration für Versionsupdates wird nicht verwendet. Historische
Nachweise und eingefrorene Fixture-Locks sind von der Update-Erkennung
ausgenommen. Core-/SDK- und Schwachstellen-Updates erfordern eine Freigabe im
Dashboard und eine Qualifizierung; ihr automatischer Merge ist deaktiviert.
Feste Fixtures behalten reproduzierbare Stände. Vier gleitende native Zeilen für
Core 13/14 und Guzzle 7/8 laufen bei Pull Requests und nach wöchentlichem
Zeitplan, getrennt von historischen Messungen.

## Veröffentlichung und Produktiveinsatz

Beiträge autorisieren weder ein neues Release noch ein Deployment.
Veröffentlichte Alpha-Artefakte und ihre Verifikation dokumentiert die
[Release-Herkunft](Documentation/Localization.de_DE/Development/ReleaseProvenance.rst).
Die Validierung von Signatur und Herkunft, die Veröffentlichung in Registries
und das gehostete Handbuch sind getrennte Ergebnisse. Ein unabhängiges
menschliches Review und ein repräsentativer Betreiberpilot werden für die
Bewertung eines Produktiveinsatzes empfohlen; keines von beiden ist als
abgeschlossen festgehalten, und keines fügt autorisierten Alpha-Arbeiten eine
neue Freigabebedingung hinzu.
