# Changelog

## Version 1.0

### Build 14 (01.01.2027)

#### Neu
- Kachel für die Visualisierung, zum Anzeigen und Bedienen, in drei Designs: Standard, Kompakt und Erweitert. Auswahl im Klimagerät unter „Kachel“.
- Design „Erweitert“ mit Raumtemperatur der letzten 24 Stunden und Energie der letzten 7 Tage, beides aus dem Archiv von Symcon.

#### Geändert
- Abschnitt „Archiv“ nennt alle Variablen, die das gewählte Design braucht. Der Knopf archiviert sie zusammen nach einer Rückfrage.

### Build 13 (01.01.2027)

#### Geändert
- Die Beispieldatei für den ESP liegt jetzt unter `docs/samsung-klima.yaml`. Der Ordner `esphome` entfällt, der Module Store lässt ihn nicht zu. Am Modul selbst ändert sich nichts.

### Build 12 (31.12.2026)

#### Neu
- connect2KNX ab Build 258: Das Klimagerät erscheint dort im Bereich „Schnell einrichten“.

#### Geändert
- Schnittstelle für connect2KNX: Neun Variablen haben jetzt eine eigene Rolle für Klimaanlagen: Ein/Aus, Lüfterstufe, Lamellen, Voreinstellung, Raumtemperatur, Außentemperatur, Betriebszustand, Fenster offen und Fehlercode. An den Variablen selbst ändert sich nichts.

### Build 11 (29.12.2026)

#### Behoben
- WebFront: Bei „Voreinstellung“ war der falsche Eintrag markiert, z. B. „Schnell“ statt „Eco“. Die Auswahl ist jetzt nach Nummern sortiert.

### Build 10 (29.12.2026)

#### Neu
- Externe Energiemessung: Leistung und Zählerstand eines Shelly oder eines anderen Zählers auswählen. Neue Werte „Leistung extern“ und „Energieverbrauch extern“, auch für connect2KNX.
- Der Archiv-Knopf nimmt den externen Zähler, wenn einer gewählt ist.

### Build 9 (29.12.2026)

#### Behoben
- Voreinstellungen mit anderen Namen im ESP: Heißt sie dort „Quiet“ statt „Leise“, sendet das Modul jetzt den Namen, den der ESP zuletzt gemeldet hat.

#### Dokumentation
- Einrichtung des ESP: was bei einem vorhandenen ESP zu ergänzen ist, dazu eine Beispieldatei zum Kopieren (`esphome/samsung-klima.yaml`).

### Build 8 (29.12.2026)

#### Geändert
- „Absenkung“, „Sollwert am Gerät“, „Fenster offen“ und „Raumtemperatur extern“ behalten ihre ID, auch wenn die Funktion gerade nicht benutzt wird. Entfernt werden sie nur noch über die Liste „Werte“.
- Bei einer Absenkung um 0 °C ist der Schalter „Absenkung“ nicht bedienbar.

### Build 7 (29.12.2026)

#### Behoben
- Archiv-Knopf: „Energieverbrauch“ wurde als „Standard“ statt als „Zähler“ archiviert, dazu kam die Warnung „Diese Variable wird nicht geloggt“. Wer den Knopf vorher schon benutzt hat, stellt den Typ einmal im Archiv von Symcon um.

### Build 6 (27.12.2026)

#### Neu
- Fensterkontakte: Bei offenem Fenster nach einer Wartezeit ausschalten, herunterregeln oder nur lüften, danach wie vorher.
- Absenkung: Schalter, der die Solltemperatur um eine einstellbare Gradzahl senkt (beim Kühlen erhöht).
- Neue Werte „Absenkung“, „Sollwert am Gerät“ und „Fenster offen“, auch für connect2KNX.

#### Geändert
- Wird die Steuerung gesperrt, bleiben „Ausschalten in“ und „Schaltet aus um“ mit ihrer ID erhalten.
- connect2KNX: „Ausschalten in“ wird als Dauer in Minuten angegeben (ab connect2KNX Build 217). Auf dem Bus ändert sich nichts.
- Höchstens 156 eigene Voreinstellungen, damit jede Nummer auf den KNX-Bus passt.

#### Behoben
- Eine archivierte, abgewählte Variable blieb nach dem Sperren der Steuerung bedienbar.

