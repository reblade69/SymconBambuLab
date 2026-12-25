<?php

declare(strict_types=1);

/**
 * Bambu Lab Drucker (H2C / H2D / X1 / P1 / A1) für IP-Symcon
 *
 * Kommunikation: MQTT über TLS (Port 8883) direkt mit dem Drucker.
 *   Benutzer: bblp, Passwort: LAN-Zugangscode
 *   Status:   device/<Seriennummer>/report
 *   Befehle:  device/<Seriennummer>/request
 *
 * Kette in Symcon: BambuLabPrinter -> MQTT Client -> Client Socket (SSL)
 */
class BambuLabPrinter extends IPSModule
{
    private const MQTT_CLIENT_GUID = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';
    private const MQTT_TX_GUID = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';

    private const STATE_MAP = [
        'OFFLINE' => -1,
        'IDLE'    => 0,
        'PREPARE' => 1,
        'RUNNING' => 2,
        'PAUSE'   => 3,
        'FINISH'  => 4,
        'FAILED'  => 5,
        'SLICING' => 6,
        'INIT'    => 7,
    ];

    private const STAGE_MAP = [
        -1 => 'Leerlauf',
        0  => 'Druckt',
        1  => 'Automatische Bettnivellierung',
        2  => 'Heizbett vorheizen',
        3  => 'XY-Mechanik-Sweep',
        4  => 'Filamentwechsel',
        5  => 'M400-Pause',
        6  => 'Pausiert: Filament leer',
        7  => 'Hotend aufheizen',
        8  => 'Extrusion kalibrieren',
        9  => 'Bettoberfläche scannen',
        10 => 'Erste Schicht prüfen',
        11 => 'Druckplattentyp erkennen',
        12 => 'Micro-Lidar kalibrieren',
        13 => 'Druckkopf referenzieren',
        14 => 'Düsenspitze reinigen',
        15 => 'Extrudertemperatur prüfen',
        16 => 'Pausiert durch Benutzer',
        17 => 'Pausiert: Frontabdeckung',
        18 => 'Micro-Lidar kalibrieren',
        19 => 'Flussrate kalibrieren',
        20 => 'Pausiert: Düsentemperatur-Fehler',
        21 => 'Pausiert: Heizbett-Fehler',
        22 => 'Filament entladen',
        23 => 'Pausiert: Schritt übersprungen',
        24 => 'Filament laden',
        25 => 'Motorgeräusch kalibrieren',
        26 => 'Pausiert: AMS-Verbindung verloren',
        27 => 'Pausiert: Heatbreak-Lüfter zu langsam',
        28 => 'Pausiert: Kammertemperatur-Fehler',
        29 => 'Kammer abkühlen',
        30 => 'Pausiert durch G-Code',
        31 => 'Motorgeräusch-Demo',
        32 => 'Pausiert: Düse mit Filament umwickelt',
        33 => 'Pausiert: Schneidwerk-Fehler',
        34 => 'Pausiert: Fehler erste Schicht',
        35 => 'Pausiert: Düse verstopft',
    ];

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Serial', '');
        $this->RegisterPropertyString('AccessCode', '');
        $this->RegisterPropertyInteger('PushAllInterval', 300);
        $this->RegisterPropertyInteger('WatchdogTimeout', 120);
        $this->RegisterPropertyBoolean('EnableAMS', true);
        $this->RegisterPropertyBoolean('ReadOnly', true);

        $this->RegisterAttributeString('LightNodes', '["chamber_light"]');

        $this->RegisterTimer('PushAll', 0, 'BBL_RequestFullStatus($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Watchdog', 0, 'BBL_Watchdog($_IPS[\'TARGET\']);');

