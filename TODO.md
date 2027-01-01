# Tests an der Anlage

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Build 1 und 2 | Einrichten, Werte, Steuern, Raumfühler, Push, App, Neustart | – | ok (22.–26.12.2026) |
| ESP kommt zurück | WLAN des ESP sperren und wieder freigeben: „Verbindung“ wird von selbst Online | nach dem Update | ok, nach 12 s (29.12.2026) |
| Betriebszustand | Heizen: Läuft an, dann Heizt; Soll erreicht: Wartet | nach dem Update | ok (29.12.2026) |
| Voreinstellungen | Auswahl wechselt mit der Betriebsart, „Schnell“ wirkt | nach dem Update | ok beim Heizen, wenn „Heizt“ (29.12.2026); Wechsel der Betriebsart offen |
| Voreinstellung im WebFront | der markierte Eintrag stimmt bei allen Voreinstellungen | nach dem Update | ok (30.12.2026) |
| Abschalttimer | 30 Minuten stellen, Gerät geht aus | danach | ok (29.12.2026) |
| Archiv-Knopf | Rückfrage, danach ✓ und Archiv-Typ „Zähler“ | danach | ok mit Build 8 (29.12.2026) |
| Neustart Symcon | „Verbindung“ kurz „Wird geprüft“, dann Online, keine Offline-Meldung | danach | ok (29.12.2026) |
| Darstellung | neue Variablen in der Symcon-App | danach | ok (30.12.2026) |
| connect2KNX: Beschreibung | `SKLIMAD_GetKNXDescription` per Skript abfragen, Text zurückschicken | nach dem Update | ok (29.12.2026), „Fenster offen“ noch nicht dabei |
| connect2KNX: Schnell einrichten | Klimagerät im Device wählen: Bereich „Schnell einrichten“ zeigt die Funktionen | connect2KNX ab Build 258 | offen (Build 12) |
| connect2KNX: Bus | Klimagerät im Device wählen, Betriebsart 20.105 in beide Richtungen | mit KNX-Anlage, connect2KNX ab Build 217 | offen (Build 4) |
| Absenkung | an und aus, Fernbedienung dazwischen | nach dem Update | ok (29.12.2026) |
| IDs bleiben | Absenkung auf 0 und zurück: „Absenkung“ und „Sollwert am Gerät“ behalten ihre ID | nach dem Update | ok (29.12.2026) |
| Externe Energiemessung | Leistung und Zählerstand eines Shelly auswählen, Werte vergleichen, Archiv-Knopf | nach dem Update | Leistung ok (31.12.2026), Zählerstand offen |
| Fensterkontakt | aus/an, Lüften und zurück, Lüfterstufe und Voreinstellung wieder da | nach dem Update | ok beim Heizen (31.12.2026) |
| Fensterkontakt beim Kühlen | herunterregeln, WindFree nach dem Lüften | im Sommer | offen (Build 6) |
| Kachel: Anzeige | alle drei Designs am Handy und am PC, hell und dunkel, Überschrift verdeckt nichts | nach dem Update | offen (Build 14) |
| Kachel: Bedienung | jede Taste, Solltemperatur mehrmals schnell tippen, Hinweis bei Fehler | nach dem Update | offen (Build 14) |
| Kachel: Archiv | Verlauf und Energie im Design „Erweitert“, Werte mit Symcon vergleichen | nach einem Tag | offen (Build 14) |
| Abtauen | Zustand „Taut ab“ | bei Frost | offen |
| Fehlercode | Warnung und Push, wenn das Außengerät einen Code meldet | bei Gelegenheit | offen |
| Display | sobald ESPHome „display_light“ hat | später | offen |
| WindFree beim Kühlen | einschalten, bleibt an | im Sommer | offen |

# Nächste Builds

- Kachel am Gateway mit allen Klimageräten
- Benachrichtigungen auf den gemeinsamen Aufbau umstellen
- Multisplit: mehrere Innengeräte an einem ESP
- Später: weitere Verbindungswege
