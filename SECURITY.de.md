# Sicherheitsrichtlinie

[English](SECURITY.md) · **Deutsch**

Diese Übersetzung dient dem Verständnis. Bei Abweichungen gilt die
[englische Fassung](SECURITY.md).

## Unterstützter Umfang

HTTP Guard 0.2.0 ist eine Alpha-Version zur Evaluierung; ein stabiles Release
gibt es noch nicht. Die Releases der Reihen 0.1 und 0.2 tragen den früheren Namen
`nr_http_guard` (`netresearch/nr-http-guard`). Ab 0.3.0 erscheinen Releases nur
als `lf_http_guard` im
[TER](https://extensions.typo3.org/extension/lf_http_guard) und als
`lufox/lf-http-guard` auf
[Packagist](https://packagist.org/packages/lufox/lf-http-guard); den
[Umstieg](Documentation/Localization.de_DE/Installation/Renaming.rst) beschreibt
das Handbuch. Die unterstützten Versionen von PHP,
TYPO3 und Guzzle nennt die
[Kompatibilitätsmatrix](Documentation/Localization.de_DE/Installation/Compatibility.rst).
Kompatible Patch- und Minor-Versionen können ohne neues Extension-Release
laufen, wenn alle installierten Dependencies zueinander passen und die Prüfungen
von TYPO3, Guzzle und cURL zur Laufzeit erfolgreich sind.

Geschützt sind der registrierte RequestFactory-Pfad von TYPO3, der HTTP-Client
im Container von TYPO3 und Clients, die der Guard erzeugt. Während TYPO3 startet,
lehnt der Durchsetzungsmodus die Anfragen der ersten beiden ab. Direkte cURL- und
Socket-Aufrufe, Clients anderer SDKs und andere Clients, die Code während des
Starts erzeugt, benötigen eine eigene Integration. Siehe
[Schutzmodell und Grenzen](Documentation/Localization.de_DE/Security/Index.rst).
Einführung, sichere Konfiguration, Auditing und Vorfallsbehandlung beschreibt
der
[Administrationsleitfaden](Documentation/Localization.de_DE/AdministratorGuide/Index.rst).

In der Alpha-Phase erfordern Entwicklung und Merges ein unabhängiges
Agentenreview, behobene Befunde und erfolgreiche einschlägige Prüfungen. Eine
zusätzliche menschliche Freigabe oder ein Pilotbetrieb bei einem Betreiber ist
dafür nicht erforderlich. Weder eine menschliche Sicherheitsprüfung noch ein
repräsentativer Pilotbetrieb ist abgeschlossen; beide werden zusammen mit den
[Checklisten für den Betrieb](Documentation/Localization.de_DE/AdministratorGuide/Pitfalls.rst)
für die Bewertung eines Produktivbetriebs empfohlen.

## Schwachstelle melden

Schwachstellen über die
[vertrauliche Schwachstellenmeldung von GitHub](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new)
melden. Keine Exploit-Details, privaten Endpunkte, Zugangsdaten oder Kundendaten
in ein öffentliches Issue schreiben. Den exakten Quell-Commit, die Versionen von
PHP, TYPO3 und Guzzle, den Policymodus, eine minimale bereinigte Konfiguration
und eine reproduzierbare Anfrage oder einen Test angeben.

Die [Sicherheitsrichtlinie von Lufox](https://github.com/lufox-digital/.github/blob/main/SECURITY.md)
regelt Eingangsbestätigung und koordinierte Offenlegung. Sie nennt eine
Eingangsbestätigung innerhalb von zwei Werktagen und als Ziel eine Korrektur
oder Abhilfe innerhalb von zehn Werktagen, abhängig vom Schweregrad. Für diese
Alpha-Version gilt keine Supportzusage wie für eine stabile Version. Wurde ein
echtes Secret offengelegt, muss dessen Eigentümer es rotieren; den sichtbaren
Wert nur zu löschen, reicht nicht.

## Richtlinie für Dependencies und Verifikation

Für beide unterstützten Core-Hauptversionen den Produktionsgraphen neu auflösen
und getrennt auditieren. Das Audit muss bei jedem Schwachstellenhinweis
(Advisory) und bei nicht erreichbarem Audit-Dienst fehlschlagen. Die
Upstream-Warnung von Core 13 zum aufgegebenen Paket `doctrine/annotations` wird
mit der ausdrücklich gesetzten Option `--abandoned=report` getrennt gemeldet; sie
ist kein ignoriertes Advisory. Historische Fixture-Locks und ihre aufgezeichneten
Ausnahmen liegen in bytegenau erhaltenen Archiven und werden nie für aktuelle
Installationen verwendet. Siehe
[Abhängigkeiten und Sicherheitsstand](Documentation/Localization.de_DE/Development/Dependencies.rst).

Bekannte ausnutzbare Schwachstellen blockieren ein Release. Jede begründete
Ausnahme muss die exakte Regel oder das Advisory, den betroffenen Umfang, die
Ausnutzbarkeit, die verantwortliche Person und ein Review-Datum nennen. Befunde
nie pauschal ignorieren und alte Nachweise nie so umschreiben, dass ein Befund
als behoben erscheint.

Für Änderungen an URI, Adressen oder DNS, an der Middleware-Reihenfolge, an der
Lebensdauer von Ressourcen, an APIs oder an Untergrenzen und Hauptversionen von
Dependencies die vollständige zutreffende Matrix ausführen. Feste Matrixeinträge
prüfen genau festgelegte Versionen; gleitende Einträge prüfen die jeweils
neuesten kompatiblen Versionen. Echte native Kontakte, Nachweise ausbleibender
Kontakte und gewöhnliche Unit- und Coverage-Berichte sind getrennte Messungen.
Jede Lease lässt höchstens ein natives Handle zu, unabhängig von privaten
Wiederholungszählern von Guzzle.

## Secrets und Befunde

CaptainHook prüft geänderte vorgemerkte Blobs vor den lokalen
Qualitätsprüfungen. Seine typisierten Token- und PEM-Detektoren sind eine lokale
Schutzmaßnahme, keine Garantie, jedes Secret zu erkennen. Die CI führt
Betterleaks für den umfassenderen Scan der Historie und Opengrep auf den Stufen
WARNING/ERROR aus; Befunde von CodeQL und zu Workflows werden nach der
Richtlinie der Organisation bewertet. Grenzen der Werkzeug-Parser bei moderner
PHP-Syntax und Ausnahmen für einzelne Regeln müssen in den Berichten mit Angabe
des Quellstands sichtbar bleiben. Meldet ein Werkzeug keinen Befund, sagt das
nichts über die Sicherheit des gesamten Repositorys aus.

Synthetische private TLS-Schlüssel sind nur in isolierten Test-Fixtures mit
genauer Prüfung von Pfad und Hash erlaubt; kein produktives System darf ihnen
vertrauen. Keine Laufzeit-Zugangsdaten, privaten Endpunkte, Caches oder frischen
Test-Secrets committen. Zu heruntergeladenen Originalen aus der Recherche bleibt
die Herkunft dokumentiert. Die Werte von `Set-Cookie` in den mit ihnen
aufgezeichneten Response-Headern, den Dateien `*.headers.txt` in
`Resources/Private/HttpGuard/data/security-corpus/sources/`, sind geschwärzt; das
halten die Nachweise der Review-Schleife fest.

## Release-Integrität und Veröffentlichung

Der Release-Workflow kann GitHub-Artefakte sowie TER- und Packagist-Pakete
veröffentlichen und einen Build der TYPO3-Dokumentation anfordern. Eine
erfolgreiche Signaturprüfung belegt weder die Veröffentlichung in einer Registry
noch die des Handbuchs. Die signierten Archive von v0.1.1, die Payload-Signaturen,
die Prüfsummen und die Archivherkunft wurden durch den
[Lauf 37964411091](https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091)
unabhängig geprüft. Dieser reine Verifikationslauf hat die Release-Assets weder
erneut veröffentlicht noch ersetzt.

Die Release-SBOMs nennen die GitHub Actions der Workflows, aber weder die
Extension noch ein PHP-Paket. Getrennte Sicherheitsjobs für die Produktion
erzeugen SBOMs der aufgelösten Dependencies, die GitHub nach 14 Tagen löscht.
Der Herkunftsnachweis der Archive gilt nicht für die Release-SBOMs. Weder eine
Zertifizierung nach SLSA Level 3 noch eine OpenSSF-Badge-Stufe wird beansprucht. Das
[englische Handbuch](https://docs.typo3.org/p/lufox/lf-http-guard/main/en-us/)
und das
[deutsche Handbuch](https://docs.typo3.org/p/lufox/lf-http-guard/main/de-de/)
sind auf docs.typo3.org veröffentlicht; beide Quellen sind auch in der Extension
enthalten.
