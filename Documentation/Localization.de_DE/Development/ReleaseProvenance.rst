.. _release-provenance:

===============================
Release-Herkunft und Integrität
===============================

.. _release-provenance-existing:

Veröffentlichtes und geprüftes Alpha-Release
============================================

`v0.1.1
<https://github.com/lufox-digital/typo3_http_guard/releases/tag/v0.1.1>`_
gehört zum signierten Tag und Quellcommit
:literal:`3997089a259b6b919eed4e6c3bf7f6715b948ad1`. Die zehn Assets bestehen
aus zwei Quellarchiven, zwei SBOMs, :file:`checksums.txt` und den fünf
passenden Sigstore-Bundles. TER und Packagist führen Version 0.1.1.

Der ursprüngliche Veröffentlichungslauf erzeugte Release und Registry-Pakete,
scheiterte aber am Ende an einem fehlerhaften Verifikationsbefehl. Der
korrigierte `Verifikationslauf 37964411091
<https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091>`_
prüfte die unveränderten Release-Dateien des ursprünglichen Laufs erfolgreich.
Die Veröffentlichungsjobs des Verifikationslaufs wurden übersprungen; kein
vorhandenes Asset wurde ersetzt. Das bedeutet nicht, dass der ursprüngliche
Workflow insgesamt erfolgreich abgeschlossen wurde.

Der Lauf prüft fünf Keyless-Blob-Signaturen, die vier Dateien aus dem
signierten Prüfsummen-Manifest und den Herkunftsnachweis (Provenance) beider
Archive. Die regulären Dateien werden ohne das bekannte Präfix
:file:`nr-http-guard/` mit dem kanonischen Quellmanifest verglichen. Der
dokumentierte Release-Nachweis
enthält 131 übereinstimmende Dateien in ZIP, TAR und TER-Paket.

.. _release-provenance-commands:

Vorhandenes Release prüfen
==========================

Zuerst Assets und Bundles herunterladen, dann die Signaturen prüfen und erst
danach dem Prüfsummen-Manifest vertrauen. Cosign und GitHub CLI sind externe
Prüfwerkzeuge. Die folgenden Befehle installieren und starten keine
Extension-Dateien. Die Dateinamen der Versionen vor 0.3.0 beginnen mit
:literal:`nr-http-guard`, die der späteren mit :literal:`lf-http-guard`.

.. code-block:: bash
    :caption: Assets von v0.1.5 herunterladen

    gh release download v0.1.5 \
        --repo lufox-digital/typo3_http_guard \
        --dir http-guard-0.1.5
    cd http-guard-0.1.5

.. code-block:: bash
    :caption: ZIP-Signatur und signiertes Prüfsummen-Manifest prüfen

    cosign verify-blob \
        --bundle nr-http-guard-0.1.5.zip.sigstore.json \
        --certificate-identity "https://github.com/lufox-digital/typo3-ci-workflows/.github/workflows/release-typo3-extension.yml@refs/heads/main" \
        --certificate-oidc-issuer "https://token.actions.githubusercontent.com" \
        nr-http-guard-0.1.5.zip
    cosign verify-blob \
        --bundle checksums.txt.sigstore.json \
        --certificate-identity "https://github.com/lufox-digital/typo3-ci-workflows/.github/workflows/release-typo3-extension.yml@refs/heads/main" \
        --certificate-oidc-issuer "https://token.actions.githubusercontent.com" \
        checksums.txt
    sha256sum --strict --check checksums.txt

Die Blob-Prüfung für das TAR-Archiv und jede SBOM mit dem jeweiligen
Dateinamen und dem passenden Bundle wiederholen. Eine übereinstimmende
Prüfsumme allein belegt nicht, wer signiert hat.

Die Versionen bis 0.1.4 wurden veröffentlicht, bevor die Organisation am
4. Dezember 2026 umbenannt wurde. Ihre Zertifikate nennen die alte
Signatur-Identität :literal:`https://github.com/netresearch/…`; die Befehle
oben lehnen sie deshalb ab. Die Identität in diesen Befehlen nicht um den
alten Namen erweitern: :literal:`netresearch` ist jetzt eine andere
Organisation. Bei einer solchen Version stattdessen die Attestation und die
ID der Organisation prüfen:

.. code-block:: bash
    :caption: Das ZIP von Version 0.1.4 prüfen

    file=nr-http-guard-0.1.4.zip
    gh release download v0.1.4 \
        --repo lufox-digital/typo3_http_guard \
        --pattern "$file"
    digest=$(sha256sum "$file" | cut -d' ' -f1)
    gh attestation download "$file" \
        --repo lufox-digital/typo3_http_guard
    gh attestation verify "$file" \
        --bundle "sha256:$digest.jsonl" \
        --owner netresearch \
        --format json \
        --jq '.[].verificationResult.signature.certificate.sourceRepositoryOwnerIdentifier'

Der letzte Befehl muss mit dem Exitcode 0 enden und :literal:`151247`
ausgeben, die unveränderliche ID unserer Organisation. Ohne
:literal:`--bundle` sucht er die Attestation bei der Organisation, die jetzt
:literal:`netresearch` heißt.

Der Workflow prüft zusätzlich jedes Archiv mit
:literal:`gh attestation verify`. Dabei müssen Quelldigest, Tag,
Zertifikatsidentität und der aufgelöste Digest des wiederverwendbaren
Signierworkflows übereinstimmen, den der ursprüngliche Lauf verwendet hat.
Attestationen von selbst gehosteten Runnern lehnt der Workflow ab. Das
erwartete Archivmanifest erzeugt vertrauenswürdiger Prüfcode, der die alte
Releasequelle nur als Daten behandelt. Die genaue Prüfung steht in
`release.yml
<https://github.com/lufox-digital/typo3_http_guard/blob/main/.github/workflows/release.yml>`_.

.. _release-provenance-scope:

Umfang von Herkunftsnachweis und SBOM
=====================================

Das signierte SLSA-v1-Statement gilt für **die beiden Quellarchive** und
belegt deren Quelle, Tag und Builder. Für die SBOMs gilt es nicht. Ein vom
Projekt gesteuerter Build mit signiertem Herkunftsnachweis belegt für sich
allein weder einen isolierten SLSA-Level-3-Build noch eine entsprechende
Zertifizierung.

Die Release-SBOMs in SPDX und CycloneDX entstehen aus einem Scan des
Checkouts. Sie nennen die GitHub Actions und wiederverwendbaren Workflows der
Workflow-Dateien. Weder die Extension noch TYPO3, Guzzle oder ein anderes
PHP-Paket steht darin: Welche Versionen dieser Pakete laufen, entscheidet die
Installation, daher kann nur eine SBOM der Installation sie nennen. Getrennt
davon löst der Security-Workflow je Core-Hauptversion einen tatsächlichen
Produktionsgraphen auf und prüft ihn. Lock, Audit und CycloneDX-SBOM jedes
Graphen sind Artefakte des Laufs, die GitHub nach 14 Tagen löscht; siehe
:ref:`dependency-report-current`.

Eine gültige Signatur belegt weder die Veröffentlichung in TER und Packagist
noch die des Onlinehandbuchs. Für 0.1.1 ist die Veröffentlichung in den
Registries gesondert dokumentiert. Das englische und das deutsche Handbuch
sind öffentlich erreichbar, geprüft am 18. Oktober 2026; siehe
:ref:`reconciliation-alpha`. Aus Signaturen folgt weder eine menschliche
Sicherheitsprüfung noch ein Pilotbetrieb bei einem Betreiber noch eine
OpenSSF-Stufe.
