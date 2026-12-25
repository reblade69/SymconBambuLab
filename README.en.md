# SymconBambuLab

> [!CAUTION]
> **Always back up your Symcon system before installing!**

[Deutsch](README.md) | **English**

IP-Symcon module for **Bambu Lab 3D printers** (developed for the **H2C**, also works with H2D, X1, P1 and A1).

The module reads the printer status **locally on your home network** via MQTT (TLS, port 8883) directly from the printer, without the Bambu Cloud.
By default it is a **status display only**: the printer stays in normal cloud mode, so the **Bambu phone app keeps working** (also when you are away from home).

---

## Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Reading the data from the printer](#reading-the-data-from-the-printer)
4. [Installation in Symcon](#installation-in-symcon)
5. [Instance settings](#instance-settings)
6. [Variables](#variables)
7. [PHP commands](#php-commands)
8. [Troubleshooting](#troubleshooting)
9. [Optional: controlling the printer from Symcon](#optional-controlling-the-printer-from-symcon)
10. [Technical details](#technical-details)
11. [Changes](#changes)
12. [Origin](#origin)
13. [Disclaimer](#disclaimer)

---

## Features

- Print status (Ready, Preparing, Printing, Paused, Finished, Failed, Offline)
- Current work step (for example "bed leveling", "filament change", "nozzle cleaning")
- Progress in %, remaining time, estimated finish time
- Current layer / total layers, name of the print job
- Temperatures: both nozzles of the H2C (actual/target), bed, chamber
- Fan speeds (part cooling, auxiliary, chamber, heatbreak fan)
- AMS: humidity and temperature per unit, material, color and remaining amount per slot, active filament
- Print error codes and HMS codes (Health Management System)
- Wi-Fi signal, firmware version, time of the last message
- Online monitoring (watchdog)

## Requirements

- IP-Symcon 6.0 or newer (for example on a SymBox)
- Bambu Lab printer on the same network as Symcon
- Serial number and LAN access code of the printer

Recommendation: assign a **fixed IP address** to the printer in your router.

## Reading the data from the printer

On the printer display:

| Information | Where to find it |
| --- | --- |
| IP address | Settings → Network / Wi-Fi |
| Access code (8 characters) | Settings → Network / Wi-Fi ("LAN only" section) |
| Serial number | Settings → Device |

You **do not have to enable LAN-only mode** for this. The access code is displayed anyway.

> Note: If LAN-only mode is switched on and off again, the access code may change. In that case, enter the new code in the instance.

## Installation in Symcon

> **Important:** Back up your Symcon system before installing.

1. Open the Symcon console (SymBox: `http://<symbox-ip>:3777/console`).
2. Open **Core Instances → Modules** → **Add** → enter the following address:
   ```
   https://github.com/reblade69/SymconBambuLab
   ```
3. In the object tree, choose **"+" → Instance** → select **BambuLabPrinter** (manufacturer *Bambu Lab*).
   Symcon automatically creates an **MQTT Client** and a **Client Socket**.
4. In the instance, enter the **IP address**, the **serial number** and the **access code** → **Apply**.
5. Click **Verbindung einrichten** (set up connection).

Only this click writes the data to the MQTT Client and the Client Socket. After a few seconds, the variables should be filled. If the IP address, serial number or access code changes later, apply and click the button again.

If other instances use the same MQTT Client or Client Socket, the module changes nothing there. In that case, give the printer instance its own MQTT Client via **Change gateway**.

**Updates:** Under *Core Instances → Modules*, select the module and click **Update**.

## Instance settings

| Setting | Default | Meaning |
| --- | --- | --- |
| IP address of the printer | none | Address of the printer on your home network (required) |
| Serial number | none | Serial number from the printer display |
| LAN access code | none | 8-character code from the printer display |
| Status display only | on | No commands are sent to the printer |
| Request full status every | 300 s | Regular full query (0 = off) |
| Offline after | 120 s | If no message arrives within this time, "Online" is set to off |
| Create AMS variables | on | Creates variables for AMS units and slots |

The labels in the instance form are in German.

## Variables

The variable names in Symcon are in German. The English meaning is given below.

| Variable (German) | Type | Description |
| --- | --- | --- |
| Online | Boolean | Printer is reporting |
| Status | Integer | Ready / Preparing / Printing / Paused / Finished / Failed / Offline |
| Aktueller Schritt (current step) | String | Work step of the printer |
| Fortschritt (progress) | Integer | 0–100 % |
| Restzeit (remaining time) | Integer | Minutes |
| Fertig um (finished at) | Integer | Estimated finish time |
| Schicht / Schichten gesamt (layer / total layers) | Integer | Print progress in layers |
| Druckauftrag (print job) | String | Name of the current print |
| Geschwindigkeit (speed) | Integer | Silent / Standard / Sport / Ludicrous |
| Kammerlicht (chamber light) | Boolean | On / Off |
| Düse (aktiv) Temperatur / Soll (active nozzle temperature / target) | Float | °C |
| Düse 1 / Düse 2 Temperatur / Soll (nozzle 1 / nozzle 2) | Float | °C, both nozzles of the H2C (created with the first status report) |
| Bett Temperatur / Soll (bed temperature / target) | Float | °C |
| Kammer Temperatur (chamber temperature) | Float | °C |
| Bauteil-, Hilfs-, Kammer-, Heatbreak-Lüfter (fans) | Integer | 0–100 % |
| Druckfehler-Code (print error code) | String | Empty if there is no error |
| HMS-Meldungen / HMS-Codes (HMS messages / codes) | Integer / String | Number and codes of device messages |
| WLAN-Signal (Wi-Fi signal) | Integer | dBm |
| Firmware | String | Firmware version of the printer |
| Letzte Meldung (last message) | Integer | Time of the last message |
| Aktives Filament (active filament) | String | for example "AMS 1 / Slot 3" |
| AMS n Luftfeuchte / Temperatur (humidity / temperature) | Integer / Float | per AMS unit |
| AMS n Slot m Material / Farbe / Rest (material / color / remaining) | String / Integer / Integer | per filament slot |

HMS codes (for example `HMS_0300_0100_0001_0001`) can be looked up in the [Bambu Lab Wiki](https://wiki.bambulab.com).

## PHP commands

```php
BBL_RequestFullStatus($id);   // request the full status
BBL_RequestVersion($id);      // query the firmware version
BBL_ConfigureIO($id);         // same as the button "Verbindung einrichten"
```

Example: notification when a print is finished (event on the variable "Status", value = 4):

```php
<?php
WFC_PushNotification(12345, 'Bambu Lab', 'Print is finished!', '', 0);
```

## Troubleshooting

**"Online" stays off / no values**

1. In the instance, click **Verbindung einrichten**, then **Debug**, and look at the messages.
2. Check the Client Socket: host = printer IP, port `8883`, *Use SSL* on, *Verify certificate* off, *Open* on.
3. Check the MQTT Client: user `bblp`, password = access code, subscription `device/<serial number>/report` (not `#`).
4. Check the serial number and access code for typing errors (mind upper and lower case).
5. The printer and the SymBox must be able to reach each other (same network, no guest Wi-Fi isolation).

**Connection drops while Bambu Studio is open**
The printer only allows a limited number of local MQTT connections. If necessary, close Bambu Studio or disconnect it from the printer.

**Second nozzle or AMS variables are missing**
These variables are only created once the printer sends the data. In the instance, click **Request status**.

## Optional: controlling the printer from Symcon

If you want to control the printer from Symcon (pause, resume, cancel, light, speed):

1. In the instance, remove the check mark **"Status display only"**.
2. On the printer, enable **LAN-only mode** and inside it the **developer mode**.

**Caution:** In LAN-only/developer mode the printer is no longer connected to the Bambu Cloud, so **the phone app stops working**. Without developer mode, current firmware does not accept commands over the local connection.

Additional commands in this mode:

```php
BBL_Pause($id);
BBL_Resume($id);
BBL_Stop($id);
BBL_SetSpeed($id, 2);         // 1 Silent, 2 Standard, 3 Sport, 4 Ludicrous
BBL_SetLight($id, true);
BBL_SendGCode($id, 'M104 S0');
```

## Technical details

- Connection: MQTT over TLS, port 8883, user `bblp`, password = LAN access code
- Status topic: `device/<serial number>/report`
- Command topic: `device/<serial number>/request`
- Instance chain in Symcon: `BambuLabPrinter` → `MQTT Client` → `Client Socket (SSL)`
- Temperatures of the H2 series are decoded from packed values (`low16` = actual, `high16` = target).
- Camera (H2C): RTSPS stream at `rtsps://bblp:<access code>@<ip>:322/streaming/live/1`. It is not part of the module and can be integrated, for example, via go2rtc.

## Changes

| Version | Change |
| --- | --- |
| 1.1.1 | Added the documentation link to `module.json`, no other change. |
| 1.1 | New instances get their own MQTT Client. MQTT Client and Client Socket are only changed by the button **Verbindung einrichten**, and never if other instances use them. Existing instances keep running unchanged. |
| 1.0 | First version |

## Origin

This module was developed by Reblade together with **Claude** (AI assistant by Anthropic).
Concept, testing on a real system and release are Reblade's; large parts of the code and documentation
were written by Claude.

## Disclaimer

Use this module **at your own risk**. The software is provided "as is", **without warranty of any
kind**, express or implied, including but not limited to the warranties of merchantability, fitness
for a particular purpose and non-infringement.

To the extent permitted by law, the authors accept **no liability** for any damage arising from the
use of, or inability to use, this module – such as crashes, malfunctions or data loss in IP-Symcon, failed prints or damage to the printer. Commands to the printer (e.g. pause, stop, light, G-code) are sent without further confirmation; never control a 3D printer remotely without supervision. Please back up your Symcon installation
before installing.

This is not an official product of Bambu Lab, Symcon GmbH or Anthropic. All trademarks belong to their respective owners.
