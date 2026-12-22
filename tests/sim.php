<?php

declare(strict_types=1);

/*
 * Simulation of the Samsung Klima modules without Symcon: php tests/sim.php [-v]
 * Topics and values as in the interface documentation of the first test system (four AR70F…C1AWNEU,
 * ESPHome 2026.8.2, December 2026).
 */

require __DIR__ . '/SymconStubs.php';

$root = dirname(__DIR__);
Stub::$echoDebug = in_array('-v', $argv, true);
$german = [];
foreach (['Gateway', 'Configurator', 'Device'] as $name) {
    Stub::LoadLocale("$root/SamsungKlima$name");
    $german += Stub::$translations;
    Stub::LoadModule("$root/SamsungKlima$name");
}
Stub::$translations = $german;

$passed = $failed = 0;
function check(string $what, bool $ok, $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo "FEHLER: $what (" . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) . ')' . PHP_EOL;
    }
}
function vid(int $inst, string $ident): int { return (int) @IPS_GetObjectIDByIdent($ident, $inst); }
function val(int $inst, string $ident) { return ($id = vid($inst, $ident)) ? GetValue($id) : '(fehlt)'; }
function display(int $inst, string $ident): array { return Stub::$objects[vid($inst, $ident)]['profile']; }
function receive(int $gw, string $topic, string $payload): void
{
    $json = json_encode(['DataID' => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}', 'PacketType' => 3, 'QualityOfService' => 0, 'Retain' => true, 'Topic' => $topic, 'Payload' => $payload]);
    if (preg_match('/^' . Stub::$instances[$gw]->__receiveFilter() . '$/', $json)) { // like Symcon, slashes escaped as \/
        Stub::$instances[$gw]->ReceiveData($json);
    } else {
        Stub::Log("[FILTER] $topic");
    }
}
function form(int $inst): array { return json_decode(Stub::$instances[$inst]->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR); }
function item($node, string $name): ?array
{
    foreach (is_array($node) ? $node : [] as $child) {
        if (is_array($child)) {
            if (($child['name'] ?? '') === $name) {
                return $child;
            }
            if (($found = item($child, $name)) !== null) {
                return $found;
            }
        }
    }
    return null;
}
function logs(string $text): int { return count(array_filter(Stub::$log, fn($l) => str_contains($l, '[LOG') && str_contains($l, $text))); }
function sent(int $gw): array
{
    $all = array_map(fn($j) => json_decode($j, true), Stub::$instances[$gw]->sentToParent);
    Stub::$instances[$gw]->sentToParent = [];
    return $all;
}
function setProp(int $id, string $name, $value): void { IPS_SetProperty($id, $name, $value); IPS_ApplyChanges($id); }
function buffer(int $id, string $name, ?string $value = null): string
{
    return (function () use ($name, $value) {
        if ($value !== null) {
            $this->SetBuffer($name, $value);
        }
        $this->data = $this->data ?? null;
        return $this->GetBuffer($name);
    })->call(Stub::$instances[$id]);
}
/** Moves the last data of the air conditioner into the past. */
function age(int $dev, int $seconds): void
{
    $data = json_decode(buffer($dev, 'Data'), true);
    $data['Values']['_data'] = time() - $seconds;
    buffer($dev, 'Data', json_encode($data));
    (function () { $this->data = null; })->bindTo(Stub::$instances[$dev], SamsungKlimaDevice::class)();
}
function failure(callable $work): string
{
    try {
        $work();
    } catch (Exception $e) {
        return $e->getMessage();
    }
    return '';
}

const VALUES = [
    'sensor/uptime/state' => '491101', 'sensor/wlan_rssi/state' => '-70', 'sensor/wlan_ssid/state' => 'Netz', 'sensor/ip-adresse/state' => '192.168.20.60',
    'sensor/esphome_version/state' => '2026.8.2 (config hash 0x58739a0f, built 2026-09-01 14:57:57 +0200)',
    'climate/klimaanlage/current_temperature/state' => '21', 'climate/klimaanlage/target_temperature/state' => '27', 'climate/klimaanlage/mode/state' => 'off',
    'climate/klimaanlage/fan_mode/state' => 'auto', 'climate/klimaanlage/swing_mode/state' => 'off', 'climate/klimaanlage/preset/state' => 'none',
    'number/solltemperatur/state' => '27.000000', 'select/betriebsmodus/state' => 'Cool', 'switch/power/state' => 'OFF',
    'switch/automatische_reinigung/state' => 'OFF', 'switch/trocknen_komfort/state' => 'OFF',
    'sensor/raumtemperatur/state' => '21.4', 'sensor/luftfeuchtigkeit/state' => '38', 'sensor/verdampfer_eintritt/state' => '21.1', 'sensor/verdampfer_austritt/state' => '20.7',
    'sensor/au__entemperatur/state' => '5.7', 'sensor/au__enger__t_betriebsmodus/state' => 'OP_STOP', 'sensor/au__enger__t_heiz-k__hlstatus/state' => 'Cool',
    'sensor/momentanleistung/state' => '0.0', 'sensor/energieverbrauch/state' => '42.625', 'sensor/stromst__rke/state' => '0.00', 'sensor/spannung/state' => '220.0',
    'sensor/fehlercode_au__enger__t/state' => '0', 'light/status_led/state' => '{"state":"OFF"}'
];
const EG = 'samsung/klima/eg/wohnzimmer';
function burst(int $gw, string $prefix, array $change = []): void
{
    receive($gw, "$prefix/status", 'online');
    foreach ($change + VALUES as $topic => $payload) {
        receive($gw, "$prefix/$topic", $payload);
    }
}

// ---------------------------------------------------------------- finding
$gw = Stub::CreateInstance('SamsungKlimaGateway');
check('Gateway aktiv', IPS_GetInstance($gw)['InstanceStatus'] === 102);
check('Ohne Geräte: Hinweis', str_contains(form($gw)['elements'][0]['caption'], 'warte auf Meldungen'));
receive($gw, 'zigbee/lampe/sensor/helligkeit/state', '5');
receive($gw, 'esp/bad/status', 'online');
receive($gw, EG . '/debug', '[D][sensor] x');
check('Debug-Log bleibt draußen', count(array_filter(Stub::$log, fn($l) => str_starts_with($l, '[FILTER]'))) === 1);
check('Andere ESPHome-Geräte zählen nicht', count(item(form($gw), 'Devices')['values']) === 0);
foreach (['eg/wohnzimmer', 'eg/schlafzimmer', 'dg/wohnzimmer', 'dg/schlafzimmer'] as $room) {
    burst($gw, "samsung/klima/$room", $room === 'eg/schlafzimmer' ? ['switch/power/state' => 'ON', 'select/betriebsmodus/state' => 'Heat', 'sensor/momentanleistung/state' => '410.2'] : []);
}
receive($gw, 'samsung/klima/dg/schlafzimmer/status', 'offline');
$rows = item(form($gw), 'Devices')['values'];
check('Vier Klimageräte gefunden', count($rows) === 4, $rows);
check('Zeile EG Wohnzimmer', $rows[3] === ['Name' => 'Klima EG Wohnzimmer', 'Connection' => 'Online', 'State' => 'Aus', 'Room' => '21,4 °C', 'Target' => '27 °C', 'Power' => '0 W', 'Instance' => 'noch nicht'], $rows[3]);
check('Zeile heizt', $rows[2]['State'] === 'Heizen' && $rows[2]['Power'] === '410 W', $rows[2]);
check('Offline ohne alte Werte', $rows[0]['Connection'] === 'Offline' && $rows[0]['Room'] === '–', $rows[0]);
check('Überblick', str_contains(form($gw)['elements'][0]['caption'], '4 Klimageräte gefunden  ·  3 online'), form($gw)['elements'][0]['caption']);

// ---------------------------------------------------------------- configurator
check('Knopf „anlegen“, nicht „öffnen“', item(form($gw), 'CreateConfigurator') !== null && item(form($gw), 'OpenConfigurator') === null);
$cfg = SKLIMA_CreateConfigurator($gw);
check('Konfigurator am Gateway', IPS_GetInstance($cfg)['ConnectionID'] === $gw && IPS_GetName($cfg) === 'Samsung Klima Konfigurator');
check('Zweiter Aufruf legt keinen neuen an', SKLIMA_CreateConfigurator($gw) === $cfg);
check('Danach „öffnen“', item(form($gw), 'OpenConfigurator')['objectID'] === $cfg && item(form($gw), 'CreateConfigurator') === null);
$rows = item(form($cfg), 'Devices')['values'];
check('Konfigurator listet vier', count($rows) === 4 && $rows[3]['create']['configuration'] === ['Topic' => EG] && $rows[3]['create']['name'] === 'Klima EG Wohnzimmer' && !isset($rows[3]['create']['location']), $rows);
$dev = Stub::CreateInstance('SamsungKlimaDevice', $rows[3]['create']['configuration'], 0, $gw);
IPS_SetName($dev, $rows[3]['create']['name']);
check('Danach mit InstanzID', item(form($cfg), 'Devices')['values'][3]['instanceID'] === $dev && str_contains(form($cfg)['actions'][0]['caption'], 'gefunden: 4, angelegt: 1'));
check('Übersicht zeigt Instanz', item(form($gw), 'Devices')['values'][3]['Instance'] === "angelegt ($dev)");

// ---------------------------------------------------------------- values
check('Status aktiv', IPS_GetInstance($dev)['InstanceStatus'] === 102);
$count = count(array_filter(Stub::$objects, fn($o) => $o['type'] === 'variable' && $o['parent'] === $dev));
check('Grundauswahl 17 Variablen', $count === 17, (string) $count);
foreach (['Power' => false, 'Mode' => 1, 'Target' => 27.0, 'Fan' => 0, 'Swing' => 0, 'Preset' => 0, 'DryComfort' => false, 'Clean' => false, 'Room' => 21.4, 'Humidity' => 38.0,
    'Outside' => 5.7, 'PowerNow' => 0.0, 'Energy' => 42.625, 'Online' => true, 'Stale' => false, 'ErrorCode' => 0] as $ident => $want) {
    check("Wert $ident", val($dev, $ident) === $want, val($dev, $ident));
}
check('Auch Startwerte 0 geschrieben', IPS_GetVariable(vid($dev, 'PowerNow'))['VariableUpdated'] > 0 && IPS_GetVariable(vid($dev, 'Power'))['VariableUpdated'] > 0);
check('Letzter Datenempfang', abs(val($dev, 'LastData') - time()) < 5);
check('Ohne Freigabe keine Aktion', Stub::$objects[vid($dev, 'Power')]['action'] === 0 && display($dev, 'Mode')['PRESENTATION'] === VARIABLE_PRESENTATION_VALUE_PRESENTATION);
check('Betriebsart als Text', GetValueFormatted(vid($dev, 'Mode')) === 'Kühlen');
$f = form($dev);
check('Überblick Gerät', str_contains($f['elements'][0]['caption'], '● Verbunden  ·  Aus  ·  Raum 21,4 °C  ·  Soll 27 °C  ·  letzte Daten'), $f['elements'][0]['caption']);
check('Panel Werte', item($f, 'ValuesPanel')['caption'] === 'Werte – 17 von 27 angelegt', item($f, 'ValuesPanel')['caption']);
check('Zuordnung alles erkannt', item($f, 'MappingPanel')['caption'] === 'Zuordnung – alles erkannt', item($f, 'MappingPanel')['caption']);
check('Assistent bleibt zu', item($f, 'SetupWizard')['visible'] === false && item($f, 'StartSetup') === null);
check('Versionszeile am Ende', str_starts_with(end($f['actions'])['caption'], 'Samsung Klima 1.0 (Build 1) vom 22.12.2026'), end($f['actions'])['caption']);
IPS_RequestAction($dev, 'Select', 'all');
$all = json_decode(Stub::$instances[$dev]->__formFields()['Values']['values'], true);
check('Knopf „Alle“', count($all) === 27 && !in_array(false, array_column($all, 'Show'), true));
setProp($dev, 'Values', json_encode(array_map(fn($r) => ['Show' => true, 'Ident' => $r['Ident']], $all)));
check('Version mit Build-Datum', val($dev, 'Version') === '2026.8.2 (gebaut 01.09.2026 14:57)', val($dev, 'Version'));
check('ESP gestartet am', abs(val($dev, 'Started') - (time() - 491101)) < 5);
check('IP, Signal', val($dev, 'Address') === '192.168.20.60' && val($dev, 'Signal') === -70);
check('Außengerät Heizen/Kühlen übersetzt', val($dev, 'OutdoorHeat') === 'Kühlen' && val($dev, 'OutdoorMode') === 'OP_STOP');
$started = val($dev, 'Started');
receive($gw, EG . '/sensor/uptime/state', '491150');
check('Start springt nicht', val($dev, 'Started') === $started);
receive($gw, EG . '/sensor/uptime/state', '10');
check('Neustart des ESP erkannt', abs(val($dev, 'Started') - time()) < 15);
receive($gw, EG . '/sensor/raumtemperatur/state', 'nan');
check('NaN ist keine 0', val($dev, 'Room') === 21.4);
receive($gw, EG . '/sensor/raumtemperatur/state', '22.5');
check('Neuer Wert kommt an', val($dev, 'Room') === 22.5);
IPS_RequestAction($dev, 'Details', 'Outside');
check('Details', str_contains(Stub::$instances[$dev]->__formFields()['Details']['caption'], EG . '/sensor/au__entemperatur/state  ·  gemeldet: 5.7'));

Stub::$archived[vid($dev, 'Voltage')] = true;
setProp($dev, 'Values', json_encode([['Show' => false, 'Ident' => 'Voltage'], ['Show' => false, 'Ident' => 'EvaIn']]));
check('Archivierte Variable bleibt', vid($dev, 'Voltage') > 0 && vid($dev, 'EvaIn') === 0);

// ---------------------------------------------------------------- control
check('Ohne Freigabe abgelehnt', str_contains(failure(fn() => IPS_RequestAction($dev, 'Power', true)), 'nicht freigegeben'));
setProp($dev, 'AllowControl', true);
check('Schalter, Auswahl, Schieberegler', display($dev, 'Power')['PRESENTATION'] === VARIABLE_PRESENTATION_SWITCH && display($dev, 'Mode')['PRESENTATION'] === VARIABLE_PRESENTATION_ENUMERATION && display($dev, 'Target')['MAX'] === 30.0);
check('Aktion liegt an der Instanz', Stub::$objects[vid($dev, 'Preset')]['action'] === $dev && Stub::$objects[vid($dev, 'Room')]['action'] === 0);
check('Turbo erst nach Meldung', !str_contains(display($dev, 'Fan')['OPTIONS'], 'Turbo'));
sent($gw);
$expect = [
    ['Power', true, 'switch/power', 'ON'], ['Mode', 4, 'select/betriebsmodus', 'Heat'], ['Target', 22.0, 'number/solltemperatur', '22'],
    ['Fan', 2, 'climate/klimaanlage/fan_mode', 'middle'], ['Swing', 3, 'climate/klimaanlage/swing_mode', 'both'], ['Preset', 9, 'climate/klimaanlage/preset', 'WindFree'],
    ['DryComfort', true, 'switch/trocknen_komfort', 'ON'], ['Clean', true, 'switch/automatische_reinigung', 'ON']
];
foreach ($expect as [$ident, $value, $path, $payload]) {
    $old = val($dev, $ident);
    RequestAction(vid($dev, $ident), $value);
    $out = sent($gw);
    check("Befehl $ident", count($out) === 1 && $out[0]['Topic'] === EG . "/$path/command" && $out[0]['Payload'] === $payload && $out[0]['Retain'] === false, $out);
    check("$ident wartet auf Bestätigung", val($dev, $ident) === $old);
}
receive($gw, EG . '/switch/power/state', 'ON');
receive($gw, EG . '/select/betriebsmodus/state', 'Heat');
receive($gw, EG . '/number/solltemperatur/state', '22.000000');
receive($gw, EG . '/climate/klimaanlage/fan_mode/state', 'middle');
receive($gw, EG . '/climate/klimaanlage/swing_mode/state', 'both');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'WindFree');
check('Bestätigt', val($dev, 'Power') === true && val($dev, 'Mode') === 4 && val($dev, 'Target') === 22.0 && val($dev, 'Fan') === 2 && val($dev, 'Swing') === 3 && val($dev, 'Preset') === 9);
check('Klima-Modus „off“ ändert Betriebsart nicht', (receive($gw, EG . '/climate/klimaanlage/mode/state', 'off') ?? true) && val($dev, 'Mode') === 4);
receive($gw, EG . '/switch/trocknen_komfort/state', 'ON');
check('Trocknen Komfort beendet Voreinstellung', val($dev, 'DryComfort') === true && val($dev, 'Preset') === 0);
receive($gw, EG . '/switch/trocknen_komfort/state', 'OFF');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'eco');
check('Preset klein geschrieben (Standard von ESPHome)', val($dev, 'Preset') === 7);
$pending = json_decode(buffer($dev, 'Pending'), true);
check('Offen nur Reinigung', array_keys($pending) === ['Clean'], $pending);
$pending['Clean']['time'] -= 60;
buffer($dev, 'Pending', json_encode($pending));
Stub::FireTimer($dev, 'Verify');
check('Warnung, wenn nicht übernommen', logs('hat „Automatische Reinigung“ nicht übernommen: gesendet Ein, gemeldet Aus') === 1);
check('Prüf-Timer aus', Stub::$instances[$dev]->__timers()['Verify']['interval'] === 0);
check('Sollwert außerhalb', str_contains(failure(fn() => IPS_RequestAction($dev, 'Target', 35)), 'zwischen 16 und 30'));
check('Unbekannte Auswahl', failure(fn() => IPS_RequestAction($dev, 'Mode', 9)) === 'Diese Auswahl gibt es nicht.');
receive($gw, EG . '/climate/klimaanlage/fan_mode/state', 'Turbo');
check('Turbo gemeldet → Auswahl', val($dev, 'Fan') === 4 && str_contains(display($dev, 'Fan')['OPTIONS'], 'Turbo'));
receive($gw, EG . '/climate/klimaanlage/preset/state', 'LongReach');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Party');
check('Neue Voreinstellung ergänzt', val($dev, 'Preset') === 100 && GetValueFormatted(vid($dev, 'Preset')) === 'Party' && str_contains(display($dev, 'Preset')['OPTIONS'], 'LongReach'), val($dev, 'Preset'));
receive($gw, EG . '/climate/klimaanlage/fan_mode/state', 'medium');
receive($gw, EG . '/climate/klimaanlage/fan_mode/state', 'low');
sent($gw);
RequestAction(vid($dev, 'Fan'), 2);
check('Neuere Komponente: medium', sent($gw)[0]['Payload'] === 'medium');

