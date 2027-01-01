# Samsung Klima

Symcon-Modul für Samsung-Klimageräte (z. B. WindFree) mit einem kleinen ESP32 am Gerätebus F1/F2. Der ESP läuft mit **ESPHome** und schickt alle Werte per MQTT an Symcon – lokal, ohne Samsung-Cloud und ohne SmartThings-Abo.

**Aktuelle Version:** 1.0 (Build 14)

## Inhalt

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichtung](#3-einrichtung)
4. [Werte](#4-werte)
5. [Steuern](#5-steuern)
6. [Andere Namen in ESPHome](#6-andere-namen-in-esphome)
7. [Externer Raumfühler, externe Energiemessung](#7-externer-raumfühler-externe-energiemessung)
8. [Push-Nachrichten](#8-push-nachrichten)
9. [Betriebszustand, Abschalttimer, Archiv](#9-betriebszustand-abschalttimer-archiv)
10. [Fensterkontakte](#10-fensterkontakte)
11. [Absenkung](#11-absenkung)
12. [Kachel](#12-kachel)
13. [Verbindung mit KNX über connect2KNX](#13-verbindung-mit-knx-über-connect2knx)
14. [PHP-Befehle](#14-php-befehle)
15. [Fehlersuche](#15-fehlersuche)
16. [Lizenz und Markenhinweis](#16-lizenz-und-markenhinweis)

## 1. Funktionsumfang

| Instanz | Hängt an | Aufgabe |
|---|---|---|
| **Samsung Klima Gateway** | MQTT-Server | findet die Klimageräte, zeigt eine Übersicht, verteilt Werte und Befehle |
| **Samsung Klima Konfigurator** | Gateway | listet die gefundenen Klimageräte und legt sie an |
| **Samsung Klima Gerät** | Gateway | ein Klimagerät: Werteliste, Steuerung, Variablen direkt darunter |

- Kein Abfragen: Der ESP sendet von selbst.
- Bis zu 37 Werte je Klimagerät, einzeln wählbar. Archivierte Variablen bleiben auch ohne Haken erhalten.
- Steuern nach Freigabe: Ein/Aus, Betriebsart, Solltemperatur, Lüfterstufe, Lamellen, Voreinstellung (WindFree, Eco …), Trocknen Komfort, automatische Reinigung.
- Erkennt, wenn vom Klimagerät oder vom ESP nichts mehr kommt.
- Zeigt auf Wunsch die Temperatur eines eigenen Raumfühlers und den Verbrauch eines eigenen Zählers (z. B. Shelly).
- Fensterkontakte: Klimagerät aus, herunterregeln oder nur lüften, solange ein Fenster offen ist.
- Absenkung per Schalter, z. B. nachts über einen Wochenplan.
- Kachel für die Visualisierung in drei Designs, zum Anzeigen und Bedienen.
- Push-Nachrichten an Visualisierung oder Pushover.
- Schnittstelle für connect2KNX.

## 2. Voraussetzungen

- Symcon ab 9.1 mit einer MQTT-Server-Instanz
- Samsung-Klimagerät mit NASA-Protokoll am Bus F1/F2
- je Bus ein ESP32 mit RS485 (z. B. M5Stack ATOM Lite mit ATOMIC RS485 Base) und ESPHome mit der Komponente [esphome_samsung_hvac_bus](https://github.com/omerfaruk-aran/esphome_samsung_hvac_bus)
- in ESPHome `mqtt:` mit Symcon als Broker und einem eigenen `topic_prefix` je Gerät

Entwickelt nach der Schnittstelle von AR70F09C1AWNEU und AR70F18C1AWNEU mit ESPHome 2026.8.2.

**Achtung:** Am Klemmblock des Klimageräts liegen 230 V an. Vor dem Öffnen die Sicherung abschalten; im Zweifel den Einbau einer Fachkraft überlassen.

## 3. Einrichtung

### ESP läuft schon

Der ESP sendet bisher z. B. an Home Assistant? Dann in seiner ESPHome-Datei nur MQTT ergänzen und neu installieren:

```yaml
mqtt:
  broker: 192.168.1.10                       # IP-Adresse von Symcon
  username: !secret mqtt_username            # wie im MQTT-Server von Symcon
  password: !secret mqtt_password
  topic_prefix: samsung/klima/eg/wohnzimmer  # je Klimagerät anders
  discovery: false
```

- `climate:` muss in der Datei vorhanden sein. Damit gehen schon Ein/Aus, Betriebsart, Solltemperatur, Lüfter, Lamellen, Voreinstellung und Raumtemperatur.
- Weitere Werte erkennt das Modul an den üblichen Namen. Was fehlt, wählt man im Klimagerät unter **Zuordnung** aus.
- Heißen die Voreinstellungen im ESP anders (im Original „Quiet“ und „Fast“ statt „Leise“ und „Schnellkühlung“), dort auch die Liste „Voreinstellungen“ anpassen.
- Wird Home Assistant nicht mehr benutzt, die Zeile `api:` entfernen. Sonst startet der ESP ohne Verbindung dorthin regelmäßig neu.

### Neu anfangen

1. Hardware: M5Stack ATOM Lite mit ATOMIC RS485 Base, angeschlossen an F1/F2. Wie das geht, zeigt die [Anleitung der Komponente](https://github.com/omerfaruk-aran/esphome_samsung_hvac_bus/blob/main/docs_src/wiki/Hardware-Installation.md).
2. In Symcon eine Instanz **MQTT Server** anlegen (Port 1883), mit Benutzer und Passwort.
3. Die Beispieldatei [docs/samsung-klima.yaml](docs/samsung-klima.yaml) in ESPHome übernehmen. Oben im Block `substitutions` Name, Präfix und die IP-Adresse von Symcon eintragen, WLAN und Passwörter in `secrets.yaml`.
4. Auf den ESP installieren und eine Minute warten. Im Log steht unter „Discovered devices“, welche Adressen am Bus sind. Weichen sie von `20.00.00` (innen) und `10.00.00` (außen) ab, in der Datei ändern und neu installieren.

**Mehrere Innengeräte an einem Außengerät (Multisplit):** Das Modul erkennt je MQTT-Präfix ein Klimagerät. Ein ESP, der mehrere Innengeräte sendet, wird noch nicht unterstützt.

### In Symcon

1. Instanz **Samsung Klima Gateway** anlegen, als Gateway den MQTT-Server wählen.
2. Im Gateway **Konfigurator anlegen** drücken, danach **Konfigurator öffnen**.
3. Klimageräte markieren und erstellen. Den Ort wählt man oben unter „Erstelle neue Instanzen in“.

Ein Klimagerät erscheint, sobald es Klima-Werte sendet oder der MQTT-Server Werte von ihm gespeichert hat. Den Namen schlägt das Modul aus dem Präfix vor (`samsung/klima/eg/wohnzimmer` → „Klima EG Wohnzimmer“). Geräte ohne Instanz, die sich sieben Tage nicht melden, verschwinden wieder aus der Liste.

Von Hand geht es auch: Instanz **Samsung Klima Gerät** anlegen, der Assistent fragt nach dem Klimagerät oder dem MQTT-Präfix.

## 4. Werte

| Bereich | Werte (fett = ab Werk angelegt) |
|---|---|
| Bedienung | **Ein/Aus, Betriebsart, Solltemperatur, Lüfterstufe, Lamellen, Voreinstellung, Trocknen Komfort, Automatische Reinigung** |
| Messwerte | **Raumtemperatur, Luftfeuchtigkeit, Außentemperatur**, Verdampfer Eintritt, Verdampfer Austritt |
| Energie | **Momentanleistung, Energieverbrauch**, Stromstärke, Spannung |
| Gerät | **Verbindung, Letzter Datenempfang, Messwerte veraltet, Fehlercode Außengerät**, Außengerät Betrieb, Außengerät Heizen/Kühlen, ESP gestartet am, ESPHome-Version, IP-Adresse des ESP, WLAN-Signal |
| Nur wenn eingerichtet | **Ausschalten in, Schaltet aus um** (mit freigegebener Steuerung), **Raumtemperatur extern, Leistung extern, Energieverbrauch extern, Fenster offen, Absenkung, Sollwert am Gerät** |

Einmal angelegte Variablen behalten ihre ID, auch wenn die Funktion gerade nicht benutzt wird oder die Steuerung gesperrt ist. Entfernt werden sie nur, wenn man sie in der Liste „Werte“ abwählt. Archivierte bleiben auch dann.

Eine Variable entsteht erst, wenn das Klimagerät den Wert meldet. Codes wie der Fehlercode und der Betrieb des Außengeräts werden so angezeigt, wie sie kommen.

**Veraltete Werte:** Kommt länger als eingestellt (30 Minuten) kein Wert vom Klimagerät, steht „Messwerte veraltet“ auf Ja. Eine Warnung in den Meldungen gibt es nur, solange das Klimagerät an ist. Meldet sich auch der ESP selbst so lange nicht, gilt er als offline – auch wenn sein letzter Status „online“ war.

## 5. Steuern

„Steuerung freigeben“ einschalten und übernehmen. Eine Variable ändert sich erst, wenn das Klimagerät den neuen Wert zurückmeldet. Bleibt das 20 Sekunden aus, steht eine Warnung in den Meldungen.

- **Ein/Aus und Betriebsart sind getrennt:** Die Betriebsart lässt sich auch im ausgeschalteten Zustand wählen und schaltet nicht ein.
- **Voreinstellung und Trocknen Komfort** schließen sich aus.
- Welche Voreinstellung in welcher Betriebsart geht, entscheidet das Klimagerät. Das Modul sperrt nichts. Beim Heizen nahm das getestete Gerät sie an, sobald „Betriebszustand“ auf „Heizt“ stand, das dauert nach dem Einschalten einige Minuten.
- „Turbo“ als Lüfterstufe wird erst angeboten, wenn das Klimagerät sie einmal gemeldet hat.

Zahlen der Variablen für Skripte:

| Variable | Werte |
|---|---|
| Betriebsart | 0 Auto, 1 Kühlen, 2 Entfeuchten, 3 Lüften, 4 Heizen |
| Lüfterstufe | 0 Auto, 1 Niedrig, 2 Mittel, 3 Hoch, 4 Turbo |
| Lamellen | 0 Aus, 1 Vertikal, 2 Horizontal, 3 Beide |
| Voreinstellung | 0 Keine, 1 Sleep, 2 Leise, 3 Schnellkühlung, 6 LongReach, 7 Eco, 9 WindFree, ab 100 eigene Namen (höchstens 156) |

## 6. Andere Namen in ESPHome

Die Namen der Werte legt jeder in ESPHome selbst fest. Das Modul kennt die üblichen deutschen und englischen Namen. Alles andere wählt man im Klimagerät unter **Zuordnung** aus der Liste der gemeldeten Werte aus. Die Voreinstellungen stehen dort so, wie sie in ESPHome heißen.

Ein `select` für die Betriebsart, ein `number` für die Solltemperatur und ein `switch` für Ein/Aus sind empfehlenswert. Fehlen sie, nutzt das Modul die Klima-Entität.

## 7. Externer Raumfühler, externe Energiemessung

**Raumfühler:** Im Klimagerät unter **Externer Raumfühler** eine Temperatur-Variable auswählen. Das Modul legt dann „Raumtemperatur extern“ an und zeigt diese Temperatur im Überblick zuerst. Die Raumtemperatur des Klimageräts bleibt als eigener Wert erhalten. Wählt man den Fühler wieder ab, bleibt „Raumtemperatur extern“ mit dem letzten Wert stehen.

Das ist nur eine Anzeige: Das Klimagerät regelt weiter nach seinem eigenen Fühler, das Modul ändert die Solltemperatur nicht.

**Energiemessung:** Unter **Externe Energiemessung** die Variablen eines Shelly oder eines anderen Zählers auswählen: Leistung in W, Zählerstand in kWh oder Wh, eins davon oder beides. Das Modul legt dann „Leistung extern“ und „Energieverbrauch extern“ an, die Werte des Klimageräts bleiben daneben erhalten. Auch das ist nur eine Anzeige. Der Archiv-Knopf nimmt dann den externen Zähler.

Misst ein Zähler mehrere Klimageräte zusammen, gilt der Wert für alle zusammen, das Modul teilt nichts auf. Dann nur bei einem Klimagerät auswählen, sonst zählt der Verbrauch doppelt.

## 8. Push-Nachrichten

1. Im **Gateway** unter „Benachrichtigungen“ das Ziel wählen: Kachel-Visualisierung, WebFront oder eine Instanz des Moduls „Pushover“. „Test-Push senden“ prüft die Auswahl, auch vor dem Übernehmen.
2. Im **Klimagerät** unter „Meldungen“ einschalten, was als Push kommen soll. Über „Text bearbeiten …“ lassen sich Titel und Text ändern.

| Meldung | Platzhalter |
|---|---|
| ESP offline | {Gerät}, {Grund} |
| Fehler am Außengerät | {Gerät}, {Fehlercode} |
| Befehl nicht übernommen | {Gerät}, {Wert}, {Gesendet}, {Gemeldet} |

Gesendet wird einmal je Vorfall. Dass etwas wieder in Ordnung ist, steht nur in den Meldungen von Symcon.

## 9. Betriebszustand, Abschalttimer, Archiv

**Betriebszustand** zeigt, was das Gerät wirklich tut. „Wartet“ heißt: eingeschaltet, aber der Kompressor steht. „Läuft an“ dauert nach dem Einschalten einige Minuten. Dafür muss ESPHome den Betriebsmodus des Außengeräts melden.

**Ausschalten in** gibt es nur mit freigegebener Steuerung. Wird die Steuerung gesperrt, endet der Timer. Die Variablen bleiben. Er übersteht einen Neustart von Symcon. Wird das Gerät vorher ausgeschaltet, endet er. Ist der ESP im Moment des Ausschaltens offline, versucht es das Modul eine Stunde lang weiter.

**Archiv:** Das Modul speichert selbst keinen Verlauf. Für den Tagesverbrauch muss „Energieverbrauch“ als Zähler archiviert sein, mit eigenem Zähler „Energieverbrauch extern“. Mit dem Kachel-Design „Erweitert“ kommen Raumtemperatur und Solltemperatur dazu. Der Knopf „Benötigte Variablen archivieren“ schaltet das nach einer Rückfrage ein.

## 10. Fensterkontakte

Im Klimagerät unter **Fensterkontakte** die Kontakte eintragen: Ja/Nein-Kontakte in die erste Liste, Drehgriffe mit mehreren Zuständen (z. B. 0 zu, 1 gekippt, 2 offen) in die zweite. „Steuerung freigeben“ muss an sein. „Fenster offen“ zeigt alle Kontakte zusammen.

| Bei offenem Fenster | Nach der Wartezeit | Wenn alle Fenster zu sind |
|---|---|---|
| Ausschalten | aus | wieder an, wenn das Modul ausgeschaltet hat |
| Nur herunterregeln | Heizen mit 16 °C, Kühlen und Entfeuchten mit 30 °C, bei Auto aus | wieder die Solltemperatur |
| Auf Lüften umschalten | lüftet nur | wieder die vorherige Betriebsart |
| Kühlen: Lüften, Heizen: herunterregeln | je nach Betriebsart, bei Auto aus | wie vorher |

- Lüfterstufe und Voreinstellung vergleicht das Modul 10 Sekunden, nachdem das Gerät wieder läuft, und stellt sie zurück, wenn sie sich geändert haben.
- War das Klimagerät aus, bleibt es aus. Wer es bei offenem Fenster von Hand einschaltet oder verstellt, behält das, bis alle Fenster einmal zu waren.
- Läuft der Abschalttimer bei offenem Fenster ab, bleibt das Klimagerät aus.
- Ist der ESP offline, versucht es das Modul jede Minute wieder.
- Wird die Steuerung gesperrt, während ein Fenster offen ist, schaltet das Modul das Klimagerät nicht wieder ein.

## 11. Absenkung

Unter **Absenkung** eintragen, um wie viel Grad. Dann gibt es den Schalter „Absenkung“, z. B. für einen Wochenplan. Beim Heizen wird die Solltemperatur gesenkt, beim Kühlen und Entfeuchten erhöht, immer zwischen 16 und 30 °C. Bei Auto und Lüften passiert nichts.

- „Solltemperatur“ bleibt auf dem normalen Wert, „Sollwert am Gerät“ zeigt, was gerade eingestellt ist.
- Ist das Klimagerät aus, wirkt die Absenkung nach dem Einschalten.
- Bei 0 °C steht „Absenkung“ auf Aus und lässt sich nicht schalten. „Sollwert am Gerät“ ist dann gleich der Solltemperatur.
- Eine Änderung per Fernbedienung oder App rechnet das Modul auf die normale Solltemperatur zurück.

## 12. Kachel

Das Klimagerät hat eine eigene Kachel für die Visualisierung. Das Design wählt man im Klimagerät unter **Kachel**:

| Design | Inhalt |
|---|---|
| **Standard** (ab Werk) | Anlagenbild mit Außengerät und Haus, darunter die Bedienung |
| **Kompakt** | alle wichtigen Werte als Karte, darunter die Bedienung |
| **Erweitert** | wie Kompakt, dazu Raumtemperatur der letzten 24 Stunden, Energie der letzten 7 Tage und Diagnose |

- **Aussehen:** Farben und Schrift kommen von der Visualisierung, hell und dunkel. Ist die Kachel breit genug, stehen Werte und Bedienung nebeneinander. In einer sehr kleinen Kachel stehen nur Raumtemperatur und Zustand.
- **Bedienen** geht nach „Steuerung freigeben“. Eine gewählte Taste blinkt, bis das Klimagerät die Änderung bestätigt. Klappt etwas nicht, steht der Grund unten in der Kachel.
- **Inhalt:** Angezeigt wird nur, was das Klimagerät meldet und was eingerichtet ist. Ein eigener Raumfühler und ein eigener Zähler haben Vorrang vor den Werten des Klimageräts.
- **Verlauf und Energie** kommen nur aus dem Archiv von Symcon. Was dafür fehlt, steht unter **Archiv**, der Knopf dort schaltet es nach einer Rückfrage ein. Ohne Archivierung fehlt der Teil in der Kachel.

Wer lieber die Darstellung von Symcon möchte, stellt sie in der Visualisierung in der Kachel der Instanz um.

## 13. Verbindung mit KNX über connect2KNX

Ist das Modul connect2KNX installiert, wählt man dort im **connect2KNX Device** einfach das Klimagerät aus. Zu jeder Variable ist dann der passende Datentyp vorgeschlagen, nur die Gruppenadressen trägt man selbst ein. Bedienbar vom Bus aus ist, was in Symcon bedienbar ist, also erst nach „Steuerung freigeben“.

- **Schnell einrichten:** Ab connect2KNX Build 258 zeigt das Device gleich die Funktionen der Klimaanlage, z. B. Ein/Aus, Betriebsart, Solltemperatur und Lüfterstufe, je mit einem Feld für die Gruppenadresse.
- **Betriebsart:** connect2KNX übersetzt sie ab Build 214 in die KNX-Betriebsart (20.105) und zurück. Ein- und Ausschalten ist die eigene Variable „Ein/Aus“.
- **Steuerung sperren:** Die Variablen bleiben erhalten, auch Abschalttimer und Absenkung. Die Gruppenadressen in connect2KNX gehen dabei nicht verloren.
- **Lüfterstufe, Lamellen, Voreinstellung, Verbindung, Betriebszustand:** gehen als Zahl auf den Bus. Was die Zahlen bedeuten, steht in connect2KNX im Zahnrad der Zeile.
- **Ausschalten in:** Zeit in Minuten, ab connect2KNX Build 217. Möglich sind 30, 60, 120, 180, 240, 360 und 480, mit 0 endet der Timer.
- **Störung:** Das Modul übergibt den Fehlercode des Außengeräts als Zahl.
- „Letzter Datenempfang“ und „ESP gestartet am“ gibt es für KNX nicht.

Ohne connect2KNX hat das alles keine Wirkung.

## 14. PHP-Befehle

Werte ändern: `RequestAction($VariablenID, $Wert);`

`SKLIMA_CreateConfigurator(int $InstanzID): int` – legt den Konfigurator am Gateway an und liefert seine ID.

`SKLIMAD_GetKNXDescription(int $InstanzID): string` – beschreibt die Variablen eines Klimageräts für connect2KNX (JSON), leer ohne Variablen. Ändert nichts.

## 15. Fehlersuche

- **Kein Klimagerät gefunden:** Broker-Adresse, Benutzer und Passwort in ESPHome prüfen. Im Debug des Gateways erscheinen die Meldungen erkannter Geräte.
- **Wert fehlt:** In der Liste steht „nicht gemeldet“ → unter „Zuordnung“ nachsehen.
- **Update angekommen?** Ganz unten in jedem Formular steht die installierte Version.

## 16. Lizenz und Markenhinweis

CC BY-NC-SA 4.0, siehe [LICENSE](LICENSE). Autor: Peter Chrisben.

Samsung, WindFree und SmartThings sind Marken ihres jeweiligen Inhabers, ebenso ESPHome. Samsung Klima ist ein privates Projekt und steht in keiner Verbindung zum Hersteller oder zum ESPHome-Projekt.
