.. _configuration:

=============
Konfiguration
=============

Die Policy liegt ausschließlich unter
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`.
Sie wird als unveränderlicher Snapshot geladen. Änderungen an
:literal:`HTTP.allowed_hosts` oder Vaults bisherigen Hostlisten erzeugen
keine HTTP-Guard-Endpoint-Freigabe.

Die Beispiele gehören in die Projektkonfiguration, etwa
:file:`config/system/additional.php` oder bei entsprechendem klassischem
Projektlayout in :file:`typo3conf/AdditionalConfiguration.php`.
HTTP Guard bietet keinen Backend-Editor für Sicherheitsfreigaben.

:literal:`http-guard:config-check` nennt in :literal:`policySource`, woher die
Policy stammt: :literal:`EXTCONF.nr_http_guard` oder :literal:`default`, wenn es
dieses Array nicht gibt. Eine Policy an einer anderen Stelle, zum Beispiel
:literal:`EXTENSIONS.nr_http_guard`, oder unter einem Schlüssel mit Tippfehler
wirkt nicht. Ohne Policy an der richtigen Stelle verwendet HTTP Guard die
Standardpolicy. :literal:`config-check` und :literal:`doctor` nennen die falsche
Stelle in der Warnung :literal:`misplacedPolicies`.

Bis zum Ende des Prozesses gilt die Policy, die feststeht, wenn TYPO3 alle
Dateien :file:`ext_localconf.php` geladen hat. Der Guard behält die Policy schon
früher bei, wenn eine Extension dort einen seiner Services benutzt, zum Beispiel
einen Verbindungsclient. Ändert danach eine andere Datei die Policy, stoppt HTTP
Guard TYPO3 mit :literal:`configuration_invalid`, weil seine Entscheidungen
sonst der Policy vor der Änderung folgen würden. TYPO3 lädt die
Projektkonfiguration vor diesen Dateien; dorthin gehören die Policy und die
Log-Writer für die Entscheidungen des Guards.

.. _configuration-example:

Internes Endpoint-Beispiel
=========================

Der Beispielhost und seine Adresse sind durch die konkret genehmigte
Produktionsintegration zu ersetzen. Das Profil wirkt nur für einen Client,
den die vertrauenswürdige Serviceverdrahtung an :literal:`erp-orders` bindet.

.. literalinclude:: _Policy.php
    :language: php
    :caption: Projektkonfiguration für einen gebundenen ERP-Client

Die statische Auflösung ist optional. Ohne sie erfolgt die kontrollierte
DNS-Auflösung. Alle gefundenen IP-Adressen müssen zum erlaubten Netz passen.
Ein gültiger öffentlicher Kandidat neben einem verbotenen privaten Kandidaten
macht die Antwort nicht zulässig.

.. _configuration-schema:

Schema und Validierung
======================

Unbekannte Felder, falsche Typen, ungültige Origins und ungültige CIDRs führen
zu :literal:`configuration_invalid`. Die Meldung nennt die
Option und was erwartet wird, siehe
:ref:`operations-invalid-configuration`. Zeichenketten wie :literal:`"5"` oder
:literal:`"true"` ersetzen keine Integer oder Boolean. :literal:`CONNECT`
ist als Endpoint-Methode verboten. Profil-IDs bestehen aus höchstens 64
ASCII-Zeichen; erlaubt sind Buchstaben, Ziffern, Punkt, Unterstrich und
Bindestrich, beginnend mit Buchstabe oder Ziffer.

Die normalisierte Policy und der SHA-256-Hash der mitgelieferten Adressregeln
bestimmen die Revision. Gleichwertige Schreibweisen werden normalisiert.
Eine geänderte Regeldatei erzeugt eine andere Revision. Zur Verwendung neuer
Revisionen müssen Registry, Engine und Clients neu erzeugt werden; daraus
folgt keine automatische Widerrufsfunktion für alte Worker.

.. toctree::
    :maxdepth: 1

    Options
    Endpoints
