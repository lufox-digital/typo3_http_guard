.. _licenses:

==================
Lizenzen und Daten
==================

.. _licenses-extension:

Extension und Sicherheitskern
=============================

Die eine TYPO3-Extension :literal:`netresearch/nr-http-guard` wird unter
**GPL-2.0-or-later** geliefert. Der vollständige GPLv2-Text befindet sich in
:file:`LICENSE.txt` auf der Extension-Ebene.

Der eingebettete Sicherheitskern unter :file:`Classes/HttpGuard/` wurde unter
der MIT-Lizenz erstellt. Seine Lizenz- und Copyright-Hinweise bleiben
erhalten; der vollständige Text liegt unter :file:`LICENSE-HttpGuard.txt`.
Durch die Zusammenführung entsteht kein zweites veröffentlichtes Paket, und
die Lizenz des Kerns ändert sich nicht. Welche Lizenz für welche Dateien im
Paket gilt, beschreibt :file:`LICENSES.md`.

Laufzeitbibliotheken von Drittanbietern werden nicht nochmals in einem eigenen
Vendor-Verzeichnis gebündelt. Die unterstützte TYPO3-Installation stellt
diese Komponenten bereit; ihre jeweiligen Lizenzhinweise gelten weiter.
Der optionale Patch für nr-vault gehört zum bestehenden GPL-Projekt nr-vault.

.. _licenses-branding:

Lufox-Icon
==========

Das Lufox-Icon unter :file:`Resources/Public/Icons/Extension.svg` wird unter
der Lizenz der Extension, GPL-2.0-or-later, verbreitet. Lufox und sein Logo
sind Marken der Lufox Digital GmbH; die Lizenz gewährt keine Markenrechte.
Versionen bis 0.1.4 enthalten ein anderes Icon unter CC-BY-SA-4.0; dessen
Datei nennt die Lizenz.

.. _licenses-sources:

Adressdaten und Quellen
=======================

Die mitgelieferten Daten unter
:file:`Resources/Private/HttpGuard/data/security-corpus/` enthalten die
abgeleiteten Regeln, den binären Testkorpus und ein Manifest der Quellen.
Dieses hält Abrufdatum, Registerstand, Hash des heruntergeladenen Originals
und Hash der abgeleiteten Regeln getrennt fest. Die primären Register sind die
`IANA IPv4 Special-Purpose Address Registry
<https://www.iana.org/assignments/iana-ipv4-special-registry/iana-ipv4-special-registry.xhtml>`_
und die
`IANA IPv6 Special-Purpose Address Registry
<https://www.iana.org/assignments/iana-ipv6-special-registry/iana-ipv6-special-registry.xhtml>`_.

Weshalb zusätzliche Metadatenadressen gesperrt sind, steht ebenfalls in
diesem Manifest. Die jeweilige Lizenz der Quelle und die Rechte an
aufgezeichnetem Material Dritter bleiben bestehen. `Ursprüngliche
Spezifikationen und ADRs
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/specification/README.md>`_
bleiben in Git-Historie und externem Quellarchiv unverändert erhalten.
Dieses Handbuch ändert ihre ursprünglichen Aussagen nicht nachträglich.

Adressdaten werden mit der Extension versioniert. Ein Update der Regeln
erfordert eine neue Freigabe mit Korpus-, CIDR- und echten Wire-Prüfungen
sowie den Austausch der betroffenen Policy-Snapshots.