// ---------------------------------------------------------------- offline and outdated
receive($gw, EG . '/status', 'offline');
check('Offline', val($dev, 'Online') === false && IPS_GetInstance($dev)['InstanceStatus'] === 202 && logs('ist offline') === 1);
check('Befehl bei offline abgelehnt', failure(fn() => IPS_RequestAction($dev, 'Power', false)) === 'Der ESP des Klimageräts ist offline.');
receive($gw, EG . '/status', 'online');
check('Wieder online', val($dev, 'Online') === true && IPS_GetInstance($dev)['InstanceStatus'] === 102 && logs('ist wieder online') === 1);
age($dev, 1900);
receive($gw, EG . '/sensor/wlan_rssi/state', '-71');
Stub::FireTimer($dev, 'Check');
Stub::FireTimer($dev, 'Check');
check('Veraltet trotz ESP-Werten, eine Warnung', val($dev, 'Stale') === true && logs('seit mehr als 30 Minuten keine Werte') === 1);
receive($gw, EG . '/sensor/raumtemperatur/state', '22.6');
check('Wieder frisch', val($dev, 'Stale') === false && logs('sendet wieder Werte') === 1);
receive($gw, EG . '/switch/power/state', 'OFF');
age($dev, 1900);
Stub::FireTimer($dev, 'Check');
check('Ausgeschaltet: veraltet ohne Warnung', val($dev, 'Stale') === true && logs('seit mehr als 30 Minuten keine Werte') === 1);
receive($gw, EG . '/sensor/raumtemperatur/state', '22.7');
$data = json_decode(buffer($dev, 'Data'), true);
$data['Values']['_data'] = $data['Values']['_any'] = time() - 1900;
buffer($dev, 'Data', json_encode($data));
(function () { $this->data = null; })->bindTo(Stub::$instances[$dev], SamsungKlimaDevice::class)();
Stub::FireTimer($dev, 'Check');
Stub::FireTimer($dev, 'Check');
check('ESP stumm trotz „online“: offline mit einer Warnung', val($dev, 'Online') === false && IPS_GetInstance($dev)['InstanceStatus'] === 202 && logs('kam seit mehr als 30 Minuten keine Meldung') === 1);
receive($gw, EG . '/sensor/uptime/state', '900');
check('Uptime genügt: wieder online', val($dev, 'Online') === true && IPS_GetInstance($dev)['InstanceStatus'] === 102);
setProp($dev, 'StaleMinutes', 0);
check('0 = nie veraltet', val($dev, 'Stale') === false);
Stub::$parentActive = false;
Stub::FireTimer($gw, 'Watch');
check('MQTT-Server weg', IPS_GetInstance($gw)['InstanceStatus'] === 201);
Stub::$parentActive = true;
Stub::FireTimer($gw, 'Watch');

