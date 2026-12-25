# SymconBambuLab

> [!CAUTION]
> **Vor der Installation unbedingt ein Backup des Symcon-Systems erstellen!**

**Deutsch** | [English](README.en.md)

IP-Symcon-Modul für **Bambu Lab 3D-Drucker** (entwickelt für den **H2C**, funktioniert auch mit H2D, X1, P1 und A1).

Das Modul liest den Druckerstatus **lokal im Heimnetz** über MQTT (TLS, Port 8883) direkt vom Drucker – ohne Bambu-Cloud.
Standardmäßig ist es eine **reine Statusanzeige**: Der Drucker bleibt im normalen Cloud-Modus, die **Bambu-Handy-App funktioniert weiter** (auch von unterwegs).

---

## Inhalt

1. [Funktionen](#funktionen)
2. [Voraussetzungen](#voraussetzungen)
3. [Daten vom Drucker ablesen](#daten-vom-drucker-ablesen)
4. [Installation in Symcon](#installation-in-symcon)
5. [Einstellungen der Instanz](#einstellungen-der-instanz)
6. [Variablen](#variablen)
7. [PHP-Befehle](#php-befehle)
8. [Fehlersuche](#fehlersuche)
9. [Optional: Steuern aus Symcon](#optional-steuern-aus-symcon)
10. [Technische Details](#technische-details)
11. [Änderungen](#änderungen)
12. [Entstehung](#entstehung)
13. [Haftungsausschluss](#haftungsausschluss)

---

## Funktionen

- Druckstatus (Bereit, Vorbereitung, Druckt, Pausiert, Fertig, Fehlgeschlagen, Offline)
- Aktueller Arbeitsschritt (z. B. „Bettnivellierung“, „Filamentwechsel“, „Düse reinigen“)
- Fortschritt in %, Restzeit, voraussichtliche Fertigstellungszeit
- Aktuelle Schicht / Gesamtschichten, Name des Druckauftrags
- Temperaturen: beide Düsen des H2C (Ist/Soll), Bett, Kammer
- Lüfterdrehzahlen (Bauteil-, Hilfs-, Kammer-, Heatbreak-Lüfter)
- AMS: Luftfeuchte und Temperatur je Einheit, je Slot Material, Farbe und Restmenge, aktives Filament
- Druckfehler- und HMS-Codes (Health Management System)
- WLAN-Signal, Firmware-Version, Zeitpunkt der letzten Meldung
- Online-Überwachung (Watchdog)

## Voraussetzungen

- IP-Symcon ab Version 6.0 (z. B. auf einer SymBox)
- Bambu-Lab-Drucker im selben Netzwerk wie Symcon
- Seriennummer und LAN-Zugangscode des Druckers

Empfehlung: Im Router eine **feste IP-Adresse** für den Drucker vergeben.

## Daten vom Drucker ablesen

Am Display des Druckers:

| Angabe | Wo zu finden |
| --- | --- |
| IP-Adresse | Einstellungen → Netzwerk / WLAN |
| Zugangscode (8 Zeichen) | Einstellungen → Netzwerk / WLAN (Bereich „LAN only“) |
| Seriennummer | Einstellungen → Gerät |

Den **LAN-only-Modus muss man dafür nicht einschalten** – der Zugangscode wird auch so angezeigt.

> Hinweis: Wird der LAN-only-Modus einmal ein- und wieder ausgeschaltet, kann sich der Zugangscode ändern. Dann den neuen Code in der Instanz eintragen.

## Installation in Symcon

> **Wichtig:** Vor der Installation ein Backup des Symcon-Systems anlegen.

1. Symcon-Konsole öffnen (SymBox: `http://<SymBox-IP>:3777/console`).
2. **Kern Instanzen → Modules** öffnen → **Hinzufügen** → folgende Adresse eintragen:
   ```
   https://github.com/reblade69/SymconBambuLab
   ```
3. Im Objektbaum **„+“ → Instanz** → **BambuLabPrinter** (Hersteller *Bambu Lab*) auswählen.
   Symcon legt dabei automatisch einen **MQTT Client** und einen **Client Socket** an.
4. In der Instanz **IP-Adresse**, **Seriennummer** und **Zugangscode** eintragen → **Übernehmen**.
5. Auf **Verbindung einrichten** klicken.

Erst dieser Klick trägt die Daten in den MQTT Client und den Client Socket ein. Nach wenigen Sekunden sollten die Variablen gefüllt sein. Ändern sich später IP-Adresse, Seriennummer oder Zugangscode, den Knopf nach dem Übernehmen noch einmal drücken.

Hängen an dem MQTT Client oder Client Socket noch andere Instanzen, ändert das Modul dort nichts. Dann der Drucker-Instanz über **Gateway ändern** einen eigenen MQTT Client geben.

**Updates:** Unter *Kern Instanzen → Modules* das Modul auswählen und auf **Aktualisieren** klicken.

## Einstellungen der Instanz

| Einstellung | Standard | Bedeutung |
| --- | --- | --- |
| IP-Adresse des Druckers | – | Adresse des Druckers im Heimnetz (Pflichtfeld) |
| Seriennummer | – | Seriennummer vom Drucker-Display |
| LAN-Zugangscode | – | 8-stelliger Code vom Drucker-Display |
| Nur Statusanzeige | an | Es werden keine Befehle an den Drucker geschickt |
| Vollständigen Status anfordern alle | 300 s | Regelmäßige Komplettabfrage (0 = aus) |
| Offline nach | 120 s | Ohne Meldung in dieser Zeit wird „Online“ auf aus gesetzt |
| AMS-Variablen anlegen | an | Legt Variablen für AMS-Einheiten und Slots an |

## Variablen

| Variable | Typ | Beschreibung |
| --- | --- | --- |
| Online | Boolean | Drucker meldet sich |
| Status | Integer | Bereit / Vorbereitung / Druckt / Pausiert / Fertig / Fehlgeschlagen / Offline |
| Aktueller Schritt | String | Arbeitsschritt des Druckers |
| Fortschritt | Integer | 0–100 % |
| Restzeit | Integer | Minuten |
| Fertig um | Integer | Uhrzeit der voraussichtlichen Fertigstellung |
| Schicht / Schichten gesamt | Integer | Druckfortschritt in Schichten |
| Druckauftrag | String | Name des aktuellen Drucks |
| Geschwindigkeit | Integer | Leise / Standard / Sport / Ludicrous |
| Kammerlicht | Boolean | An / Aus |
| Düse (aktiv) Temperatur / Soll | Float | °C |
| Düse 1 / Düse 2 Temperatur / Soll | Float | °C – beide Düsen des H2C (entstehen beim ersten Statusbericht) |
| Bett Temperatur / Soll | Float | °C |
| Kammer Temperatur | Float | °C |
| Bauteil-, Hilfs-, Kammer-, Heatbreak-Lüfter | Integer | 0–100 % |
| Druckfehler-Code | String | Leer, wenn kein Fehler |
| HMS-Meldungen / HMS-Codes | Integer / String | Anzahl und Codes der Gerätemeldungen |
| WLAN-Signal | Integer | dBm |
| Firmware | String | Firmware-Version des Druckers |
| Letzte Meldung | Integer | Zeitpunkt der letzten Nachricht |
| Aktives Filament | String | z. B. „AMS 1 / Slot 3“ |
| AMS n Luftfeuchte / Temperatur | Integer / Float | je AMS-Einheit |
| AMS n Slot m Material / Farbe / Rest | String / Integer / Integer | je Filament-Slot |

HMS-Codes (z. B. `HMS_0300_0100_0001_0001`) lassen sich im [Bambu Lab Wiki](https://wiki.bambulab.com) nachschlagen.

## PHP-Befehle

```php
BBL_RequestFullStatus($id);   // kompletten Status anfordern
BBL_RequestVersion($id);      // Firmware-Version abfragen
BBL_ConfigureIO($id);         // wie der Knopf „Verbindung einrichten“
```

Beispiel – Benachrichtigung, wenn der Druck fertig ist (Ereignis auf Variable „Status“, Wert = 4):

```php
<?php
WFC_PushNotification(12345, 'Bambu Lab', 'Druck ist fertig!', '', 0);
```

## Fehlersuche

**„Online“ bleibt aus / keine Werte**

1. In der Instanz auf **Verbindung einrichten** klicken, dann auf **Debug** und die Meldungen ansehen.
2. Client Socket prüfen: Host = IP-Adresse des Druckers, Port `8883`, *SSL verwenden* an, *Zertifikat prüfen* aus, *Geöffnet* an.
3. MQTT Client prüfen: Benutzer `bblp`, Passwort = Zugangscode, Abo `device/<Seriennummer>/report` (nicht `#`).
4. Seriennummer und Zugangscode auf Tippfehler prüfen (Groß-/Kleinschreibung beachten).
5. Drucker und SymBox müssen sich gegenseitig erreichen können (gleiches Netz, keine Gast-WLAN-Trennung).

**Verbindung bricht ab, wenn Bambu Studio offen ist**
Der Drucker erlaubt nur eine begrenzte Zahl lokaler MQTT-Verbindungen. Ggf. Bambu Studio schließen oder dort die Verbindung trennen.

**Zweite Düse oder AMS-Variablen fehlen**
Diese Variablen entstehen erst, wenn der Drucker die Daten sendet. In der Instanz auf **Status abfragen** klicken.

## Optional: Steuern aus Symcon

Wer den Drucker aus Symcon steuern will (Pause, Fortsetzen, Abbrechen, Licht, Geschwindigkeit):

1. In der Instanz den Haken **„Nur Statusanzeige“** entfernen.
2. Am Drucker **LAN-only-Modus** und darin den **Entwicklermodus** einschalten.

**Achtung:** Im LAN-only-/Entwicklermodus ist der Drucker nicht mehr mit der Bambu-Cloud verbunden – **die Handy-App funktioniert dann nicht mehr**. Ohne Entwicklermodus nimmt aktuelle Firmware keine Befehle über die lokale Verbindung an.

Zusätzliche Befehle in diesem Modus:

```php
BBL_Pause($id);
BBL_Resume($id);
BBL_Stop($id);
BBL_SetSpeed($id, 2);         // 1 Leise, 2 Standard, 3 Sport, 4 Ludicrous
BBL_SetLight($id, true);
BBL_SendGCode($id, 'M104 S0');
```

## Technische Details

- Verbindung: MQTT über TLS, Port 8883, Benutzer `bblp`, Passwort = LAN-Zugangscode
- Status-Topic: `device/<Seriennummer>/report`
- Befehls-Topic: `device/<Seriennummer>/request`
- Instanzkette in Symcon: `BambuLabPrinter` → `MQTT Client` → `Client Socket (SSL)`
- Temperaturen der H2-Serie werden aus den gepackten Werten (`low16` = Ist, `high16` = Soll) entschlüsselt.
- Kamera (H2C): RTSPS-Stream unter `rtsps://bblp:<Zugangscode>@<IP>:322/streaming/live/1` – nicht Teil des Moduls, lässt sich z. B. über go2rtc einbinden.

## Änderungen

| Version | Änderung |
| --- | --- |
| 1.1.1 | Link zur Dokumentation in `module.json` ergänzt, sonst keine Änderung. |
| 1.1 | Neue Instanzen bekommen einen eigenen MQTT Client. MQTT Client und Client Socket werden nur noch per Knopf **Verbindung einrichten** geändert, und nie, wenn andere Instanzen daran hängen. Bestehende Instanzen laufen unverändert weiter. |
| 1.0 | Erste Version |

## Entstehung

Dieses Modul wurde von Reblade gemeinsam mit **Claude** (KI-Assistent von Anthropic) entwickelt.
Konzept, Tests auf dem eigenen System und Freigabe liegen bei Reblade; große Teile des Codes und der
Dokumentation hat Claude geschrieben.

## Haftungsausschluss

Die Nutzung dieses Moduls erfolgt **auf eigene Gefahr**. Die Software wird „wie besehen“ (*as is*)
bereitgestellt, **ohne jede Gewährleistung oder Garantie**, weder ausdrücklich noch stillschweigend,
insbesondere nicht für Funktionsfähigkeit, Fehlerfreiheit oder Eignung für einen bestimmten Zweck.

Soweit gesetzlich zulässig, übernehmen die Autoren **keine Haftung** für Schäden jeglicher Art, die
aus der Nutzung oder Nichtnutzung des Moduls entstehen – etwa Abstürze, Fehlfunktionen oder Datenverlust in IP-Symcon, fehlgeschlagene Drucke oder Schäden am Drucker. Befehle an den Drucker (z. B. Pause, Stopp, Licht, G-Code) werden ohne weitere Sicherheitsabfrage gesendet; ein 3D-Drucker sollte nie unbeaufsichtigt ferngesteuert werden. Bitte vor der
Installation ein Backup der Symcon-Installation anlegen.

Dies ist kein offizielles Produkt von Bambu Lab, der Symcon GmbH oder von Anthropic.
Alle genannten Marken gehören ihren jeweiligen Inhabern.
