# Samsung Klima

Symcon-Modul für Samsung-Klimageräte (z. B. WindFree) mit einem kleinen ESP32 am Gerätebus F1/F2. Der ESP läuft mit **ESPHome** und schickt alle Werte per MQTT an Symcon – lokal, ohne Samsung-Cloud und ohne SmartThings-Abo.

**Aktuelle Version:** 1.0 (Build 4)

## Inhalt

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichtung](#3-einrichtung)
4. [Werte](#4-werte)
5. [Steuern](#5-steuern)
6. [Andere Namen in ESPHome](#6-andere-namen-in-esphome)
7. [Externer Raumfühler](#7-externer-raumfühler)
8. [Push-Nachrichten](#8-push-nachrichten)
9. [Betriebszustand, Abschalttimer, Archiv](#9-betriebszustand-abschalttimer-archiv)
10. [Verbindung mit KNX über connect2KNX](#10-verbindung-mit-knx-über-connect2knx)
11. [PHP-Befehle](#11-php-befehle)
12. [Fehlersuche](#12-fehlersuche)
13. [Lizenz und Markenhinweis](#13-lizenz-und-markenhinweis)

## 1. Funktionsumfang

| Instanz | Hängt an | Aufgabe |
|---|---|---|
| **Samsung Klima Gateway** | MQTT-Server | findet die Klimageräte, zeigt eine Übersicht, verteilt Werte und Befehle |
| **Samsung Klima Konfigurator** | Gateway | listet die gefundenen Klimageräte und legt sie an |
| **Samsung Klima Gerät** | Gateway | ein Klimagerät: Werteliste, Steuerung, Variablen direkt darunter |

- Kein Abfragen: Der ESP sendet von selbst.
- Bis zu 32 Werte je Klimagerät, einzeln wählbar. Archivierte Variablen bleiben auch ohne Haken erhalten.
- Steuern nach Freigabe: Ein/Aus, Betriebsart, Solltemperatur, Lüfterstufe, Lamellen, Voreinstellung (WindFree, Eco …), Trocknen Komfort, automatische Reinigung.
- Erkennt, wenn vom Klimagerät oder vom ESP nichts mehr kommt.
- Zeigt auf Wunsch die Temperatur eines eigenen Raumfühlers.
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

Eine Variable entsteht erst, wenn das Klimagerät den Wert meldet. Codes wie der Fehlercode und der Betrieb des Außengeräts werden so angezeigt, wie sie kommen.

**Veraltete Werte:** Kommt länger als eingestellt (30 Minuten) kein Wert vom Klimagerät, steht „Messwerte veraltet“ auf Ja. Eine Warnung in den Meldungen gibt es nur, solange das Klimagerät an ist. Meldet sich auch der ESP selbst so lange nicht, gilt er als offline – auch wenn sein letzter Status „online“ war.

## 5. Steuern

„Steuerung freigeben“ einschalten und übernehmen. Eine Variable ändert sich erst, wenn das Klimagerät den neuen Wert zurückmeldet. Bleibt das 20 Sekunden aus, steht eine Warnung in den Meldungen.

- **Ein/Aus und Betriebsart sind getrennt:** Die Betriebsart lässt sich auch im ausgeschalteten Zustand wählen und schaltet nicht ein.
- **Voreinstellung und Trocknen Komfort** schließen sich aus.
- Welche Voreinstellung in welcher Betriebsart geht, entscheidet das Klimagerät. Das Modul sperrt nichts.
- „Turbo“ als Lüfterstufe wird erst angeboten, wenn das Klimagerät sie einmal gemeldet hat.

Zahlen der Variablen für Skripte:

| Variable | Werte |
|---|---|
| Betriebsart | 0 Auto, 1 Kühlen, 2 Entfeuchten, 3 Lüften, 4 Heizen |
| Lüfterstufe | 0 Auto, 1 Niedrig, 2 Mittel, 3 Hoch, 4 Turbo |
| Lamellen | 0 Aus, 1 Vertikal, 2 Horizontal, 3 Beide |
| Voreinstellung | 0 Keine, 1 Sleep, 2 Leise, 3 Schnellkühlung, 6 LongReach, 7 Eco, 9 WindFree, ab 100 eigene Namen |

## 6. Andere Namen in ESPHome

Die Namen der Werte legt jeder in ESPHome selbst fest. Das Modul kennt die üblichen deutschen und englischen Namen. Alles andere wählt man im Klimagerät unter **Zuordnung** aus der Liste der gemeldeten Werte aus. Die Voreinstellungen stehen dort so, wie sie in ESPHome heißen.

Ein `select` für die Betriebsart, ein `number` für die Solltemperatur und ein `switch` für Ein/Aus sind empfehlenswert. Fehlen sie, nutzt das Modul die Klima-Entität.

## 7. Externer Raumfühler

Im Klimagerät unter **Externer Raumfühler** eine Temperatur-Variable auswählen. Das Modul legt dann „Raumtemperatur extern“ an und zeigt diese Temperatur im Überblick zuerst. Die Raumtemperatur des Klimageräts bleibt als eigener Wert erhalten.

Das ist nur eine Anzeige: Das Klimagerät regelt weiter nach seinem eigenen Fühler, das Modul ändert die Solltemperatur nicht.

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

**Ausschalten in** gibt es nur mit freigegebener Steuerung. Der Timer übersteht einen Neustart von Symcon. Wird das Gerät vorher ausgeschaltet, endet er. Ist der ESP im Moment des Ausschaltens offline, versucht es das Modul eine Stunde lang weiter.

**Archiv:** Das Modul speichert selbst keinen Verlauf. Für den Tagesverbrauch muss „Energieverbrauch“ als Zähler archiviert sein. Der Knopf „Benötigte Variablen archivieren“ schaltet das nach einer Rückfrage ein.

## 10. Verbindung mit KNX über connect2KNX

Ist das Modul connect2KNX installiert, wählt man dort im **connect2KNX Device** einfach das Klimagerät aus. Zu jeder Variable ist dann der passende Datentyp vorgeschlagen, nur die Gruppenadressen trägt man selbst ein. Bedienbar vom Bus aus ist, was in Symcon bedienbar ist, also erst nach „Steuerung freigeben“.

- **Betriebsart:** connect2KNX übersetzt sie ab Build 214 in die KNX-Betriebsart (20.105) und zurück. Ein- und Ausschalten ist die eigene Variable „Ein/Aus“.
- **Lüfterstufe, Lamellen, Voreinstellung, Verbindung, Betriebszustand:** gehen als Zahl auf den Bus. Was die Zahlen bedeuten, steht in connect2KNX im Zahnrad der Zeile.
- **Ausschalten in:** in Minuten (30 bis 240). 6 Stunden sind auf dem Bus die 6, 8 Stunden die 8, weil dort nur Zahlen bis 255 gehen.
- „Letzter Datenempfang“ und „ESP gestartet am“ gibt es für KNX nicht.

Ohne connect2KNX hat das alles keine Wirkung.

## 11. PHP-Befehle

Werte ändern: `RequestAction($VariablenID, $Wert);`

`SKLIMA_CreateConfigurator(int $InstanzID): int` – legt den Konfigurator am Gateway an und liefert seine ID.

`SKLIMAD_GetKNXDescription(int $InstanzID): string` – beschreibt die Variablen eines Klimageräts für connect2KNX (JSON), leer ohne Variablen. Ändert nichts.

## 12. Fehlersuche

- **Kein Klimagerät gefunden:** Broker-Adresse, Benutzer und Passwort in ESPHome prüfen. Im Debug des Gateways erscheinen die Meldungen erkannter Geräte.
- **Wert fehlt:** In der Liste steht „nicht gemeldet“ → unter „Zuordnung“ nachsehen.
- **Update angekommen?** Ganz unten in jedem Formular steht die installierte Version.

## 13. Lizenz und Markenhinweis

CC BY-NC-SA 4.0, siehe [LICENSE](LICENSE). Autor: Peter Chrisben.

Samsung, WindFree und SmartThings sind Marken ihres jeweiligen Inhabers, ebenso ESPHome. Samsung Klima ist ein privates Projekt und steht in keiner Verbindung zum Hersteller oder zum ESPHome-Projekt.