// ---------------------------------------------------------------- other names, by hand, only climate entity
$other = 'haus/klima1';
foreach (['status' => 'online', 'climate/ac/mode/state' => 'cool', 'climate/ac/target_temperature/state' => '24', 'climate/ac/current_temperature/state' => '25.5', 'sensor/temp_draussen/state' => '30.1'] as $t => $p) {
    receive($gw, "$other/$t", $p);
}
$hand = Stub::CreateInstance('SamsungKlimaDevice', [], 0, $gw);
$f = form($hand);
check('Von Hand: Assistent offen, Verbindung auf', IPS_GetInstance($hand)['InstanceStatus'] === 104 && item($f, 'SetupWizard')['visible'] === true && item($f, 'ConnectionPanel')['expanded'] === true && item($f, 'ValuesPanel') === null);
check('Assistent listet fünf', count(item($f, 'WizardFound')['options']) === 6);
check('Assistent prüft', SKLIMAD_WizardCheck($hand, '', '') !== '' && str_contains(SKLIMAD_WizardCheck($hand, EG, ''), 'schon angelegt') && SKLIMAD_WizardCheck($hand, '', "/$other/") === '');
SKLIMAD_WizardApply($hand, '', "/$other/");
check('Assistent füllt das Feld', Stub::$instances[$hand]->__formFields()['Topic']['value'] === $other);
setProp($hand, 'Topic', $other);
check('Nur Klima-Entität: Werte', val($hand, 'Power') === true && val($hand, 'Mode') === 1 && val($hand, 'Target') === 24.0 && val($hand, 'Room') === 25.5 && vid($hand, 'Outside') === 0);
check('Fehlende gezählt', str_contains(item(form($hand), 'MappingPanel')['caption'], 'Werte nicht gefunden'));
setProp($hand, 'Mapping', json_encode([['Ident' => 'Outside', 'Entity' => 'sensor/temp_draussen'], ['Ident' => 'Room', 'Entity' => '']]));
check('Zuordnung von Hand', val($hand, 'Outside') === 30.1);
receive($gw, "$other/sensor/temp_draussen/state", '31');
check('Zugeordneter Wert folgt', val($hand, 'Outside') === 31.0);
setProp($hand, 'AllowControl', true);
sent($gw);
RequestAction(vid($hand, 'Power'), false);
RequestAction(vid($hand, 'Mode'), 3);
$out = sent($gw);
check('Befehle über die Klima-Entität', $out[0]['Topic'] === "$other/climate/ac/mode/command" && $out[0]['Payload'] === 'off' && $out[1]['Payload'] === 'fan_only', $out);
receive($gw, "$other/climate/ac/mode/state", 'off');
check('Aus über Klima-Entität', val($hand, 'Power') === false && val($hand, 'Mode') === 1);
check('Andere Geräte unberührt', val($dev, 'Outside') === 5.7);

