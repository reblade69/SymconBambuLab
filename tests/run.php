<?php

declare(strict_types=1);

// Selbsttest ohne Symcon: php tests/run.php
// Prüft, dass „Verbindung einrichten“ nur die eigene Kette 1 (Drucker) -> 5 (MQTT Client) -> 6 (Client Socket) ändert.
class IPSModule
{
    public int $InstanceID = 1;
    public int $status = 102;
    protected function ReadPropertyString($n) { return ['Host' => '192.168.1.5', 'Serial' => 'S1', 'AccessCode' => 'geheim'][$n]; }
    protected function GetStatus() { return $this->status; }
    protected function SendDebug($a, $b, $c) {}
}
$parents = [1 => 5, 5 => 6, 6 => 0, 7 => 0];
$config = [5 => ['UserName' => '', 'Password' => '', 'Subscriptions' => '[{"Topic":"#","QoS":0}]'], 6 => ['Host' => '', 'Port' => 0, 'UseSSL' => false, 'Open' => false]];
$applied = [];
function IPS_GetInstance($id) { return ['ConnectionID' => $GLOBALS['parents'][$id]]; }
function IPS_GetInstanceList() { return array_keys($GLOBALS['parents']); }
function IPS_GetConfiguration($id) { return json_encode($GLOBALS['config'][$id]); }
function IPS_SetProperty($id, $n, $v) { $GLOBALS['config'][$id][$n] = $v; }
function IPS_ApplyChanges($id) { $GLOBALS['applied'][] = $id; }

require __DIR__ . '/../BambuLabPrinter/module.php';

function check(bool $ok, string $name): void
{
    if (!$ok) {
        echo "FEHLER: $name\n";
        exit(1);
    }
}

$m = new BambuLabPrinter();
$parents[7] = 5;
check(!$m->ConfigureIO() && $applied === [], 'mitbenutzter MQTT Client bleibt unverändert');
$parents[7] = 6;
check(!$m->ConfigureIO() && $applied === [], 'mitbenutzter Client Socket bleibt unverändert');
$parents[7] = 0;
$m->status = 201;
check(!$m->ConfigureIO() && $applied === [], 'unvollständige Einstellungen ändern nichts');
$m->status = 102;
check($m->ConfigureIO() && $applied === [6, 5], 'eigene Kette wird eingerichtet');
check($config[6] === ['Host' => '192.168.1.5', 'Port' => 8883, 'UseSSL' => true, 'Open' => true], 'Client Socket');
check($config[5]['Password'] === 'geheim' && json_decode($config[5]['Subscriptions'], true) === [['Topic' => 'device/S1/report', 'QoS' => 0]], 'MQTT Client');
echo "Alle Prüfungen ok\n";