        // Eigener MQTT Client: ConnectParent würde einen fremden, schon vorhandenen Client übernehmen
        $this->RequireParent(self::MQTT_CLIENT_GUID);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);

        $this->registerProfiles();
        $this->registerBaseVariables();

        $serial = trim($this->ReadPropertyString('Serial'));
        $code = trim($this->ReadPropertyString('AccessCode'));
        $host = trim($this->ReadPropertyString('Host'));
        if ($serial === '' || $code === '' || $host === '') {
            $this->SetReceiveDataFilter('.*NOTHING_TO_RECEIVE.*');
            $this->SetTimerInterval('PushAll', 0);
            $this->SetTimerInterval('Watchdog', 0);
            $this->SetStatus(201);
            return;
        }

        // Nur Nachrichten dieses Druckers durchlassen
        $this->SetReceiveDataFilter('.*' . preg_quote($serial, '/') . '.*');

        $this->SetTimerInterval('PushAll', max(0, $this->ReadPropertyInteger('PushAllInterval')) * 1000);
        $this->SetTimerInterval('Watchdog', $this->ReadPropertyInteger('WatchdogTimeout') > 0 ? 15000 : 0);
        $this->SetStatus(102);

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->registerParentStatus();

        if ($this->HasActiveParent()) {
            $this->RequestFullStatus();
            $this->RequestVersion();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->registerParentStatus();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === $this->getParentID() && $Data[0] === IS_ACTIVE) {
                    $this->RequestFullStatus();
                    $this->RequestVersion();
                }
                break;
        }
    }

    public function GetConfigurationForParent()
    {
        // Wird von Symcon für die Konfiguration des MQTT Clients verwendet
        return json_encode([
            'UserName' => 'bblp',
            'Password' => trim($this->ReadPropertyString('AccessCode')),
        ]);
    }

    // ------------------------------------------------------------------
    // Öffentliche Funktionen (BBL_*)
    // ------------------------------------------------------------------

    /**
     * Schreibt Host/Port/SSL/Zugangsdaten in MQTT Client und Client Socket.
     *
     * Hinweis zu den Store-Regeln (Punkt 7 und 13): IPS_SetProperty läuft nur, wenn der Benutzer den Knopf
     * „Verbindung einrichten“ drückt. GetConfigurationForParent erreicht nur den MQTT Client, nicht den Client Socket darüber.
     */
    public function ConfigureIO(): bool
    {
        $mqttID = $this->getParentID();
        if ($mqttID === 0 || $this->GetStatus() !== 102) {
            $this->SendDebug('ConfigureIO', 'Kein MQTT Client verbunden oder Einstellungen unvollständig', 0);
            return false;
        }
        $socketID = IPS_GetInstance($mqttID)['ConnectionID'];
        if ($this->isShared($mqttID) || ($socketID > 0 && $this->isShared($socketID))) {
            $this->SendDebug('ConfigureIO', 'MQTT Client oder Client Socket wird auch von anderen Instanzen genutzt – nicht geändert', 0);
            return false;
        }
        $serial = trim($this->ReadPropertyString('Serial'));
        $code = trim($this->ReadPropertyString('AccessCode'));

        // 1) Client Socket (SSL zum Drucker)
        if ($socketID > 0) {
            $this->applyConfig($socketID, [
                'Host'       => trim($this->ReadPropertyString('Host')),
                'Port'       => 8883,
                'UseSSL'     => true,
                'VerifyPeer' => false,
                'VerifyHost' => false,
                'Open'       => true,
            ]);
        } else {
            $this->SendDebug('ConfigureIO', 'MQTT Client hat keinen Client Socket', 0);
        }

        // 2) MQTT Client (Login + Subscription)
        $wanted = ['UserName' => 'bblp', 'Password' => $code];
        $cfg = json_decode(IPS_GetConfiguration($mqttID), true);
        if (is_array($cfg) && array_key_exists('Subscriptions', $cfg)) {
            $wanted['Subscriptions'] = $this->buildSubscriptions((string) $cfg['Subscriptions'], 'device/' . $serial . '/report');
        }
        $this->applyConfig($mqttID, $wanted);
        return $socketID > 0;
    }

    public function RequestFullStatus(): bool
    {
        return $this->publish(['pushing' => ['sequence_id' => $this->seq(), 'command' => 'pushall', 'version' => 1, 'push_target' => 1]]);
    }

    public function RequestVersion(): bool
    {
        return $this->publish(['info' => ['sequence_id' => $this->seq(), 'command' => 'get_version']]);
    }

    public function Pause(): bool
    {
        return $this->printCommand('pause');
    }

    public function Resume(): bool
    {
        return $this->printCommand('resume');
    }

    public function Stop(): bool
    {
        return $this->printCommand('stop');
    }

    /** 1 = Leise, 2 = Standard, 3 = Sport, 4 = Ludicrous */
    public function SetSpeed(int $Level): bool
    {
        if ($Level < 1 || $Level > 4) {
            trigger_error('Geschwindigkeitsstufe muss 1-4 sein', E_USER_WARNING);
            return false;
        }
        return $this->printCommand('print_speed', (string) $Level);
    }

    public function SetLight(bool $On): bool
    {
        if ($this->ReadPropertyBoolean('ReadOnly')) {
            $this->SendDebug('Befehl', 'Nur-Lesen-Modus aktiv – Licht nicht geschaltet', 0);
            return false;
        }
        $nodes = json_decode($this->ReadAttributeString('LightNodes'), true) ?: ['chamber_light'];
        $ok = true;
        foreach ($nodes as $node) {
            $ok = $this->publish(['system' => [
                'sequence_id'   => $this->seq(),
                'command'       => 'ledctrl',
                'led_node'      => $node,
                'led_mode'      => $On ? 'on' : 'off',
                'led_on_time'   => 500,
                'led_off_time'  => 500,
                'loop_times'    => 0,
                'interval_time' => 0,
            ]]) && $ok;
        }
        return $ok;
    }

    public function SendGCode(string $GCode): bool
    {
        $GCode = rtrim($GCode, "\n") . "\n";
        return $this->printCommand('gcode_line', $GCode);
    }

    public function Watchdog()
    {
        $timeout = $this->ReadPropertyInteger('WatchdogTimeout');
        $last = $this->GetValue('LastUpdate');
        $online = $last > 0 && (time() - $last) <= $timeout;
        $this->setIfChanged('Online', $online);
        if (!$online) {
            $this->setIfChanged('State', -1);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Control':
                switch ((int) $Value) {
                    case 0: $this->Pause(); break;
                    case 1: $this->Resume(); break;
                    case 2: $this->Stop(); break;
                }
                break;
            case 'Speed':
                if ($this->SetSpeed((int) $Value)) {
                    $this->SetValue('Speed', (int) $Value);
                }
                break;
            case 'Light':
                if ($this->SetLight((bool) $Value)) {
                    $this->SetValue('Light', (bool) $Value);
                }
                break;
            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
    }

    // ------------------------------------------------------------------
    // Empfang
    // ------------------------------------------------------------------

    public function ReceiveData($JSONString)
    {
        $buffer = json_decode($JSONString, true);
        if (!is_array($buffer) || !isset($buffer['Topic'], $buffer['Payload'])) {
            return '';
        }
        $serial = trim($this->ReadPropertyString('Serial'));
        if ($buffer['Topic'] !== 'device/' . $serial . '/report') {
            return '';
        }

        $data = $this->decodePayload((string) $buffer['Payload']);
        if ($data === null) {
            $this->SendDebug('ReceiveData', 'Payload nicht lesbar', 0);
            return '';
        }
        $this->SendDebug('Report', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0);

        $this->setIfChanged('Online', true);
        $this->SetValue('LastUpdate', time());

        if (isset($data['print']) && is_array($data['print'])) {
            $this->processPrint($data['print']);
        }
        if (isset($data['info']['module']) && is_array($data['info']['module'])) {
            $this->processVersion($data['info']['module']);
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Verarbeitung
    // ------------------------------------------------------------------

    private function processPrint(array $p): void
    {
        if (isset($p['gcode_state'])) {
            $state = strtoupper((string) $p['gcode_state']);
            if (array_key_exists($state, self::STATE_MAP)) {
                $this->setIfChanged('State', self::STATE_MAP[$state]);
            } else {
                $this->SendDebug('Unbekannter Status', $state, 0);
            }
        }
        if (isset($p['stg_cur'])) {
            $stage = (int) $p['stg_cur'];
            $this->setIfChanged('Stage', self::STAGE_MAP[$stage] ?? ('Schritt ' . $stage));
        }
        if (isset($p['mc_percent'])) {
            $this->setIfChanged('Progress', (int) $p['mc_percent']);
        }
        if (isset($p['mc_remaining_time'])) {
            $min = (int) $p['mc_remaining_time'];
            $this->setIfChanged('RemainingTime', $min);
            $running = in_array($this->GetValue('State'), [1, 2, 3], true);
            $this->setIfChanged('FinishTime', ($running && $min > 0) ? (int) (round((time() + $min * 60) / 60) * 60) : 0);
        }
        if (isset($p['layer_num'])) {
            $this->setIfChanged('Layer', (int) $p['layer_num']);
        }
        if (isset($p['total_layer_num'])) {
            $this->setIfChanged('TotalLayers', (int) $p['total_layer_num']);
        }
        if (isset($p['subtask_name'])) {
            $this->setIfChanged('JobName', (string) $p['subtask_name']);
        }

        // Klassische Temperaturfelder (X1/P1/A1, bei H2 teils zusätzlich)
        foreach ([
            'nozzle_temper'        => 'NozzleTemp',
            'nozzle_target_temper' => 'NozzleTarget',
            'bed_temper'           => 'BedTemp',
            'bed_target_temper'    => 'BedTarget',
            'chamber_temper'       => 'ChamberTemp',
        ] as $key => $ident) {
            if (isset($p[$key]) && is_numeric($p[$key])) {
                $this->setIfChanged($ident, round((float) $p[$key], 1));
            }
        }

        // H2-Serie: Werte im Block "device", Temperaturen gepackt (low16 = Ist, high16 = Soll)
        if (isset($p['device']) && is_array($p['device'])) {
            $this->processDevice($p['device']);
        }

        // Lüfter (0-15 -> %)
        foreach ([
            'cooling_fan_speed'   => 'FanPart',
            'big_fan1_speed'      => 'FanAux',
            'big_fan2_speed'      => 'FanChamber',
            'heatbreak_fan_speed' => 'FanHeatbreak',
        ] as $key => $ident) {
            if (isset($p[$key]) && is_numeric($p[$key])) {
                $this->setIfChanged($ident, (int) round(((int) $p[$key]) / 15 * 100));
            }
        }

        if (isset($p['spd_lvl'])) {
            $this->setIfChanged('Speed', (int) $p['spd_lvl']);
        }
        if (isset($p['lights_report']) && is_array($p['lights_report'])) {
            $nodes = [];
            $on = false;
            foreach ($p['lights_report'] as $l) {
                if (!isset($l['node'])) {
                    continue;
                }
                if (strpos((string) $l['node'], 'chamber_light') === 0) {
                    $nodes[] = (string) $l['node'];
                    $on = $on || (($l['mode'] ?? '') === 'on');
                }
            }
            if ($nodes) {
                $this->WriteAttributeString('LightNodes', json_encode($nodes));
                $this->setIfChanged('Light', $on);
            }
        }
        if (isset($p['wifi_signal'])) {
            $this->setIfChanged('WifiSignal', (int) preg_replace('/[^0-9\-]/', '', (string) $p['wifi_signal']));
        }
        if (isset($p['print_error'])) {
            $err = (int) $p['print_error'];
            $this->setIfChanged('PrintError', $err === 0 ? '' : sprintf('%08X', $err));
        }
        if (isset($p['hms']) && is_array($p['hms'])) {
            $codes = [];
            foreach ($p['hms'] as $h) {
                $attr = (int) ($h['attr'] ?? 0);
                $code = (int) ($h['code'] ?? 0);
                $codes[] = sprintf('HMS_%04X_%04X_%04X_%04X', ($attr >> 16) & 0xFFFF, $attr & 0xFFFF, ($code >> 16) & 0xFFFF, $code & 0xFFFF);
            }
            $this->setIfChanged('HMSCount', count($codes));
            $this->setIfChanged('HMSCodes', implode(', ', $codes));
        }
        if (isset($p['nozzle_diameter'])) {
            $this->setIfChanged('NozzleDiameter', (string) $p['nozzle_diameter']);
        }
        if (isset($p['ams']) && is_array($p['ams']) && $this->ReadPropertyBoolean('EnableAMS')) {
            $this->processAMS($p['ams']);
        }
    }

    private function processDevice(array $d): void
    {
        // Extruder (H2C/H2D: zwei Düsen)
        if (isset($d['extruder']['info']) && is_array($d['extruder']['info'])) {
            foreach ($d['extruder']['info'] as $ex) {
                if (!isset($ex['id'], $ex['temp'])) {
                    continue;
                }
                $id = (int) $ex['id'];
                $n = $id + 1;
                [$cur, $target] = $this->unpackTemp((int) $ex['temp']);
                $this->ensureVar('Nozzle' . $n . 'Temp', 'Düse ' . $n . ' Temperatur (ID ' . $id . ')', 2, 'BBL.Temperature', 40 + $n * 2);
                $this->ensureVar('Nozzle' . $n . 'Target', 'Düse ' . $n . ' Solltemperatur (ID ' . $id . ')', 2, 'BBL.Temperature', 41 + $n * 2);
                $this->setIfChanged('Nozzle' . $n . 'Temp', (float) $cur);
                $this->setIfChanged('Nozzle' . $n . 'Target', (float) $target);
                if (isset($ex['diameter'])) {
                    $this->ensureVar('Nozzle' . $n . 'Diameter', 'Düse ' . $n . ' Durchmesser', 3, '', 46 + $n);
                    $this->setIfChanged('Nozzle' . $n . 'Diameter', (string) $ex['diameter']);
                }
            }
        }
        // Bett
        if (isset($d['bed']['info']['temp']) && is_numeric($d['bed']['info']['temp'])) {
            [$cur, $target] = $this->unpackTemp((int) $d['bed']['info']['temp']);
            $this->setIfChanged('BedTemp', (float) $cur);
            $this->setIfChanged('BedTarget', (float) $target);
        }
        // Kammer
        if (isset($d['ctc']['info']['temp']) && is_numeric($d['ctc']['info']['temp'])) {
            [$cur, $target] = $this->unpackTemp((int) $d['ctc']['info']['temp']);
            $this->setIfChanged('ChamberTemp', (float) $cur);
        }
    }

    private function processAMS(array $ams): void
    {
        if (isset($ams['tray_now'])) {
            $now = (int) $ams['tray_now'];
            $this->setIfChanged('ActiveTray', $now >= 254 ? 'keiner / extern' : sprintf('AMS %d / Slot %d', intdiv($now, 4) + 1, ($now % 4) + 1));
        }
        if (!isset($ams['ams']) || !is_array($ams['ams'])) {
            return;
        }
        foreach ($ams['ams'] as $unit) {
            if (!isset($unit['id'])) {
                continue;
            }
            $u = (int) $unit['id'] + 1;
            $pos = 200 + $u * 20;
            if (isset($unit['humidity_raw']) && is_numeric($unit['humidity_raw'])) {
                $this->ensureVar("AMS{$u}_Humidity", "AMS $u Luftfeuchte", 1, '~Humidity', $pos);
                $this->setIfChanged("AMS{$u}_Humidity", (int) $unit['humidity_raw']);
            } elseif (isset($unit['humidity']) && is_numeric($unit['humidity'])) {
                $this->ensureVar("AMS{$u}_HumidityLevel", "AMS $u Feuchte-Stufe (1=nass … 5=trocken)", 1, '', $pos);
                $this->setIfChanged("AMS{$u}_HumidityLevel", (int) $unit['humidity']);
            }
            if (isset($unit['temp']) && is_numeric($unit['temp'])) {
                $this->ensureVar("AMS{$u}_Temp", "AMS $u Temperatur", 2, 'BBL.Temperature', $pos + 1);
                $this->setIfChanged("AMS{$u}_Temp", round((float) $unit['temp'], 1));
            }
            if (!isset($unit['tray']) || !is_array($unit['tray'])) {
                continue;
            }
            foreach ($unit['tray'] as $tray) {
                if (!isset($tray['id'])) {
                    continue;
                }
                $t = (int) $tray['id'] + 1;
                $base = "AMS{$u}_T{$t}";
                $tp = $pos + 2 + $t * 3;
                $type = trim((string) ($tray['tray_sub_brands'] ?? '')) ?: (string) ($tray['tray_type'] ?? '');
                if (!array_key_exists('tray_type', $tray) && !array_key_exists('tray_color', $tray) && !array_key_exists('remain', $tray)) {
                    // Leerer Slot
                    $type = 'leer';
                }
                $this->ensureVar($base . '_Type', "AMS $u Slot $t Material", 3, '', $tp);
                $this->setIfChanged($base . '_Type', $type === '' ? 'leer' : $type);
                if (isset($tray['tray_color']) && strlen((string) $tray['tray_color']) >= 6) {
                    $this->ensureVar($base . '_Color', "AMS $u Slot $t Farbe", 1, '~HexColor', $tp + 1);
                    $this->setIfChanged($base . '_Color', (int) hexdec(substr((string) $tray['tray_color'], 0, 6)));
                }
                if (isset($tray['remain']) && (int) $tray['remain'] >= 0) {
                    $this->ensureVar($base . '_Remain', "AMS $u Slot $t Rest", 1, '~Intensity.100', $tp + 2);
                    $this->setIfChanged($base . '_Remain', (int) $tray['remain']);
                }
            }
        }
    }

    private function processVersion(array $modules): void
    {
        foreach ($modules as $m) {
            if (($m['name'] ?? '') === 'ota' && isset($m['sw_ver'])) {
                $this->setIfChanged('Firmware', (string) $m['sw_ver']);
            }
        }
    }

    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------

    private function unpackTemp(int $v): array
    {
        return [$v & 0xFFFF, ($v >> 16) & 0xFFFF];
    }

    private function decodePayload(string $payload): ?array
    {
        // Symcon reicht den Payload als UTF-8-kodierte Latin-1-Bytes weiter
        $candidates = [mb_convert_encoding($payload, 'ISO-8859-1', 'UTF-8'), $payload];
        if ($payload !== '' && ctype_xdigit($payload) && strlen($payload) % 2 === 0) {
            $candidates[] = (string) hex2bin($payload);
        }
        foreach ($candidates as $c) {
            $d = json_decode($c, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return null;
    }

    private function printCommand(string $command, ?string $param = null): bool
    {
        if ($this->ReadPropertyBoolean('ReadOnly')) {
            $this->SendDebug('Befehl', 'Nur-Lesen-Modus aktiv – "' . $command . '" nicht gesendet', 0);
            return false;
        }
        $cmd = ['sequence_id' => $this->seq(), 'command' => $command];
        if ($param !== null) {
            $cmd['param'] = $param;
        }
        return $this->publish(['print' => $cmd]);
    }

    private function publish(array $message): bool
    {
        $serial = trim($this->ReadPropertyString('Serial'));
        if ($serial === '' || !$this->HasActiveParent()) {
            $this->SendDebug('Publish', 'Nicht möglich (keine Seriennummer oder keine aktive Verbindung)', 0);
            return false;
        }
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->SendDebug('Publish', $json, 0);
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX_GUID,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => 'device/' . $serial . '/request',
            'Payload'          => mb_convert_encoding($json, 'UTF-8', 'ISO-8859-1'),
        ], JSON_UNESCAPED_SLASHES));
        return true;
    }

    private function seq(): string
    {
        return (string) (time() % 100000);
    }

    private function getParentID(): int
    {
        return (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
    }

    /** Hängt außer dieser Kette noch eine andere Instanz an $id? */
    private function isShared(int $id): bool
    {
        $children = array_filter(IPS_GetInstanceList(), fn ($child) => IPS_GetInstance($child)['ConnectionID'] === $id);
        return count($children) > 1;
    }

    private function registerParentStatus(): void
    {
        foreach ($this->GetMessageList() as $sender => $msgs) {
            if (in_array(IM_CHANGESTATUS, $msgs, true)) {
                $this->UnregisterMessage($sender, IM_CHANGESTATUS);
            }
        }
        $parent = $this->getParentID();
        if ($parent > 0) {
            $this->RegisterMessage($parent, IM_CHANGESTATUS);
        }
    }

    private function applyConfig(int $id, array $wanted): void
    {
        $cfg = json_decode(IPS_GetConfiguration($id), true);
        if (!is_array($cfg)) {
            return;
        }
        $changed = false;
        foreach ($wanted as $key => $value) {
            if (!array_key_exists($key, $cfg)) {
                $this->SendDebug('ConfigureIO', 'Eigenschaft "' . $key . '" gibt es bei #' . $id . ' nicht – bitte manuell prüfen', 0);
                continue;
            }
            if ($cfg[$key] != $value) {
                IPS_SetProperty($id, $key, $value);
                $changed = true;
            }
        }
        if ($changed) {
            $this->SendDebug('ConfigureIO', 'Konfiguration von #' . $id . ' aktualisiert', 0);
            IPS_ApplyChanges($id);
        }
    }

    /** Ersetzt die Abos des MQTT Clients durch das Report-Topic des Druckers (Format wird beibehalten). */
    private function buildSubscriptions(string $current, string $topic): string
    {
        $list = json_decode($current, true);
        if (!is_array($list) || count($list) === 0 || !is_array($list[0])) {
            return json_encode([['Topic' => $topic, 'QoS' => 0]]);
        }
        $template = $list[0];
        foreach (array_keys($template) as $k) {
            if (stripos($k, 'topic') !== false) {
                $template[$k] = $topic;
            }
        }
        return json_encode([$template], JSON_UNESCAPED_SLASHES);
    }

    private function setIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return;
        }
        if (GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function ensureVar(string $ident, string $name, int $type, string $profile, int $pos): void
    {
        if (@$this->GetIDForIdent($ident)) {
            return;
        }
        switch ($type) {
            case 0: $this->RegisterVariableBoolean($ident, $name, $profile, $pos); break;
            case 1: $this->RegisterVariableInteger($ident, $name, $profile, $pos); break;
            case 2: $this->RegisterVariableFloat($ident, $name, $profile, $pos); break;
            default: $this->RegisterVariableString($ident, $name, $profile, $pos); break;
        }
    }

    private function registerBaseVariables(): void
    {
        $this->RegisterVariableBoolean('Online', 'Online', '~Alert.Reversed', 1);
        $this->RegisterVariableInteger('State', 'Status', 'BBL.State', 2);
        $this->RegisterVariableString('Stage', 'Aktueller Schritt', '', 3);
        $this->RegisterVariableInteger('Progress', 'Fortschritt', '~Intensity.100', 4);
        $this->RegisterVariableInteger('RemainingTime', 'Restzeit', 'BBL.Minutes', 5);
        $this->RegisterVariableInteger('FinishTime', 'Fertig um', '~UnixTimestampTime', 6);
        $this->RegisterVariableInteger('Layer', 'Schicht', '', 7);
        $this->RegisterVariableInteger('TotalLayers', 'Schichten gesamt', '', 8);
        $this->RegisterVariableString('JobName', 'Druckauftrag', '', 9);

        $readOnly = $this->ReadPropertyBoolean('ReadOnly');
        $this->MaintainVariable('Control', 'Steuerung', 1, 'BBL.Control', 10, !$readOnly);
        $this->RegisterVariableInteger('Speed', 'Geschwindigkeit', 'BBL.Speed', 11);
        $this->RegisterVariableBoolean('Light', 'Kammerlicht', '~Switch', 12);
        foreach (['Control', 'Speed', 'Light'] as $ident) {
            if (!@$this->GetIDForIdent($ident)) {
                continue;
            }
            if ($readOnly) {
                $this->DisableAction($ident);
            } else {
                $this->EnableAction($ident);
            }
        }

        $this->RegisterVariableFloat('NozzleTemp', 'Düse (aktiv) Temperatur', 'BBL.Temperature', 30);
        $this->RegisterVariableFloat('NozzleTarget', 'Düse (aktiv) Solltemperatur', 'BBL.Temperature', 31);
        $this->RegisterVariableFloat('BedTemp', 'Bett Temperatur', 'BBL.Temperature', 32);
        $this->RegisterVariableFloat('BedTarget', 'Bett Solltemperatur', 'BBL.Temperature', 33);
        $this->RegisterVariableFloat('ChamberTemp', 'Kammer Temperatur', 'BBL.Temperature', 34);
        $this->RegisterVariableString('NozzleDiameter', 'Düsendurchmesser', '', 35);

        $this->RegisterVariableInteger('FanPart', 'Bauteillüfter', '~Intensity.100', 60);
        $this->RegisterVariableInteger('FanAux', 'Hilfslüfter', '~Intensity.100', 61);
        $this->RegisterVariableInteger('FanChamber', 'Kammerlüfter', '~Intensity.100', 62);
        $this->RegisterVariableInteger('FanHeatbreak', 'Heatbreak-Lüfter', '~Intensity.100', 63);

        $this->RegisterVariableString('PrintError', 'Druckfehler-Code', '', 80);
        $this->RegisterVariableInteger('HMSCount', 'HMS-Meldungen', '', 81);
        $this->RegisterVariableString('HMSCodes', 'HMS-Codes', '', 82);
        $this->RegisterVariableInteger('WifiSignal', 'WLAN-Signal', 'BBL.dBm', 90);
        $this->RegisterVariableString('Firmware', 'Firmware', '', 91);
        $this->RegisterVariableInteger('LastUpdate', 'Letzte Meldung', '~UnixTimestamp', 92);

        if ($this->ReadPropertyBoolean('EnableAMS')) {
            $this->RegisterVariableString('ActiveTray', 'Aktives Filament', '', 200);
        }
    }

    private function registerProfiles(): void
    {
        $this->createProfile('BBL.State', 1, '', '', 0, [
            [-1, 'Offline', '', 0x808080],
            [0, 'Bereit', '', 0x00A000],
            [1, 'Vorbereitung', '', 0xFFA500],
            [2, 'Druckt', '', 0x0080FF],
            [3, 'Pausiert', '', 0xFFD700],
            [4, 'Fertig', '', 0x00C000],
            [5, 'Fehlgeschlagen', '', 0xFF0000],
            [6, 'Slicing', '', 0xFFA500],
            [7, 'Initialisierung', '', 0x808080],
        ]);
        $this->createProfile('BBL.Control', 1, '', '', 0, [
            [0, 'Pause', 'Sleep', 0xFFD700],
            [1, 'Fortsetzen', 'Script', 0x00A000],
            [2, 'Abbrechen', 'Cross', 0xFF0000],
        ]);
        $this->createProfile('BBL.Speed', 1, '', '', 0, [
            [1, 'Leise', '', -1],
            [2, 'Standard', '', -1],
            [3, 'Sport', '', -1],
            [4, 'Ludicrous', '', -1],
        ]);
        $this->createProfile('BBL.Temperature', 2, '', ' °C', 1, []);
        $this->createProfile('BBL.Minutes', 1, '', ' min', 0, []);
        $this->createProfile('BBL.dBm', 1, '', ' dBm', 0, []);
    }

    private function createProfile(string $name, int $type, string $prefix, string $suffix, int $digits, array $assoc): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type === 2) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        foreach ($assoc as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], $a[3]);
        }
    }
}