// ---------------------------------------------------------------- order and clean-up
$early = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => 'samsung/klima/og/bad'], 0, $gw);
check('Vor der ersten Meldung: kein 1970', vid($early, 'LastData') === 0 && vid($early, 'Room') === 0 && val($early, 'Online') === false);
burst($gw, 'samsung/klima/og/bad');
check('Werte erscheinen von selbst', val($early, 'Room') === 21.4 && val($early, 'Online') === true && val($early, 'LastData') > 0);
$devices = json_decode(Stub::$instances[$gw]->__getAttr('Devices'), true);
foreach ($devices as &$d) {
    $d['seen'] -= 8 * 86400;
}
unset($d);
Stub::$instances[$gw]->__setAttr('Devices', json_encode($devices));
Stub::FireTimer($gw, 'Watch');
check('Alte Geräte ohne Instanz verschwinden', array_keys(json_decode(Stub::$instances[$gw]->__getAttr('Devices'), true)) === [$other, EG, 'samsung/klima/og/bad'], Stub::$instances[$gw]->__getAttr('Devices'));

check('Alle Texte übersetzt', Stub::$missingTranslations === [], array_keys(Stub::$missingTranslations));
check('Kein Buffer zu groß', array_filter(Stub::$log, fn($l) => str_contains($l, '[WARNUNG] Buffer')) === []);
echo "$passed Prüfungen bestanden, $failed Fehler" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
