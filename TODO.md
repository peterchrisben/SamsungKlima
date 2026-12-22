# Tests an der Anlage

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Finden | Gateway anlegen, nach wenigen Minuten vier Klimageräte in der Übersicht | sofort | offen |
| Konfigurator | anlegen, öffnen, alle vier erstellen, Namen und Verbindung ok | sofort | offen |
| Werte | mit der ESPHome-Seite vergleichen; wie schnell sind alle da? | sofort | offen |
| Darstellung | Browser und Symcon-App (kein „Invalid Configuration“) | sofort | offen |
| Assistent | „Samsung Klima Gerät“ von Hand anlegen, Auswahl und Präfix von Hand | sofort | offen |
| Steuern | an EINEM Gerät: Ein/Aus, Betriebsart, Solltemperatur | nach dem Lesen | offen |
| Lüfter, Lamellen, Voreinstellungen | jede Auswahl einmal, Rückmeldung ohne Warnung; WindFree beim Kühlen | nach dem Schalten | offen |
| Trocknen Komfort | an: Voreinstellung springt auf „Keine“; aus: bleibt so | nach dem Schalten | offen |
| ESP stromlos | Status „offline“, danach wieder „online“, keine alten Befehle | nach dem Schalten | offen |
| Neustart Symcon | Werte und Liste sind wieder da | am Ende | offen |

# Nächste Builds

- Externe Raumtemperatur zur Anzeige (ohne Nachführen des Sollwerts), interne bleibt
- Push-Nachrichten, Fensterkontakte, Absenkung, connect2KNX-Schnittstelle
- Verbrauch aus eigenem Zähler (z. B. Shelly Pro EM)
- Später: Display, Kachel, weitere Verbindungswege