### Build 5 (27.12.2026)

#### Geändert
- connect2KNX: „Ausschalten in“ geht als Zeit in Minuten (7.006) auf den Bus, auch 360 und 480. Die Ersatzzahlen 6 und 8 entfallen. Wer die Variable mit Build 4 schon mit einer Gruppenadresse verbunden hat, stellt den Datentyp in connect2KNX und in der ETS um.

### Build 4 (27.12.2026)

#### Neu
- Schnittstelle für connect2KNX: Wählt man ein Klimagerät im connect2KNX Device, ist je Variable gleich der passende KNX-Datentyp vorgeschlagen. Die Betriebsart wird ab connect2KNX Build 214 in beide Richtungen auf den KNX-Standard übersetzt.

#### Dokumentation
- Neuer Abschnitt „Verbindung mit KNX über connect2KNX“.

### Build 3 (27.12.2026)

#### Neu
- Betriebszustand: Aus, Wartet, Läuft an, Heizt, Kühlt, Entfeuchtet, Lüftet, Taut ab. Zeigt, ob der Kompressor wirklich arbeitet.
- Abschalttimer „Ausschalten in“ (30 Minuten bis 8 Stunden) mit „Schaltet aus um“.
- Voreinstellungen: Es werden nur die angeboten, die zur Betriebsart passen (abschaltbar).
- Archiv: zeigt, was archiviert sein muss, und schaltet es per Knopf nach Rückfrage ein.
- Displaybeleuchtung, sobald ESPHome einen Schalter dafür meldet.

#### Geändert
- „Verbindung“ kennt drei Zustände: Online, Offline und nach einem Neustart „Wird geprüft“. Die Variable ist jetzt eine Zahl und wird dafür einmal neu angelegt (neue ID).
- „Schnellkühlung“ heißt „Schnell“, weil sie auch beim Heizen wirkt. In ESPHome ist nichts zu ändern.
- „Undefined“ beim Außengerät heißt „keine Angabe“.

#### Behoben
- „Verbindung“ blieb auf Offline, wenn der MQTT-Server das alte „offline“ erst nach der Rückkehr des ESP meldete.
- Nach einem Neustart von Symcon sprang „Verbindung“ kurz auf Offline, im ungünstigen Fall mit falscher Meldung.

### Build 2 (22.12.2026)

#### Neu
- Klimagerät: externer Raumfühler. Eine eigene Temperatur-Variable auswählen, sie erscheint als „Raumtemperatur extern“, im Überblick und in der Übersicht des Gateways. Nur Anzeige, die Solltemperatur bleibt unverändert.
- Push-Nachrichten bei ESP offline, Fehler am Außengerät und nicht übernommenem Befehl, je Klimagerät einschaltbar (ab Werk aus) und mit eigenem Text.
- Gateway: Ziele für Push-Nachrichten (Kachel-Visualisierung, WebFront oder Pushover) mit Test.
- Meldung in Symcon, wenn das Außengerät einen Fehlercode meldet und wenn er wieder weg ist.

#### Geändert
- Das Gateway holt beim Verbinden und bei neuen Klimageräten die Werte, die der MQTT-Server gespeichert hat. Trocknen Komfort, Automatische Reinigung, ESPHome-Version und IP-Adresse sind damit gleich da.
- Eine ungültige Auswahl nennt jetzt die möglichen Werte.

#### Behoben
- Umlaute in Voreinstellungen („Schnellkühlung“) wurden falsch angezeigt und gesendet.
- Das Gateway zeigte nach dem Anlegen bis zu einer Minute „Keine Verbindung zum MQTT-Server“, obwohl es verbunden war.

### Build 1 (22.12.2026)

#### Neu
- Gateway am MQTT-Server: findet Samsung-Klimageräte mit ESPHome von selbst, Übersicht mit Zustand, Raum, Soll und Leistung.
- Konfigurator: gefundene Klimageräte anlegen, Namensvorschlag aus dem MQTT-Präfix.
- Klimagerät: 27 Werte einzeln wählbar, Archiv-Schutz, Steuerung nach Freigabe mit Rückmeldung vom Gerät, Zuordnung für andere Namen in ESPHome, Assistent beim Anlegen von Hand.
- Überwachung: letzter Datenempfang, veraltete Messwerte, ESP offline oder stumm.
