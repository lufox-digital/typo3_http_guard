.. _control-center-risk:

========================
Einstufung und Zuordnung
========================

Jeder Policy-Verstoß, jede Extension und jedes Ziel hat eine Einstufung. Sie
sagt, was zuerst zu prüfen ist, und beruht nur auf den aufgezeichneten
Entscheidungen. Die Liste :guilabel:`Profile` zeigt stattdessen einen Status.

Eine Zeile hat die Einstufung ihres schwersten Grundes. Sie ist höher, wenn
mindestens eine solche Anfrage gesendet wurde, was im Modus observe geschieht,
als wenn alle blockiert wurden. Die Details einer Extension oder eines Ziels
nennen jeden Grund mit der Zahl seiner Anfragen.

.. list-table:: Einstufung je Grund
    :header-rows: 1

    *   - Grund im Modul
        - Aufgezeichnet als
        - Alle blockiert
        - Mindestens eine gesendet
    *   - Cloud-Metadaten-Adresse
        - :literal:`address_forbidden`, Adressklasse
          :literal:`metadata_hard_deny` oder :literal:`platform_hard_deny`
        - Hoch
        - Kritisch
    *   - DNS-Antwort enthält eine verbotene Adresse
        - :literal:`address_forbidden`, Adressklasse :literal:`mixed`. Die
          Entscheidung nennt nicht, welche Adresse verboten war; es kann eine
          Metadaten-Adresse sein.
        - Hoch
        - Kritisch
    *   - Dieser Server selbst (localhost)
        - :literal:`address_forbidden`, Adressklasse :literal:`loopback` oder
          :literal:`unspecified_or_this_network`
        - Mittel
        - Hoch
    *   - Interne Netzadresse
        - :literal:`address_forbidden`, Adressklasse :literal:`link_local`,
          :literal:`private_ipv4`, :literal:`unique_local_ipv6` oder
          :literal:`shared_cgnat`
        - Mittel
        - Hoch
    *   - Jeder andere Verstoß
        - Alle übrigen Ursachencodes und Adressklassen, siehe
          :ref:`operations-reasons`
        - Niedrig
        - Mittel
    *   - Unverschlüsselte Anfragen (http://, ftp://, tcp://)
        - Erlaubte oder gesendete Anfragen mit dem Schema :literal:`http`,
          :literal:`ftp` oder :literal:`tcp`
        - –
        - Mittel
    *   - Anfragen über ein Profil mit überfälligem Review
        - Das Datum :literal:`reviewAfter` des Profils ist vorbei
        - –
        - Niedrig
    *   - Viele verschiedene Ziele
        - Mindestens 20 aufgezeichnete Ziele
        - –
        - Niedrig
    *   - HTTP-Anfragen an einen anderen Port als 80 oder 443
        - Erlaubte oder gesendete Anfragen mit dem Schema :literal:`http` oder
          :literal:`https` und einem anderen Port. Der Port eines
          Verbindungsprofils ist kein Hinweis: Die Policy nennt ihn.
        - –
        - Niedrig

Eine Zeile ohne einen dieser Gründe ist „Unauffällig“.

So ist eine Einstufung zu lesen:

*   Eine blockierte Anfrage hat den Server nicht verlassen. Anders ist es, wenn
    ein Redirect, ein SSH-Host-Schlüssel oder eine FTP-Antwort abgelehnt wurde:
    Dann war der Guard schon mit einem erlaubten Server verbunden und hat dessen
    Antwort abgelehnt.
*   Eine hohe Einstufung mit blockierten Anfragen bedeutet, dass Code eine
    verbotene Adresse erreichen wollte: wegen eines Angriffs über eine Eingabe,
    einer falschen URL oder eines fehlenden Profils. Das Modul kann diese Fälle
    nicht unterscheiden.
*   Trotzdem gesendete Anfragen sind vor dem Wechsel zum Modus enforce zu
    klären, denn dann blockiert der Guard sie. Die Schritte stehen unter
    :ref:`operations-rollout`.
*   Eine Anfrage ohne Profil ist kein Verstoß und erhöht die Einstufung nicht.
    Der Filter :guilabel:`Ohne Profil` listet solche Anfragen auf.
*   Die Einstufungen stehen fest in
    :file:`Classes/Analysis/RiskAssessor.php`. Sie lassen sich nicht
    konfigurieren.

.. _control-center-attribution:

Zu welcher Extension eine Anfrage gehört
========================================

Das Modul nennt den Code, der den HTTP-Client aufgerufen oder ein
Verbindungsprofil verwendet hat. Dafür liest der Guard den Aufrufstapel von PHP,
höchstens 64 Ebenen tief, und übergeht den HTTP-Code selbst: diese Extension,
Guzzle, die PSR-HTTP-Pakete, die HTTP-Klassen des TYPO3 Core und
:php:`GeneralUtility::getUrl()`. Der erste verbleibende Aufrufer zählt:

*   die TYPO3-Extension, die die Datei enthält;
*   sonst das Composer-Paket unterhalb von :file:`vendor/`;
*   sonst „Projektcode“.

Verwendet eine Extension oder Projektcode eine Composer-Bibliothek, zählt deren
Anfrage für die Extension oder den Projektcode. Das Paket selbst erscheint nur,
wenn der Aufrufstapel keines von beiden enthält. Bleibt nur HTTP-Code übrig, ist
der Aufrufer „Unbekannter Aufrufer“.

In diesen Fällen ist die Zuordnung falsch oder grob:

*   Extension B nutzt einen API-Dienst der Extension A: Die Anfragen zählen für
    A, weil A den HTTP-Client aufruft.
*   Asynchrone Anfragen können für den Code zählen, der auf die Antwort wartet.
*   Code in :file:`config/` und anderen Projektdateien wird nicht
    unterschieden.
*   Ein Aufrufstapel mit mehr als 64 Ebenen kann enden, bevor die Extension
    erreicht ist.
