# Tests an der Anlage

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Einrichten | Gateway, Konfigurator, vier Klimageräte | – | ok (Build 1, 22.12.2026) |
| Werte und Steuern | alle Werte und acht Steuerungen an einem Gerät | – | ok (Build 1, 22.12.2026) |
| Schnellkühlung | Text richtig, nur einmal in der Auswahl; aus Symcon einschalten, Gerät übernimmt | nach dem Update | offen (Build 2) |
| Gespeicherte Werte | noch nicht angelegtes Klimagerät erstellen: Trocknen Komfort, Reinigung, Version und IP sofort da | nach dem Update | offen (Build 2) |
| Gateway-Status | nach dem Update „Instanz ist aktiv“ | nach dem Update | offen (Build 2) |
| Raumfühler | Variable wählen, „Raumtemperatur extern“ folgt, Solltemperatur bleibt | danach | offen (Build 2) |
| Push | Test-Push im Gateway, „Test senden“ im Dialog, Pushover | danach | offen (Build 2) |
| Push bei offline | Schalter an, ESP stromlos: eine Nachricht, danach „wieder online“ nur in den Meldungen | danach | offen (Build 2) |
| Fehlercode | Warnung und Push, wenn das Außengerät einen Code meldet | bei Gelegenheit | offen (Build 2) |
| Darstellung | Symcon-App (kein „Invalid Configuration“) | jederzeit | offen |
| Assistent | „Samsung Klima Gerät“ von Hand anlegen | jederzeit | offen |
| WindFree beim Kühlen | einschalten, bleibt an | im Sommer | offen |
| Neustart Symcon | Werte und Liste sind wieder da | am Ende | offen |

# Nächste Builds

- Build 3: Fensterkontakte, Absenkung, connect2KNX-Schnittstelle
- Verbrauch aus eigenem Zähler (z. B. Shelly Pro EM)
- Später: Display, Kachel, weitere Verbindungswege
