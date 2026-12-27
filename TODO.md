# Tests an der Anlage

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Build 1 und 2 | Einrichten, Werte, Steuern, Raumfühler, Push, App, Neustart | – | ok (22.–26.12.2026) |
| ESP kommt zurück | WLAN des ESP sperren und wieder freigeben: „Verbindung“ wird von selbst Online | nach dem Update | offen (Build 3) |
| Betriebszustand | Heizen: Läuft an, dann Heizt; Soll erreicht: Wartet | nach dem Update | offen (Build 3) |
| Voreinstellungen | Auswahl wechselt mit der Betriebsart, „Schnell“ wirkt | nach dem Update | offen (Build 3) |
| Abschalttimer | 30 Minuten stellen, Gerät geht aus | danach | offen (Build 3) |
| Archiv-Knopf | Rückfrage, danach ✓ und Archiv-Typ „Zähler“ | danach | offen (Build 3) |
| Neustart Symcon | „Verbindung“ kurz „Wird geprüft“, dann Online, keine Offline-Meldung | danach | offen (Build 3) |
| Darstellung | neue Variablen in der Symcon-App | danach | offen (Build 3) |
| connect2KNX: Beschreibung | `SKLIMAD_GetKNXDescription` per Skript abfragen, Text zurückschicken | nach dem Update | offen (Build 6) |
| connect2KNX: Bus | Klimagerät im Device wählen, Betriebsart 20.105 in beide Richtungen | mit KNX-Anlage, connect2KNX ab Build 217 | offen (Build 4) |
| Absenkung | an und aus, Fernbedienung dazwischen | nach dem Update | offen (Build 6) |
| Fensterkontakt | aus/an, Lüften und zurück, Lüfterstufe und Voreinstellung wieder da | nach dem Update | offen (Build 6) |
| Fensterkontakt beim Kühlen | herunterregeln, WindFree nach dem Lüften | im Sommer | offen (Build 6) |
| Abtauen | Zustand „Taut ab“ | bei Frost | offen |
| Fehlercode | Warnung und Push, wenn das Außengerät einen Code meldet | bei Gelegenheit | offen |
| Display | sobald ESPHome „display_light“ hat | später | offen |
| WindFree beim Kühlen | einschalten, bleibt an | im Sommer | offen |

# Nächste Builds

- Kachel (Tagesverbrauch nur aus dem Archiv von Symcon)
- Später: weitere Verbindungswege
