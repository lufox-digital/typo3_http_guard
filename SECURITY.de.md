# Sicherheitsrichtlinie

[English](SECURITY.md) · **Deutsch**

Diese Übersetzung dient dem Verständnis. Bei Abweichungen gilt die
[englische Fassung](SECURITY.md).

## Unterstützter Umfang

HTTP Guard 0.1.4 ist eine Alpha-Version zur Evaluierung. Die veröffentlichte
0.1-Reihe ist über
[TER](https://extensions.typo3.org/extension/nr_http_guard) und
[Packagist](https://packagist.org/packages/netresearch/nr-http-guard) verfügbar.
Ein stabiles Release wird nicht beworben. Die unterstützten semantischen
Bereiche für PHP, Core und SDK stehen im
[Installationskapitel](Documentation/Localization.de_DE/Installation/Index.rst).
Kompatible Patches und Minor-Versionen können ohne neues Extension-Release
laufen, wenn der vollständige Graph und die tatsächlichen API- und
Fähigkeitsprüfungen von Core und SDK kompatibel sind.

Der registrierte RequestFactory-Pfad von TYPO3 und vom Guard erzeugte Clients
sind geschützt. Direkte cURL- und Socket-Aufrufe, unabhängige SDK-Clients und
frühe Bootstrap-Pfade benötigen eine eigene Integration. Siehe
[Schutzmodell und Grenzen](Documentation/Localization.de_DE/Security/Index.rst).
Einführung, sichere Konfiguration, Auditing und Vorfallsbehandlung beschreibt
der
[Administrationsleitfaden](Documentation/Localization.de_DE/AdministratorGuide/Index.rst).

Vom Benutzer freigegebene Alpha-Entwicklung und Merges erfordern ein
unabhängiges Agenten-Review, behobene Befunde und grüne anwendbare Prüfungen. In
dieser Phase gilt weder eine zusätzliche menschliche Freigabe noch ein
Betreiberpilot als Bedingung. Weder ein menschliches Sicherheitsreview noch ein
repräsentativer Betreiberpilot wird als abgeschlossen ausgewiesen. Beides bleibt
eine Empfehlung für die Bewertung eines Produktiveinsatzes, zusammen mit dem
[Betriebskapitel](Documentation/Localization.de_DE/Operations/Index.rst).

## Vertrauliche Meldung

Schwachstellen über die
[vertrauliche Schwachstellenmeldung von GitHub](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new)
melden. Keine Exploit-Details, privaten Endpunkte, Zugangsdaten oder Kundendaten
in ein öffentliches Issue schreiben. Den exakten Quell-Commit, das Tupel aus
PHP, Core und SDK, den Policymodus, eine minimale bereinigte Konfiguration und
eine reproduzierbare Anfrage oder einen Test angeben.

Die [Sicherheitsrichtlinie von Lufox](https://github.com/lufox-digital/.github/blob/main/SECURITY.md)
regelt Eingangsbestätigung und koordinierte Offenlegung. Sie nennt eine
Eingangsbestätigung innerhalb von zwei Werktagen und als Ziel eine Korrektur
oder Abhilfe innerhalb von zehn Werktagen, abhängig vom Schweregrad. Diese
Alpha-Version sagt keinen Support für eine stabile Version zu. Wurde ein echtes
Secret offengelegt, die Rotation über dessen Eigentümer veranlassen, statt nur
den sichtbaren Wert zu löschen.

## Richtlinie für Dependencies und Verifikation

Frische Produktionsgraphen für beide unterstützten Core-Hauptversionen getrennt
auditieren. Bei jedem Schwachstellenhinweis (Advisory) und bei einem nicht
erreichbaren Audit-Dienst fehlschlagen. Die Upstream-Warnung von Core 13 zum
aufgegebenen Paket `doctrine/annotations` wird unter der ausdrücklichen
Richtlinie `--abandoned=report` getrennt berichtet; sie ist kein ignoriertes
Advisory. Historische Fixture-Locks und ihre aufgezeichneten Ausnahmen liegen in
bytegenau erhaltenen Archiven und sind nie aktuelle Installationseingaben. Siehe
[Dependencies](Documentation/Localization.de_DE/Development/Dependencies.rst).

Bekannte ausnutzbare Befunde blockieren ein Release. Jede begründete Ausnahme
muss die exakte Regel oder das Advisory, den betroffenen Umfang, die
Ausnutzbarkeit, die verantwortliche Person und ein Review-Datum nennen. Nie
pauschal ignorieren und nie alte Nachweise umschreiben, um einen Befund grün zu
machen.

Für Änderungen an URI, Adressen oder DNS, an der Middleware-Reihenfolge, an der
Lebensdauer von Ressourcen, an APIs oder an Untergrenzen und Hauptversionen von
Dependencies die anwendbare vollständige Matrix verwenden. Feste Zeilen bewahren
exakte Stände; gleitende Zeilen lösen die neuesten kompatiblen Graphen auf.
Echte native Kontakte, Nachweise ohne Kontakt und gewöhnliche Unit- und
Abdeckungsberichte bleiben getrennte Messungen. Jede Lease lässt höchstens ein
natives Handle zu, unabhängig von privaten Wiederholungszählern des SDK.

## Secrets und Befunde

CaptainHook prüft geänderte vorgemerkte Blobs vor den lokalen
Qualitätsprüfungen. Seine typisierten Token- und PEM-Detektoren sind eine lokale
Schutzmaßnahme, keine Garantie, jedes Secret zu erkennen. CI führt Betterleaks
für den umfassenderen Scan der Historie und Opengrep auf den Stufen
WARNING/ERROR aus; Befunde von CodeQL und zu Workflows werden nach der
Richtlinie der Organisation bewertet. Einschränkungen moderner PHP-Parser und
Ausnahmen für exakte Regeln müssen in quellgebundenen Berichten sichtbar
bleiben. Ein Werkzeugergebnis von null ist keine Sicherheitsaussage über das
gesamte Repository.

Synthetische private TLS-Schlüssel sind auf isolierte Test-Fixtures mit exakter
Pfad- und Hash-Validierung und ohne produktives Vertrauen beschränkt. Keine
Laufzeit-Zugangsdaten, privaten Endpunkte, Caches oder frischen Test-Secrets
committen. Heruntergeladene Forschungsoriginale behalten ihre Herkunft; aktive
öffentliche Werte von Response-Headern sind geschwärzt, wie in den Nachweisen
der Review-Schleife festgehalten.

## Release-Integrität und Veröffentlichung

Der Release-Workflow kann GitHub-Artefakte sowie TER- und Packagist-Pakete
veröffentlichen und einen Build der TYPO3-Dokumentation anfordern. Eine
erfolgreiche Signaturprüfung belegt keine Veröffentlichung in einer Registry
oder des Handbuchs. Die signierten Archive von v0.1.1, die Payload-Signaturen,
die Prüfsummen und die Archivherkunft wurden durch den
[Lauf 37964411091](https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091)
unabhängig geprüft. Dieser reine Verifikationslauf hat die Release-Assets weder
erneut veröffentlicht noch ersetzt.

Die Release-SBOMs sind ergänzende Inventare des Repositorys; getrennte
Sicherheitsjobs für die Produktion erzeugen SBOMs der aufgelösten Dependencies.
Die Archivherkunft attestiert die Release-SBOMs nicht. Es wird weder eine
Zertifizierung nach SLSA Level 3 noch eine OpenSSF-Badge-Stufe behauptet. Das
[englische Handbuch](https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/)
und das
[deutsche Handbuch](https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/)
sind auf docs.typo3.org veröffentlicht; beide Quellen sind auch in der Extension
enthalten.
