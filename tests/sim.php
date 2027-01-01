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
    $json = json_encode(['DataID' => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}', 'PacketType' => 3, 'QualityOfService' => 0, 'Retain' => true, 'Topic' => $topic, 'Payload' => mb_convert_encoding($payload, 'UTF-8', 'ISO-8859-1')]); // byte by byte like the MQTT server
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
    foreach ($all as &$message) {
        $message['Payload'] = mb_convert_encoding($message['Payload'], 'ISO-8859-1', 'UTF-8');
    }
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
buffer($dev, 'Started', (string) (time() - 600)); // running for a while, see the start of Symcon at the end
IPS_SetName($dev, $rows[3]['create']['name']);
check('Danach mit InstanzID', item(form($cfg), 'Devices')['values'][3]['instanceID'] === $dev && str_contains(form($cfg)['actions'][0]['caption'], 'gefunden: 4, angelegt: 1'));
check('Übersicht zeigt Instanz', item(form($gw), 'Devices')['values'][3]['Instance'] === "angelegt ($dev)");

// ---------------------------------------------------------------- values
check('Status aktiv', IPS_GetInstance($dev)['InstanceStatus'] === 102);
$count = count(array_filter(Stub::$objects, fn($o) => $o['type'] === 'variable' && $o['parent'] === $dev));
check('Grundauswahl 18 Variablen', $count === 18, (string) $count);
foreach (['Power' => false, 'Mode' => 1, 'Target' => 27.0, 'Fan' => 0, 'Swing' => 0, 'Preset' => 0, 'DryComfort' => false, 'Clean' => false, 'Room' => 21.4, 'Humidity' => 38.0,
    'Outside' => 5.7, 'PowerNow' => 0.0, 'Energy' => 42.625, 'Online' => 1, 'Stale' => false, 'ErrorCode' => 0] as $ident => $want) {
    check("Wert $ident", val($dev, $ident) === $want, val($dev, $ident));
}
check('Auch Startwerte 0 geschrieben', IPS_GetVariable(vid($dev, 'PowerNow'))['VariableUpdated'] > 0 && IPS_GetVariable(vid($dev, 'Power'))['VariableUpdated'] > 0);
check('Letzter Datenempfang', abs(val($dev, 'LastData') - time()) < 5);
check('Ohne Freigabe keine Aktion', Stub::$objects[vid($dev, 'Power')]['action'] === 0 && display($dev, 'Mode')['PRESENTATION'] === VARIABLE_PRESENTATION_VALUE_PRESENTATION);
check('Betriebsart als Text', GetValueFormatted(vid($dev, 'Mode')) === 'Kühlen');
$f = form($dev);
check('Überblick Gerät', str_contains($f['elements'][0]['caption'], '● Verbunden  ·  Aus  ·  Raum 21,4 °C  ·  Soll 27 °C  ·  letzte Daten'), $f['elements'][0]['caption']);
check('Panel Werte', item($f, 'ValuesPanel')['caption'] === 'Werte – 18 von 28 angelegt', item($f, 'ValuesPanel')['caption']);
check('Zuordnung alles erkannt', item($f, 'MappingPanel')['caption'] === 'Zuordnung – alles erkannt', item($f, 'MappingPanel')['caption']);
check('Assistent bleibt zu', item($f, 'SetupWizard')['visible'] === false && item($f, 'StartSetup') === null);
check('Versionszeile am Ende', str_starts_with(end($f['actions'])['caption'], 'Samsung Klima 1.0 (Build 14) vom 01.01.2027'), end($f['actions'])['caption']);
IPS_RequestAction($dev, 'Select', 'all');
$all = json_decode(Stub::$instances[$dev]->__formFields()['Values']['values'], true);
check('Knopf „Alle“', count($all) === 28 && !in_array(false, array_column($all, 'Show'), true));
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
check('Unbekannte Auswahl', failure(fn() => IPS_RequestAction($dev, 'Mode', 9)) === 'Diese Auswahl gibt es nicht. Möglich: 0 = Auto, 1 = Kühlen, 2 = Entfeuchten, 3 = Lüften, 4 = Heizen.');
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
check('Offline', val($dev, 'Online') === 0 && IPS_GetInstance($dev)['InstanceStatus'] === 202 && logs('ist offline') === 1);
check('Befehl bei offline abgelehnt', failure(fn() => IPS_RequestAction($dev, 'Power', false)) === 'Der ESP des Klimageräts ist offline.');
receive($gw, EG . '/status', 'online');
check('Wieder online', val($dev, 'Online') === 1 && IPS_GetInstance($dev)['InstanceStatus'] === 102 && logs('ist wieder online') === 1);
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
check('ESP stumm trotz „online“: offline mit einer Warnung', val($dev, 'Online') === 0 && IPS_GetInstance($dev)['InstanceStatus'] === 202 && logs('kam seit mehr als 30 Minuten keine Meldung') === 1);
receive($gw, EG . '/sensor/uptime/state', '900');
check('Uptime genügt: wieder online', val($dev, 'Online') === 1 && IPS_GetInstance($dev)['InstanceStatus'] === 102);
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
check('Vor der ersten Meldung: kein 1970', vid($early, 'LastData') === 0 && vid($early, 'Room') === 0 && val($early, 'Online') === 2);
burst($gw, 'samsung/klima/og/bad');
check('Werte erscheinen von selbst', val($early, 'Room') === 21.4 && val($early, 'Online') === 1 && val($early, 'LastData') > 0);
$devices = json_decode(Stub::$instances[$gw]->__getAttr('Devices'), true);
foreach ($devices as &$d) {
    $d['seen'] -= 8 * 86400;
}
unset($d);
Stub::$instances[$gw]->__setAttr('Devices', json_encode($devices));
Stub::FireTimer($gw, 'Watch');
check('Alte Geräte ohne Instanz verschwinden', array_keys(json_decode(Stub::$instances[$gw]->__getAttr('Devices'), true)) === [$other, EG, 'samsung/klima/og/bad'], Stub::$instances[$gw]->__getAttr('Devices'));

// ---------------------------------------------------------------- umlauts, stored values, status (first test 22.12.2026)
check('Text schon richtig', SamsungKlimaCatalog::Text('Schnellkühlung °C') === 'Schnellkühlung °C' && SamsungKlimaCatalog::Text("a\xFCb") === "a\xFCb");
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Schnellkühlung');
check('Schnellkühlung erkannt', val($dev, 'Preset') === 3 && !str_contains(display($dev, 'Preset')['OPTIONS'], 'Ã') && !str_contains(Stub::$instances[$dev]->__getAttr('SeenPresets'), 'hlung'), val($dev, 'Preset'));
receive($gw, EG . '/climate/klimaanlage/preset/state', 'none');
sent($gw);
RequestAction(vid($dev, 'Preset'), 3);
check('Schnellkühlung richtig gesendet', sent($gw)[0]['Payload'] === 'Schnellkühlung');
Stub::$instances[$dev]->__setAttr('SeenPresets', json_encode(['LongReach', 'Party', 'SchnellkÃ¼hlung']));
IPS_ApplyChanges($dev);
check('Kaputter Eintrag aus Build 1 verschwindet', !str_contains(display($dev, 'Preset')['OPTIONS'], 'Ã') && substr_count(display($dev, 'Preset')['OPTIONS'], 'Schnell') === 1, display($dev, 'Preset'));

$retained = [];
function MQTT_GetRetainedMessageTopicList(int $id): array { global $retained; return array_keys($retained); }
function MQTT_GetRetainedMessage(int $id, string $topic): array { global $retained; return ['Topic' => $topic, 'Payload' => mb_convert_encoding($retained[$topic], 'UTF-8', 'ISO-8859-1')]; }
$server = Stub::NewID();
Stub::$objects[$server] = ['type' => 'instance', 'class' => 'MQTTServer', 'module' => SamsungKlimaGUID::MQTT_SERVER, 'parent' => 0, 'name' => 'MQTT Server', 'status' => 102, 'connection' => 0];
Stub::$parentActive = false;
$gw2 = Stub::CreateInstance('SamsungKlimaGateway');
check('Noch ohne MQTT-Server', IPS_GetInstance($gw2)['InstanceStatus'] === 201);
Stub::$parentActive = true;
Stub::$objects[$gw2]['connection'] = $server;
Stub::$instances[$gw2]->MessageSink(time(), $gw2, FM_CONNECT, []);
check('Verbunden: Status sofort aktiv', IPS_GetInstance($gw2)['InstanceStatus'] === 102);
$retained = ['esp/bad/status' => 'online', 'esp/bad/sensor/feuchte/state' => '50', EG . '/status' => 'online', EG . '/switch/power/command' => 'ON'];
foreach (VALUES as $topic => $payload) {
    $retained[EG . "/$topic"] = $payload;
}
$retained[EG . '/climate/klimaanlage/preset/state'] = 'Schnellkühlung';
receive($gw2, EG . '/sensor/raumtemperatur/state', '23.6');
receive($gw2, EG . '/climate/klimaanlage/mode/state', 'cool');
check('Danach Abruf vorgemerkt', Stub::$instances[$gw2]->__timers()['Retained']['interval'] === 1000);
$dev2 = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => EG], 0, $gw2);
check('Vor dem Abruf fehlt Trocknen Komfort', vid($dev2, 'DryComfort') === 0);
Stub::FireTimer($gw2, 'Retained');
check('Gespeicherte Werte übernommen', val($dev2, 'DryComfort') === false && val($dev2, 'Clean') === false && val($dev2, 'Preset') === 3 && val($dev2, 'Outside') === 5.7, [val($dev2, 'DryComfort'), val($dev2, 'Preset')]);
check('Neuerer Wert bleibt', val($dev2, 'Room') === 23.6);
check('Alte Laufzeit nicht übernommen', !str_contains(Stub::$instances[$gw2]->__getAttr('Devices'), 'uptime'));
check('Nur die Klimaanlage', array_keys(json_decode(Stub::$instances[$gw2]->__getAttr('Devices'), true)) === [EG]);
receive($gw2, EG . '/sensor/uptime/state', '100');
check('Zuordnung vollständig', item(form($dev2), 'MappingPanel')['caption'] === 'Zuordnung – alles erkannt', item(form($dev2), 'MappingPanel')['caption']);
check('Abruf nur einmal', Stub::$instances[$gw2]->__timers()['Retained']['interval'] === 0);

// Only stored values, nothing received yet
$gw3 = Stub::CreateInstance('SamsungKlimaGateway', [], 0, $server);
Stub::FireTimer($gw3, 'Retained');
check('Gefunden ohne neue Meldung', str_contains(form($gw3)['elements'][0]['caption'], '1 Klimagerät gefunden  ·  1 online') && !str_contains(form($gw3)['elements'][0]['caption'], 'letzte Meldung'), form($gw3)['elements'][0]['caption']);
$dev3 = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => EG], 0, $gw3);
check('Gespeicherte Werte sind kein Datenempfang', vid($dev3, 'LastData') === 0 && val($dev3, 'Room') === 21.4 && val($dev3, 'Online') === 1);

// ---------------------------------------------------------------- own room sensor (only for the display)
$sensor = Stub::NewID();
Stub::$objects[$sensor] = ['type' => 'variable', 'parent' => 0, 'name' => 'Fühler Wohnzimmer', 'value' => 22.94, 'vartype' => VARIABLETYPE_FLOAT, 'updated' => time()];
receive($gw, EG . '/sensor/raumtemperatur/state', '23.6');
receive($gw, EG . '/number/solltemperatur/state', '24');
$rowNames = fn(): array => array_column(item(form($dev), 'Values')['values'], 'Name');
check('Ohne Fühler keine Zeile', !in_array('Raumtemperatur extern', $rowNames(), true) && count($rowNames()) === 30 && item(form($dev), 'SensorPanel')['caption'] === 'Externer Raumfühler – nicht benutzt', item(form($dev), 'SensorPanel')['caption']);
sent($gw);
setProp($dev, 'RoomSensor', $sensor);
check('Mit Fühler eigene Variable, interne bleibt', val($dev, 'RoomExtern') === 22.94 && val($dev, 'Room') === 23.6);
check('Nichts ans Klimagerät gesendet', sent($gw) === [] && val($dev, 'Target') === 24.0);
check('31 Werte', count($rowNames()) === 31 && item(form($dev), 'SensorPanel')['caption'] === 'Externer Raumfühler – 22,9 °C');
check('Überblick mit beiden Werten', str_contains(form($dev)['elements'][0]['caption'], 'Raum 22,9 °C (Klimagerät 23,6 °C)'), form($dev)['elements'][0]['caption']);
$roomOf = function (string $name) use ($gw): string { foreach (item(form($gw), 'Devices')['values'] as $row) { if ($row['Name'] === $name) { return $row['Room']; } } return ''; };
check('Übersicht im Gateway zeigt den Fühler', $roomOf(IPS_GetName($dev)) === '22,9 °C', $roomOf(IPS_GetName($dev)));
SetValue($sensor, 21.5);
check('Fühler ändert sich', val($dev, 'RoomExtern') === 21.5);
check('Als Referenz angemeldet', Stub::$instances[$dev]->__references() === [$sensor]);
IPS_RequestAction($dev, 'Details', 'RoomExtern');
check('Details nennen den Fühler', str_contains(Stub::$instances[$dev]->__formFields()['Details']['caption'], 'Fühler Wohnzimmer'));
$keep = Stub::$objects[$sensor];
unset(Stub::$objects[$sensor]);
check('Gelöschter Fühler: Klimagerät zählt', str_contains(form($dev)['elements'][0]['caption'], 'Raum 23,6 °C') && str_contains(item(form($dev), 'SensorPanel')['caption'], 'kein gültiger Wert'));
Stub::$objects[$sensor] = $keep;
$externId = vid($dev, 'RoomExtern');
$externValue = val($dev, 'RoomExtern');
setProp($dev, 'RoomSensor', 0);
check('Übersicht im Gateway: wieder das Klimagerät', $roomOf(IPS_GetName($dev)) === '23,6 °C', $roomOf(IPS_GetName($dev)));
check('Fühler abgewählt: Variable bleibt mit letztem Wert, Referenz weg', vid($dev, 'RoomExtern') === $externId && val($dev, 'RoomExtern') === $externValue && !str_contains(form($dev)['elements'][0]['caption'], '(Klimagerät') && Stub::$instances[$dev]->__references() === [] && !isset(Stub::$instances[$dev]->GetMessageList()[$sensor]));

// ---------------------------------------------------------------- push messages
$target = function (string $module, string $name): int {
    $id = Stub::NewID();
    Stub::$objects[$id] = ['type' => 'instance', 'class' => $name, 'module' => $module, 'parent' => 0, 'name' => $name, 'status' => 102, 'connection' => 0];
    return $id;
};
$tile = $target('{00000000-0000-0000-0000-000000000001}', 'Kachel Visualisierung');
$pushover = $target(SamsungKlimaGUID::PUSHOVER, 'Pushover');
$wrong = $target('{00000000-0000-0000-0000-000000000002}', 'Lampe');
$field = fn(int $id, string $name): string => Stub::$instances[$id]->__formFields()[$name]['caption'] ?? '';
check('Kein Ziel', str_contains(item(form($gw), 'NotifyPanel')['caption'], 'kein Ziel eingestellt') && str_contains(item(form($dev), 'PushTargetInfo')['caption'], 'noch kein Ziel') && item(form($dev), 'PushPanel')['caption'] === 'Meldungen – keine als Push');
IPS_RequestAction($gw, 'TargetTest', json_encode([0, 0]));
check('Test ohne Ziel: Hinweis', str_contains($field($gw, 'PushResult'), 'kein') || str_contains($field($gw, 'PushResult'), 'keine'), $field($gw, 'PushResult'));
Stub::$pushes = [];
IPS_RequestAction($gw, 'TargetTest', json_encode([$tile, $pushover]));
check('Test mit Feldwerten vor dem Übernehmen, Kachel und Pushover', array_column(Stub::$pushes, 0) === ['visu', 'pushover'] && str_contains($field($gw, 'PushResult'), 'Test gesendet an Kachel Visualisierung, Pushover'), $field($gw, 'PushResult'));
IPS_RequestAction($gw, 'TargetKind', json_encode(['PushVisu2Kind', $pushover]));
check('Pushover erkannt', $field($gw, 'PushVisu2Kind') === 'Pushover');
IPS_RequestAction($gw, 'TargetTest', json_encode([$wrong, 0]));
check('Falsches Ziel', str_contains($field($gw, 'PushResult'), 'keine Pushover-Instanz'), $field($gw, 'PushResult'));
IPS_SetProperty($gw, 'PushVisu1', $tile);
setProp($gw, 'PushVisu2', $pushover);
check('Ziele als Referenz', Stub::$instances[$gw]->__references() === [$tile, $pushover]);
check('Ziele im Formular', item(form($gw), 'NotifyPanel')['caption'] === 'Benachrichtigungen – Kachel Visualisierung, Pushover' && item(form($gw), 'PushVisu2Kind')['caption'] === 'Pushover' && str_contains(item(form($dev), 'PushTargetInfo')['caption'], 'zurzeit: Kachel Visualisierung, Pushover'), item(form($dev), 'PushTargetInfo'));

Stub::$pushes = [];
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '101');
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '101');
check('Fehlercode: eine Warnung, ohne Schalter kein Push', logs('Das Außengerät meldet den Fehlercode 101') === 1 && Stub::$pushes === []);
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '0');
check('Fehler weg: Erledigt-Meldung', logs('keinen Fehler mehr (vorher Fehlercode 101)') === 1);
foreach (['Offline', 'Error', 'Command'] as $name) {
    IPS_SetProperty($dev, $name . 'Push', true);
}
IPS_ApplyChanges($dev);
check('Drei als Push', item(form($dev), 'PushPanel')['caption'] === 'Meldungen – 3 als Push');
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '202');
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '202');
check('Fehler als Push an beide Ziele, einmal', Stub::$pushes === [['visu', $tile, 'Klima EG Wohnzimmer: Fehler', 'Das Außengerät meldet den Fehlercode 202.'], ['pushover', $pushover, 'Klima EG Wohnzimmer: Fehler', 'Das Außengerät meldet den Fehlercode 202.']], Stub::$pushes);
receive($gw, EG . '/sensor/fehlercode_au__enger__t/state', '0');
check('Erledigt ohne Push', count(Stub::$pushes) === 2);
Stub::$pushes = [];
receive($gw, EG . '/status', 'offline');
Stub::FireTimer($dev, 'Check');
receive($gw, EG . '/status', 'online');
check('Offline als Push, einmal', count(Stub::$pushes) === 2 && Stub::$pushes[0][2] === 'Klima EG Wohnzimmer: offline' && Stub::$pushes[0][3] === 'Der ESP des Klimageräts ist offline.', Stub::$pushes);
Stub::$pushes = [];
buffer($dev, 'Pending', '{}');
receive($gw, EG . '/switch/power/state', 'OFF');
RequestAction(vid($dev, 'Power'), true);
$pending = json_decode(buffer($dev, 'Pending'), true);
$pending['Power']['time'] -= 60;
buffer($dev, 'Pending', json_encode($pending));
Stub::FireTimer($dev, 'Verify');
check('Befehl nicht übernommen als Push', count(Stub::$pushes) === 2 && Stub::$pushes[1][3] === '„Ein/Aus“ wurde nicht übernommen: gesendet Ein, gemeldet Aus.', Stub::$pushes);
IPS_RequestAction($dev, 'PushPreview', json_encode(['Error', 'Hallo {Gerät}', 'Code {Fehlercode}']));
check('Vorschau folgt', $field($dev, 'ErrorPushPreview') === 'Vorschau: Hallo Klima EG Wohnzimmer – Code 101', $field($dev, 'ErrorPushPreview'));
Stub::$pushes = [];
IPS_RequestAction($dev, 'PushTest', json_encode(['Error', '', 'Eigener Text']));
check('Test aus dem Dialog, leerer Titel = Standard', Stub::$pushes[0][2] === 'Klima EG Wohnzimmer: Fehler' && Stub::$pushes[0][3] === 'Eigener Text' && str_contains($field($dev, 'ErrorPushTestResult'), 'Test gesendet'));
IPS_RequestAction($dev, 'PushDefault', 'Error');
check('Standardtext', Stub::$instances[$dev]->__formFields()['ErrorPushText']['value'] === 'Das Außengerät meldet den Fehlercode {Fehlercode}.');
check('Unbekannter Ident weiter abgelehnt', str_contains(failure(fn() => IPS_RequestAction($dev, 'Quatsch', 1)), 'Invalid ident'));

// ---------------------------------------------------------------- ESP back, its old last will comes late (26.12.2026)
receive($gw, EG . '/status', 'online');
receive($gw, EG . '/status', 'offline');
receive($gw, EG . '/sensor/raumtemperatur/state', '23.1');
check('Wert direkt nach offline zählt nicht', val($dev, 'Online') === 0);
$key = 'Values_' . md5(EG);
$stored = json_decode(buffer($gw, $key), true);
$stored['_offline'] -= 11;
buffer($gw, $key, json_encode($stored));
receive($gw, EG . '/sensor/uptime/state', '60');
check('Spätere Werte: wieder Online', val($dev, 'Online') === 1 && IPS_GetInstance($dev)['InstanceStatus'] === 102 && logs('ist wieder online') > 0);
receive($gw, EG . '/status', 'offline');
check('Echtes offline gilt weiter sofort', val($dev, 'Online') === 0);

// ---------------------------------------------------------------- start of Symcon (seen at the first user, 22.12.2026)
$restart = function (int $id): void {
    $class = new ReflectionObject(Stub::$instances[$id]);
    foreach ($class->getParentClass()->getProperties() as $property) {
        if (stripos($property->getName(), 'buffer') !== false) {
            $property->setAccessible(true);
            $property->setValue(Stub::$instances[$id], []);
        }
    }
};
receive($gw, EG . '/status', 'online');
Stub::$pushes = [];
$offlineLogs = logs('Der ESP des Klimageräts ist offline');
$restart($gw);
$restart($dev);
IPS_ApplyChanges($gw);
IPS_ApplyChanges($dev);
check('Neustart: Verbindung wird geprüft', val($dev, 'Online') === 2 && GetValueFormatted(vid($dev, 'Online')) === 'Wird geprüft' && IPS_GetInstance($dev)['InstanceStatus'] === 102);
receive($gw, EG . '/status', 'offline');
check('Gespeichertes offline nach dem Start: keine Meldung', Stub::$pushes === [] && logs('Der ESP des Klimageräts ist offline') === $offlineLogs && val($dev, 'Online') === 2);
check('Formular sagt, dass es noch wartet', str_contains(form($dev)['elements'][0]['caption'], 'Verbindung zum ESP wird geprüft'), form($dev)['elements'][0]['caption']);
receive($gw, EG . '/status', 'online');
check('Sobald er sich meldet, steht der echte Stand da', str_contains(form($dev)['elements'][0]['caption'], '● Verbunden'));
check('Wieder da, nichts gemeldet', Stub::$pushes === [] && val($dev, 'Online') === 1);
receive($gw, EG . '/status', 'offline');
buffer($dev, 'Started', (string) (time() - 181));
Stub::FireTimer($dev, 'Check');
check('Bleibt er weg, kommt die Meldung nach drei Minuten', count(Stub::$pushes) === 2 && val($dev, 'Online') === 0 && IPS_GetInstance($dev)['InstanceStatus'] === 202, Stub::$pushes);

// ---------------------------------------------------------------- operating state (codes of Stefan71, 26.12.2026)
receive($gw, EG . '/status', 'online');
$state = fn(): string => GetValueFormatted(vid($dev, 'State'));
$outdoor = fn(string $code) => receive($gw, EG . '/sensor/au__enger__t_betriebsmodus/state', $code);
receive($gw, EG . '/switch/power/state', 'OFF');
$outdoor('OP_STOP');
check('Zustand aus', $state() === 'Aus', $state());
receive($gw, EG . '/select/betriebsmodus/state', 'Heat');
receive($gw, EG . '/switch/power/state', 'ON');
check('Wartet', $state() === 'Wartet' && str_contains(form($dev)['elements'][0]['caption'], 'Heizen (wartet)'), form($dev)['elements'][0]['caption']);
$outdoor('OP_SAFETY');
check('Läuft an', $state() === 'Läuft an' && str_contains(form($dev)['elements'][0]['caption'], 'Heizen (läuft an)'));
$outdoor('OP_NORMAL');
check('Heizt', $state() === 'Heizt' && str_contains(form($dev)['elements'][0]['caption'], 'Heizen  ·'));
$outdoor('OP_DEICE');
check('Taut ab', $state() === 'Taut ab');
$outdoor('OP_NORMAL');
foreach (['Cool' => 'Kühlt', 'Dry' => 'Entfeuchtet', 'Fan' => 'Lüftet'] as $mode => $text) {
    receive($gw, EG . '/select/betriebsmodus/state', $mode);
    check("Zustand $text", $state() === $text, $state());
}
receive($gw, EG . '/select/betriebsmodus/state', 'Auto');
receive($gw, EG . '/sensor/au__enger__t_heiz-k__hlstatus/state', 'Heat');
check('Auto folgt dem Außengerät', $state() === 'Heizt');
receive($gw, EG . '/sensor/au__enger__t_heiz-k__hlstatus/state', 'Undefined');
check('Auto ohne Angabe', $state() === 'Läuft' && in_array('keine Angabe', array_column(item(form($dev), 'Values')['values'], 'Value'), true), $state());

// ---------------------------------------------------------------- presets of the mode
setProp($dev, 'Presets', SamsungKlimaCatalog::PRESET_DEFAULT);
Stub::$instances[$dev]->__setAttr('SeenPresets', '[]');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'none');
$offered = fn(): array => array_column(json_decode(display($dev, 'Preset')['OPTIONS'], true), 'Caption');
$want = ['Auto' => ['Keine'], 'Cool' => ['Keine', 'Sleep', 'Leise', 'Schnell', 'Eco', 'WindFree'], 'Dry' => ['Keine', 'WindFree'], 'Fan' => ['Keine', 'WindFree'], 'Heat' => ['Keine', 'Sleep', 'Leise', 'Schnell', 'Eco']];
foreach ($want as $mode => $names) {
    receive($gw, EG . '/select/betriebsmodus/state', $mode);
    check("Voreinstellungen bei $mode", $offered() === $names, $offered());
}
sent($gw);
RequestAction(vid($dev, 'Preset'), 3);
check('Schnell wird mit dem Namen aus ESPHome gesendet', sent($gw)[0]['Payload'] === 'Schnellkühlung');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Schnellkühlung');
check('Anzeige Schnell', GetValueFormatted(vid($dev, 'Preset')) === 'Schnell');
receive($gw, EG . '/select/betriebsmodus/state', 'Dry');
check('Aktive Voreinstellung bleibt in der Auswahl', $offered() === ['Keine', 'Schnell', 'WindFree'], $offered());
receive($gw, EG . '/climate/klimaanlage/preset/state', 'none');
check('Danach nicht mehr', $offered() === ['Keine', 'WindFree']);
RequestAction(vid($dev, 'Preset'), 7);
check('Skript darf trotzdem (Betriebsart evtl. noch unterwegs)', sent($gw)[0]['Payload'] === 'Eco');
buffer($dev, 'Pending', '{}');
setProp($dev, 'PresetsOfMode', false);
check('Abschaltbar', count($offered()) === 6);
setProp($dev, 'PresetsOfMode', true);

// ---------------------------------------------------------------- display light
check('Display nicht vermisst', !in_array('Displaybeleuchtung', $rowNames(), true) && item(form($dev), 'MappingPanel')['caption'] === 'Zuordnung – alles erkannt', item(form($dev), 'MappingPanel')['caption']);
receive($gw, EG . '/switch/display_light/state', 'ON');
check('Display erscheint von selbst', val($dev, 'Light') === true && in_array('Displaybeleuchtung', $rowNames(), true));
RequestAction(vid($dev, 'Light'), false);
check('Display aus', sent($gw)[0]['Topic'] === EG . '/switch/display_light/command');
buffer($dev, 'Pending', '{}');

// ---------------------------------------------------------------- switch-off timer
$offTimer = fn(): int => Stub::$instances[$dev]->__timers()['Off']['interval'];
RequestAction(vid($dev, 'OffTimer'), 120);
check('Timer gestellt', val($dev, 'OffTimer') === 120 && GetValueFormatted(vid($dev, 'OffTimer')) === '2 Std' && val($dev, 'OffAt') === date('H:i', Stub::$instances[$dev]->__getAttr('OffTime')) && abs($offTimer() - 7200000) <= 2000, $offTimer());
check('Nichts gesendet', sent($gw) === []);
check('Unbekannte Dauer', str_contains(failure(fn() => IPS_RequestAction($dev, 'OffTimer', 45)), 'Möglich: 0 = Aus, 30 = 30 Min'));
Stub::$instances[$dev]->__setAttr('OffTime', time() + 600);
IPS_ApplyChanges($dev);
check('Übersteht einen Neustart', abs($offTimer() - 600000) <= 2000 && val($dev, 'OffTimer') === 120);
Stub::$instances[$dev]->__setAttr('OffTime', time());
receive($gw, EG . '/status', 'offline');
Stub::FireTimer($dev, 'Off');
check('ESP offline: später noch einmal', $offTimer() === 60000 && sent($gw) === [] && val($dev, 'OffTimer') === 120);
receive($gw, EG . '/status', 'online');
Stub::FireTimer($dev, 'Off');
$out = sent($gw);
check('Schaltet aus', count($out) === 1 && $out[0]['Topic'] === EG . '/switch/power/command' && $out[0]['Payload'] === 'OFF' && val($dev, 'OffTimer') === 0 && val($dev, 'OffAt') === '–' && $offTimer() === 0, $out);
RequestAction(vid($dev, 'OffTimer'), 30);
receive($gw, EG . '/switch/power/state', 'OFF');
check('Von Hand aus: Timer endet', val($dev, 'OffTimer') === 0 && $offTimer() === 0);
check('Bei ausgeschaltetem Gerät abgelehnt', str_contains(failure(fn() => IPS_RequestAction($dev, 'OffTimer', 30)), 'bitte zuerst einschalten'));
receive($gw, EG . '/switch/power/state', 'ON');
RequestAction(vid($dev, 'OffTimer'), 30);
Stub::$instances[$dev]->__setAttr('OffTime', time() - 3601);
receive($gw, EG . '/status', 'offline');
Stub::FireTimer($dev, 'Off');
check('Nach einer Stunde aufgeben, mit Warnung', logs('Abschalttimer konnte das Klimagerät nicht ausschalten') === 1 && $offTimer() === 0);
receive($gw, EG . '/status', 'online');
RequestAction(vid($dev, 'OffTimer'), 30);
$offIds = [vid($dev, 'OffTimer'), vid($dev, 'OffAt')];
setProp($dev, 'AllowControl', false);
check('Gesperrt: Timer beendet, Variablen bleiben, nicht bedienbar', $offTimer() === 0 && [vid($dev, 'OffTimer'), vid($dev, 'OffAt')] === $offIds && val($dev, 'OffTimer') === 0 && val($dev, 'OffAt') === '–' && Stub::$objects[$offIds[0]]['action'] === 0);
setProp($dev, 'AllowControl', true);
check('Wieder frei: gleiche ID, bedienbar', vid($dev, 'OffTimer') === $offIds[0] && Stub::$objects[$offIds[0]]['action'] === $dev);
sent($gw);

// ---------------------------------------------------------------- archive button
$archiveId = $target(SamsungKlimaGUID::ARCHIVE, 'Archive');
(function () { $this->archive = null; })->bindTo(Stub::$instances[$dev], SamsungKlimaDevice::class)();
$button = item(form($dev), 'ArchiveButton');
check('Archiv fehlt: Knopf mit Rückfrage', item(form($dev), 'ArchivePanel')['caption'] === 'Archiv – 1 Variable fehlt' && $button['visible'] === true && $button['confirm'] === 'Archivierung für „Energieverbrauch“ (Typ „Zähler“) einschalten?', $button);
check('Öffnen allein schaltet nichts ein', !(Stub::$archived[vid($dev, 'Energy')] ?? false));
IPS_RequestAction($dev, 'Archive', '');
check('Nach Ja: als Zähler archiviert, Formular sofort richtig', Stub::$archived[vid($dev, 'Energy')] === true && Stub::$aggregation[vid($dev, 'Energy')] === 1 && $field($dev, 'ArchivePanel') === 'Archiv – vollständig' && Stub::$instances[$dev]->__formFields()['ArchiveButton']['visible'] === false && str_contains($field($dev, 'ArchiveLine'), '✓ Energieverbrauch – als Zähler archiviert'));
Stub::$aggregation[vid($dev, 'Energy')] = 0;
IPS_RequestAction($dev, 'Archive', '');
check('Standard wird nicht umgestellt', Stub::$aggregation[vid($dev, 'Energy')] === 0 && str_contains(item(form($dev), 'ArchiveLine')['caption'], 'bitte im Archiv auf „Zähler“ umstellen') && item(form($dev), 'ArchiveButton')['visible'] === false);

// ---------------------------------------------------------------- update from build 2: "Connection" was a yes/no variable
$old = vid($dev, 'Online');
Stub::$objects[$old]['vtype'] = 0;
Stub::$objects[$old]['value'] = true;
Stub::$objects[$old]['name'] = 'Meine Verbindung';
Stub::$instances[$dev]->__setAttr('Signatures', json_encode(['Online' => 'alt']));
IPS_ApplyChanges($dev);
check('Verbindung neu als Zahl, Name bleibt', Stub::$objects[vid($dev, 'Online')]['vtype'] === 1 && val($dev, 'Online') === 1 && IPS_GetName(vid($dev, 'Online')) === 'Meine Verbindung');

sent($gw);
// ---------------------------------------------------------------- own energy meter
$rowOf = fn(string $ident): array => array_column(item(form($dev), 'Values')['values'], null, 'Ident')[$ident] ?? [];
check('Zähler: ohne Auswahl nichts', vid($dev, 'PowerExtern') === 0 && vid($dev, 'EnergyExtern') === 0 && $rowOf('PowerExtern') === [] && item(form($dev), 'MeterPanel')['caption'] === 'Externe Energiemessung – nicht benutzt', item(form($dev), 'MeterPanel')['caption']);
$meterW = Stub_CreateVariable(2, 1012.4, 'Shelly Leistung');
$meterE = Stub_CreateVariable(2, 418.207, 'Shelly Energie');
setProp($dev, 'PowerSource', $meterW);
check('Nur Leistung', val($dev, 'PowerExtern') === 1012.4 && vid($dev, 'EnergyExtern') === 0 && item(form($dev), 'MeterPanel')['caption'] === 'Externe Energiemessung – 1012 W', item(form($dev), 'MeterPanel')['caption']);
check('Archiv: weiter der Wert des Klimageräts', str_contains(item(form($dev), 'ArchiveLine')['caption'], 'Energieverbrauch –'));
setProp($dev, 'EnergySource', $meterE);
$meterIds = [vid($dev, 'PowerExtern'), vid($dev, 'EnergyExtern')];
check('Zählerstand, Werte des Klimageräts bleiben', val($dev, 'EnergyExtern') === 418.207 && vid($dev, 'Energy') > 0 && vid($dev, 'PowerNow') > 0 && str_contains(item(form($dev), 'MeterPanel')['caption'], '418,207 kWh'));
check('Referenzen', array_diff([$meterW, $meterE], Stub::$instances[$dev]->__references()) === []);
SetValue($meterW, 0.0);
SetValue($meterE, 418.5);
check('Zähler ändert sich', val($dev, 'PowerExtern') === 0.0 && val($dev, 'EnergyExtern') === 418.5);
$button = item(form($dev), 'ArchiveButton');
check('Archiv: jetzt der externe Zähler', $button['visible'] === true && str_contains($button['confirm'], '„Energieverbrauch extern“') && item(form($dev), 'ArchivePanel')['caption'] === 'Archiv – 1 Variable fehlt', $button);
IPS_RequestAction($dev, 'Archive', '');
check('… als Zähler archiviert', Stub::$archived[$meterIds[1]] === true && Stub::$aggregation[$meterIds[1]] === 1 && $field($dev, 'ArchivePanel') === 'Archiv – vollständig');
SetValue($meterE, 500000.0);
setProp($dev, 'EnergyUnit', 1);
check('Wh wird umgerechnet', val($dev, 'EnergyExtern') === 500.0);
$textMeter = Stub_CreateVariable(3, 'unavailable', 'Text');
setProp($dev, 'EnergySource', $textMeter);
check('Keine Zahl: letzter Wert bleibt', val($dev, 'EnergyExtern') === 500.0 && str_contains(item(form($dev), 'MeterPanel')['caption'], 'kein gültiger Wert'));
setProp($dev, 'EnergySource', $meterIds[1]);
check('Eigene Variable gewählt: zählt nicht', val($dev, 'EnergyExtern') === 500.0 && !in_array($meterIds[1], Stub::$instances[$dev]->__references(), true));
IPS_RequestAction($dev, 'Details', 'PowerExtern');
check('Details nennen den Zähler', str_contains(Stub::$instances[$dev]->__formFields()['Details']['caption'], 'Shelly Leistung'));
setProp($dev, 'PowerSource', 0);
setProp($dev, 'EnergySource', 0);
check('Abgewählt: Variablen bleiben mit ihrer ID, Referenzen weg', [vid($dev, 'PowerExtern'), vid($dev, 'EnergyExtern')] === $meterIds && !array_intersect([$meterW, $meterE], Stub::$instances[$dev]->__references()));
check('Archiv: wieder der Wert des Klimageräts', str_contains(item(form($dev), 'ArchiveLine')['caption'], 'Energieverbrauch –'));
check('Nichts ans Klimagerät gesendet', sent($gw) === []);

// ---------------------------------------------------------------- window contacts and setback
const DG = 'samsung/klima/dg/wohnzimmer';
burst($gw, DG, ['switch/power/state' => 'ON', 'select/betriebsmodus/state' => 'Heat', 'number/solltemperatur/state' => '22.000000', 'climate/klimaanlage/preset/state' => 'Eco', 'climate/klimaanlage/fan_mode/state' => 'low']);
$room = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => DG, 'AllowControl' => true], 0, $gw);
buffer($room, 'Started', (string) (time() - 600));
sent($gw);
/** Commands since the last call as "path=payload"; the unit confirms them unless $isDeaf. */
$did = function (bool $isDeaf = false) use ($gw): array {
    $list = [];
    foreach (sent($gw) as $message) {
        $path = substr($message['Topic'], strlen(DG) + 1, -8);
        $list[] = substr($path, strrpos($path, '/') + 1) . '=' . $message['Payload'];
        if (!$isDeaf) {
            receive($gw, DG . "/$path/state", $message['Payload']);
        }
    }
    return $list;
};
$report = fn(string $path, string $value) => receive($gw, DG . "/$path/state", $value);
$past = function (int $seconds = 100) use ($room): void { // commands of the module were some time ago
    Stub::$instances[$room]->__setAttr('WindowAt', Stub::$instances[$room]->__getAttr('WindowAt') - $seconds);
    $state = json_decode(Stub::$instances[$room]->__getAttr('TargetState'), true);
    if (isset($state['at'])) {
        $state['at'] -= $seconds;
        Stub::$instances[$room]->__setAttr('TargetState', json_encode($state));
    }
};
$timer = fn(string $name): int => Stub::$instances[$room]->__timers()[$name]['interval'];
$overview = fn(): string => form($room)['elements'][0]['caption'];
$targets = fn(): array => [val($room, 'Target'), val($room, 'UnitTarget')];

check('Ab Werk nichts davon angelegt', vid($room, 'RoomExtern') === 0 && vid($room, 'Setback') === 0 && vid($room, 'UnitTarget') === 0 && vid($room, 'WindowOpen') === 0);
check('Abschnitte: nicht benutzt', item(form($room), 'WindowPanel')['caption'] === 'Fensterkontakte – nicht benutzt' && item(form($room), 'SetbackPanel')['caption'] === 'Absenkung – nicht benutzt');
check('Absenkung ohne Gradzahl abgelehnt', str_contains(failure(fn() => IPS_RequestAction($room, 'Setback', true)), 'um wie viel Grad'));

// setback
setProp($room, 'SetbackDelta', 2);
check('Absenkung angelegt, aus', val($room, 'Setback') === false && $targets() === [22.0, 22.0] && $did() === []);
RequestAction(vid($room, 'Setback'), true);
check('Heizen: gesenkt, Solltemperatur bleibt', $did() === ['solltemperatur=20'] && $targets() === [22.0, 20.0], $targets());
check('Überblick abgesenkt', str_contains($overview(), 'Soll 22 °C, abgesenkt auf 20 °C') && item(form($room), 'SetbackPanel')['caption'] === 'Absenkung – um 2 °C, gerade an', $overview());
IPS_ApplyChanges($room);
IPS_RequestAction($room, 'Check', '');
check('Neustart: nichts doppelt', $did() === [] && $targets() === [22.0, 20.0]);
RequestAction(vid($room, 'Target'), 24);
check('Solltemperatur bei Absenkung geändert', $did() === ['solltemperatur=22'] && $targets() === [24.0, 22.0]);
check('Grenzen gelten weiter', str_contains(failure(fn() => RequestAction(vid($room, 'Target'), 31)), 'zwischen 16 und 30') && $targets() === [24.0, 22.0]);
$report('number/solltemperatur', '24.0');
check('Verspätete alte Meldung zählt nicht als Fernbedienung', val($room, 'Target') === 24.0);
$report('number/solltemperatur', '22.0');
$past();
$report('number/solltemperatur', '19.0');
check('Fernbedienung: zurückgerechnet, nichts gesendet', $targets() === [21.0, 19.0] && $did() === [], $targets());
setProp($room, 'SetbackDelta', 3);
check('Andere Gradzahl wirkt sofort', $did() === ['solltemperatur=18'] && $targets() === [21.0, 18.0]);
setProp($room, 'SetbackDelta', 2);
$did();
$report('select/betriebsmodus', 'Cool');
check('Kühlen: angehoben', $did() === ['solltemperatur=23'] && str_contains($overview(), 'Soll 21 °C, angehoben auf 23 °C'), $overview());
$report('select/betriebsmodus', 'Auto');
check('Auto: normale Solltemperatur', $did() === ['solltemperatur=21'] && $targets() === [21.0, 21.0]);
$report('select/betriebsmodus', 'Heat');
check('Heizen: wieder gesenkt', $did() === ['solltemperatur=19']);
$report('select/betriebsmodus', 'Fan');
RequestAction(vid($room, 'Setback'), false);
check('Lüften: nichts senden', $did() === [] && val($room, 'Target') === 21.0);
$report('select/betriebsmodus', 'Heat');
check('… wird nachgeholt', $did() === ['solltemperatur=21'] && $targets() === [21.0, 21.0]);
$report('switch/power', 'OFF');
RequestAction(vid($room, 'Setback'), true);
check('Ausgeschaltet: nichts senden', $did() === [] && val($room, 'Setback') === true);
$report('switch/power', 'ON');
check('… nach dem Einschalten', $did() === ['solltemperatur=19'] && $targets() === [21.0, 19.0]);
receive($gw, DG . '/status', 'offline');
RequestAction(vid($room, 'Setback'), false);
check('ESP offline: Warnung', logs('Solltemperatur konnte nicht eingestellt werden') === 1 && $did() === [] && val($room, 'Target') === 21.0);
IPS_RequestAction($room, 'Check', '');
check('… nur eine', logs('Solltemperatur konnte nicht eingestellt werden') === 1);
receive($gw, DG . '/status', 'online');
IPS_RequestAction($room, 'Check', '');
check('… und nachgeholt', $did() === ['solltemperatur=21'] && $targets() === [21.0, 21.0]);
RequestAction(vid($room, 'Setback'), true);
check('Nicht übernommen', $did(true) === ['solltemperatur=19']);
$past();
IPS_RequestAction($room, 'Check', '');
IPS_RequestAction($room, 'Check', '');
check('… Solltemperatur bleibt, keine Wiederholung', $did() === [] && $targets() === [21.0, 21.0], $targets());
RequestAction(vid($room, 'Setback'), false);
RequestAction(vid($room, 'Setback'), true);
$again = $did();
check('… neuer Versuch geht', end($again) === 'solltemperatur=19' && $targets() === [21.0, 19.0], $again);
$ids = [vid($room, 'Setback'), vid($room, 'UnitTarget')];
setProp($room, 'AllowControl', false);
check('Gesperrt: zurück auf normal, Variablen bleiben', $did() === ['solltemperatur=21'] && [vid($room, 'Setback'), vid($room, 'UnitTarget')] === $ids && val($room, 'Setback') === false && Stub::$objects[$ids[0]]['action'] === 0);
setProp($room, 'AllowControl', true);
check('Wieder frei: gleiche ID, bedienbar', vid($room, 'Setback') === $ids[0] && Stub::$objects[$ids[0]]['action'] === $room);
RequestAction(vid($room, 'Target'), 23);
RequestAction(vid($room, 'Setback'), true);
check('Gerade geänderte Solltemperatur geht nicht verloren', array_column(sent($gw), 'Payload') === ['23', '21'] && val($room, 'Target') === 23.0);
RequestAction(vid($room, 'Setback'), false);
RequestAction(vid($room, 'Setback'), true);
check('Schnell aus und an: letzter Befehl gewinnt', array_column(sent($gw), 'Payload') === ['23', '21']);
$report('number/solltemperatur', '21.0');
RequestAction(vid($room, 'Setback'), false);
$did();

// window contacts
$door = Stub_CreateVariable(0, false, 'Terrassentür');
$handle = Stub_CreateVariable(1, 0, 'Fenstergriff');
setProp($room, 'WindowContacts', json_encode([['VariableID' => $door, 'Inverted' => false]]));
setProp($room, 'WindowValueContacts', json_encode([['VariableID' => $handle, 'OpenValues' => '2']]));
check('Fenster offen: angelegt, Nein', val($room, 'WindowOpen') === false && item(form($room), 'WindowPanel')['caption'] === 'Fensterkontakte – 2 Kontakte, alle zu');
check('Kontakte als Referenz', array_diff([$door, $handle], Stub::$instances[$room]->__references()) === []);
SetValue($handle, 1);
check('Gekippt zählt bei „2“ nicht', val($room, 'WindowOpen') === false);
SetValue($handle, 2);
check('Offen: Wartezeit läuft', val($room, 'WindowOpen') === true && $timer('Window') === 60000 && $did() === []);
SetValue($handle, 0);
check('Vorher zu: nichts', $timer('Window') === 0 && $did() === []);
SetValue($door, true);
Stub::FireTimer($room, 'Window');
check('Ausgeschaltet', $did() === ['power=OFF'] && str_contains($overview(), 'Aus (Fenster offen)'), $overview());
$past();
SetValue($handle, 2);
SetValue($door, false);
check('Erst wenn alle zu sind', $did() === []);
$report('climate/klimaanlage/fan_mode', 'auto');
$report('climate/klimaanlage/preset', 'none');
SetValue($handle, 0);
check('Wieder an', $did() === ['power=ON'] && val($room, 'Power') === true && $timer('Restore') === 10000);
Stub::FireTimer($room, 'Restore');
check('Lüfterstufe und Voreinstellung zurück', $did() === ['fan_mode=low', 'preset=Eco']);
SetValue($door, true);
Stub::FireTimer($room, 'Window');
$did();
SetValue($door, false);
check('Schnell wieder zu, noch nicht bestätigt', $did() === ['power=ON']);
Stub::FireTimer($room, 'Restore');
check('Nichts zu ändern: nichts senden', $did() === []);
SetValue($door, true);
Stub::FireTimer($room, 'Window');
$did();
$past();
$report('switch/power', 'ON');
SetValue($handle, 2);
check('Von Hand eingeschaltet: bleibt an', $did() === [] && $timer('Window') === 0);
SetValue($handle, 0);
SetValue($door, false);
check('… bis alle zu waren', $did() === [] && val($room, 'Power') === true);
$report('switch/power', 'OFF');
SetValue($door, true);
Stub::FireTimer($room, 'Window');
SetValue($door, false);
check('War aus: bleibt aus', $did() === []);
$report('switch/power', 'ON');

// … with the switch-off timer
RequestAction(vid($room, 'OffTimer'), 60);
SetValue($door, true);
Stub::FireTimer($room, 'Window');
$did();
check('Abschalttimer läuft bei offenem Fenster weiter', val($room, 'OffTimer') === 60);
Stub::$instances[$room]->__setAttr('OffTime', time());
Stub::FireTimer($room, 'Off');
$past();
SetValue($door, false);
check('Abgelaufen: bleibt aus', $did() === [] && val($room, 'OffTimer') === 0 && val($room, 'Power') === false);
$report('switch/power', 'ON');

// … ESP offline
SetValue($door, true);
receive($gw, DG . '/status', 'offline');
Stub::FireTimer($room, 'Window');
Stub::FireTimer($room, 'Window');
check('Offline: einmal warnen, weiter versuchen', logs('Fensterkontakt: Das Klimagerät konnte nicht geschaltet werden') === 1 && $timer('Window') === 60000 && $did() === []);
receive($gw, DG . '/status', 'online');
Stub::FireTimer($room, 'Window');
check('Danach aus', $did() === ['power=OFF']);
$past();
receive($gw, DG . '/status', 'offline');
SetValue($door, false);
check('Beim Schließen offline', $timer('Window') === 60000 && $did() === []);
receive($gw, DG . '/status', 'online');
Stub::FireTimer($room, 'Window');
check('… später wieder an', $did() === ['power=ON']);
Stub::FireTimer($room, 'Restore');
$did();

// only turn down
setProp($room, 'WindowAction', 1);
RequestAction(vid($room, 'Setback'), true);
check('Abgesenkt', $did() === ['solltemperatur=21'] && $targets() === [23.0, 21.0], $targets());
SetValue($door, true);
Stub::FireTimer($room, 'Window');
check('Heizen: 16 °C', $did() === ['solltemperatur=16'] && $targets() === [23.0, 16.0] && str_contains($overview(), 'Soll 23 °C, Fenster offen: 16 °C'), $overview());
SetValue($door, false);
check('Zu: wieder die Absenkung', $did() === ['solltemperatur=21'] && $targets() === [23.0, 21.0]);
RequestAction(vid($room, 'Setback'), false);
$did();
$report('select/betriebsmodus', 'Cool');
SetValue($door, true);
Stub::FireTimer($room, 'Window');
check('Kühlen: 30 °C', $did() === ['solltemperatur=30']);
$past();
$report('number/solltemperatur', '25.0');
SetValue($door, false);
check('Von Hand geändert: gilt weiter', $did() === [] && $targets() === [25.0, 25.0], $targets());
$report('select/betriebsmodus', 'Auto');
SetValue($door, true);
Stub::FireTimer($room, 'Window');
check('Auto: ausschalten', $did() === ['power=OFF']);
SetValue($door, false);
$did();
Stub::FireTimer($room, 'Restore');
$did();

// fan only
setProp($room, 'WindowAction', 2);
$report('select/betriebsmodus', 'Cool');
$report('climate/klimaanlage/preset', 'WindFree');
SetValue($door, true);
Stub::FireTimer($room, 'Window');
check('Lüften', $did() === ['betriebsmodus=Fan'] && str_contains($overview(), 'Lüften (Fenster offen)'), $overview());
$report('climate/klimaanlage/preset', 'none');
$past();
SetValue($door, false);
check('Vorherige Betriebsart', $did() === ['betriebsmodus=Cool']);
Stub::FireTimer($room, 'Restore');
check('WindFree zurück', $did() === ['preset=WindFree']);
SetValue($door, true);
Stub::FireTimer($room, 'Window');
$did();
$past();
$report('switch/power', 'OFF');
SetValue($door, false);
check('Inzwischen aus: nicht einschalten', $did() === []);
$report('switch/power', 'ON');
check('… Betriebsart beim nächsten Einschalten', $did() === ['betriebsmodus=Cool']);
Stub::FireTimer($room, 'Restore');
$did();
SetValue($door, true);
Stub::FireTimer($room, 'Window');
$did();
RequestAction(vid($room, 'Mode'), 4);
$did();
SetValue($door, false);
check('In Symcon andere Betriebsart gewählt: bleibt', $did() === [] && val($room, 'Mode') === 4);
$report('select/betriebsmodus', 'Fan');
SetValue($door, true);
Stub::FireTimer($room, 'Window');
SetValue($door, false);
check('Lüftet schon: nichts', $did() === []);

// several indoor units, settings
setProp($room, 'WindowAction', 3);
foreach (['Cool' => 'betriebsmodus=Fan', 'Heat' => 'solltemperatur=16', 'Auto' => 'power=OFF'] as $word => $want) {
    $report('switch/power', 'ON');
    $report('select/betriebsmodus', $word);
    $did();
    SetValue($door, true);
    Stub::FireTimer($room, 'Window');
    $got = $did();
    check("Mehrere Innengeräte: $word", $got === [$want], $got);
    $past();
    SetValue($door, false);
    $did();
    Stub::FireTimer($room, 'Restore');
    $did();
}
$report('select/betriebsmodus', 'Cool');
setProp($room, 'WindowAction', 0);
setProp($room, 'WindowDelay', 0);
SetValue($door, true);
check('Wartezeit 0: sofort', $did() === ['power=OFF']);
$past();
setProp($room, 'AllowControl', false);
SetValue($door, false);
check('Gesperrt: nicht wieder einschalten', $did() === [] && val($room, 'WindowOpen') === false);
setProp($room, 'AllowControl', true);
$hints = [];
foreach ([0, 1, 2, 3] as $action) {
    IPS_RequestAction($room, 'WindowHint', $action);
    $hints[] = Stub::$instances[$room]->__formFields()['WindowHint']['caption'];
}
check('Hinweis passt zur Auswahl', count(array_unique($hints)) === 4 && str_contains($hints[1], 'beim Heizen mit 16 °C, beim Kühlen mit 30 °C'), $hints);
setProp($room, 'WindowContacts', json_encode([['VariableID' => $door, 'Inverted' => true]]));
check('Umgekehrt', val($room, 'WindowOpen') === true);
$text = Stub_CreateVariable(3, 'Gekippt', 'Griff Text');
setProp($room, 'WindowContacts', '[]');
setProp($room, 'WindowValueContacts', json_encode([['VariableID' => $text, 'OpenValues' => '']]));
check('Text „Gekippt“', val($room, 'WindowOpen') === true && item(form($room), 'WindowPanel')['caption'] === 'Fensterkontakte – 1 Kontakt, offen');
SetValue($text, 'Geschlossen');
check('Text „Geschlossen“', val($room, 'WindowOpen') === false);
$windowId = vid($room, 'WindowOpen');
setProp($room, 'WindowValueContacts', '[]');
check('Ohne Kontakte: Variable bleibt, Nein, Referenzen weg', vid($room, 'WindowOpen') === $windowId && val($room, 'WindowOpen') === false && Stub::$instances[$room]->__references() === []);
setProp($room, 'WindowContacts', json_encode([['VariableID' => $door, 'Inverted' => true]]));
check('Kontakt wieder eingetragen: gleiche ID', vid($room, 'WindowOpen') === $windowId && val($room, 'WindowOpen') === true);
setProp($room, 'WindowContacts', '[]');
check('Offen und dann ohne Kontakte: Nein', val($room, 'WindowOpen') === false);

// functions no longer used: their variables stay
$report('switch/power', 'ON');
$report('select/betriebsmodus', 'Heat');
$did();
$ids = [vid($room, 'Setback'), vid($room, 'UnitTarget')];
RequestAction(vid($room, 'Setback'), true);
$did();
$normal = val($room, 'Target');
check('Absenkung wirkt', val($room, 'UnitTarget') === $normal - 2.0, $targets());
setProp($room, 'SetbackDelta', 0);
$did();
check('Absenkung 0: gleiche IDs, Aus, nicht schaltbar', $ids[0] > 0 && $ids[1] > 0 && [vid($room, 'Setback'), vid($room, 'UnitTarget')] === $ids && val($room, 'Setback') === false && Stub::$objects[$ids[0]]['action'] === 0);
check('… Sollwert am Gerät wie Solltemperatur', $targets() === [$normal, $normal], $targets());
$report('number/solltemperatur', '25.0');
check('… und folgt ihr', $targets() === [25.0, 25.0], $targets());
check('… im Formular nicht änderbar', array_column(item(form($room), 'Values')['values'], 'Access', 'Ident')['Setback'] === '–');
check('… für KNX weiter genannt', array_intersect_key(array_column(json_decode(Stub::$instances[$room]->GetKNXDescription(), true)['variables'], 'role', 'ident'), ['Setback' => 0, 'UnitTarget' => 0, 'WindowOpen' => 0]) == ['Setback' => 'switch', 'UnitTarget' => 'temperature', 'WindowOpen' => 'window_open']);
setProp($room, 'SetbackDelta', 2);
check('Wieder 2: gleiche IDs, schaltbar, aus', [vid($room, 'Setback'), vid($room, 'UnitTarget')] === $ids && Stub::$objects[$ids[0]]['action'] === $room && val($room, 'Setback') === false && $did() === []);
setProp($room, 'SetbackDelta', 0);
setProp($room, 'Values', json_encode([['Show' => false, 'Ident' => 'Setback'], ['Show' => false, 'Ident' => 'WindowOpen']]));
check('Abgewählt: weg, die andere bleibt', vid($room, 'Setback') === 0 && vid($room, 'WindowOpen') === 0 && vid($room, 'UnitTarget') === $ids[1]);
setProp($room, 'Values', '[]');
check('Nicht benutzt: nicht neu angelegt', vid($room, 'Setback') === 0 && vid($room, 'WindowOpen') === 0);
sent($gw);

// ---------------------------------------------------------------- folders the Module Store accepts
$folders = array_map('basename', glob(__DIR__ . '/../*', GLOB_ONLYDIR));
check('Store: jeder Ordner ist erlaubt oder ein Modul', array_filter($folders, fn(string $folder): bool => !in_array($folder, ['libs', 'docs', 'imgs', 'tests', 'actions'], true) && !is_file(__DIR__ . "/../$folder/module.json")) === [], $folders);

// ---------------------------------------------------------------- interface for connect2KNX
$knx = fn(): array => json_decode($dev ? Stub::$instances[$dev]->GetKNXDescription() : '', true);
$roles = fn(): array => array_column($knx()['variables'], 'role', 'ident');
$knxRow = fn(string $ident): array => array_column($knx()['variables'], null, 'ident')[$ident] ?? [];
setProp($dev, 'RoomSensor', $sensor);
setProp($dev, 'Values', json_encode(array_map(fn(string $ident): array => ['Show' => true, 'Ident' => $ident], array_keys(SamsungKlimaCatalog::VALUES))));
setProp($dev, 'SetbackDelta', 2);
setProp($dev, 'WindowContacts', json_encode([['VariableID' => $door, 'Inverted' => false]]));
$description = $knx();
check('KNX: Aufbau', $description['version'] === 1 && $description['device'] === 'Klimaanlage');
check('KNX: jede Variable hat eine Rolle, außer den zwei Zeitpunkten', array_diff(array_keys(SamsungKlimaCatalog::VALUES), array_keys($roles())) === array_intersect(array_keys(SamsungKlimaCatalog::VALUES), ['LastData', 'Started']), array_diff(array_keys(SamsungKlimaCatalog::VALUES), array_keys($roles())));
$climate = ['climate_on', 'climate_mode', 'setpoint', 'fan_speed', 'vane', 'climate_preset', 'room_temperature', 'climate_state', 'outdoor_temperature', 'window_open', 'fault'];
$allowed = [...$climate, 'switch', 'temperature', 'humidity', 'power', 'energy', 'current', 'voltage', 'number', 'state', 'status', 'text', 'duration'];
check('KNX: nur Rollen der Schnittstelle', array_diff($roles(), $allowed) === []);
$count = array_count_values($roles());
check('KNX: jede Klima-Rolle genau einmal', array_filter($climate, fn(string $role): bool => ($count[$role] ?? 0) !== 1) === [], $count);
check('KNX: Klima-Rollen an den richtigen Variablen', array_intersect($roles(), $climate) == ['Power' => 'climate_on', 'Mode' => 'climate_mode', 'Target' => 'setpoint', 'Fan' => 'fan_speed',
    'Swing' => 'vane', 'Preset' => 'climate_preset', 'Room' => 'room_temperature', 'State' => 'climate_state', 'Outside' => 'outdoor_temperature', 'WindowOpen' => 'window_open', 'ErrorCode' => 'fault'], $roles());
check('KNX: jede Auswahl nennt ihre Werte', array_filter(['Mode', 'Fan', 'Swing', 'Preset', 'State', 'Online'], fn(string $ident): bool => ($knxRow($ident)['values'] ?? []) === []) === []);
check('KNX: Werte der Lamellen und des Betriebszustands', $knxRow('Swing')['values'] === ['Aus', 'Vertikal', 'Horizontal', 'Beide'] && $knxRow('State')['values'][4] === 'Heizt' && $knxRow('State')['values'][8] === 'Taut ab', [$knxRow('Swing'), $knxRow('State')]);
$types = ['switch' => 0, 'state' => 0, 'climate_on' => 0, 'window_open' => 0, 'text' => 3, 'status' => 1, 'climate_mode' => 1, 'fan_speed' => 1, 'vane' => 1, 'climate_preset' => 1, 'climate_state' => 1, 'fault' => 1];
check('KNX: Rolle passt zum Variablentyp', array_filter($roles(), fn(string $role, string $ident): bool => isset($types[$role]) && Stub::$objects[vid($dev, $ident)]['vtype'] !== $types[$role], ARRAY_FILTER_USE_BOTH) === []);
check('KNX: Betriebsart', $knxRow('Mode') === ['ident' => 'Mode', 'role' => 'climate_mode', 'values' => ['Auto', 'Kühlen', 'Entfeuchten', 'Lüften', 'Heizen'], 'modes' => ['auto', 'cool', 'dry', 'fan', 'heat']], $knxRow('Mode'));
check('KNX: Zahlen als Objekt, nicht als Liste', str_contains(Stub::$instances[$dev]->GetKNXDescription(), '"modes":{"0":"auto","1":"cool"') && str_contains(Stub::$instances[$dev]->GetKNXDescription(), '"values":{"0":"Offline","1":"Online","2":"Wird geprüft"}'));
check('KNX: Abschalttimer als Zeit in Minuten', $knxRow('OffTimer') === ['ident' => 'OffTimer', 'role' => 'duration', 'unit' => 'min'], $knxRow('OffTimer'));
check('KNX: kein KNX-Datentyp, keine Ersatzzahlen', array_column($knx()['variables'], 'bus') === [] && array_column($knx()['variables'], 'dpt') === []);
check('KNX: Fenster, Absenkung, Sollwert am Gerät', array_intersect_key($roles(), ['Setback' => 0, 'UnitTarget' => 0, 'WindowOpen' => 0]) == ['Setback' => 'switch', 'UnitTarget' => 'temperature', 'WindowOpen' => 'window_open']);
foreach ($knx()['variables'] as $row) {
    $odd = array_filter(array_keys($row['values'] ?? []), fn(int $number): bool => $number < 0 || $number > 255);
    if ($odd !== []) {
        check('KNX: Zahlen 0–255 bei ' . $row['ident'], false, $odd);
    }
}
$presets = $knxRow('Preset')['values'];
receive($gw, EG . '/select/betriebsmodus/state', 'Auto');
check('KNX: alle Voreinstellungen, egal welche Betriebsart', $knxRow('Preset')['values'] === $presets && $presets[9] === 'WindFree' && $presets[3] === 'Schnell', $presets);
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Party');
check('KNX: eigene Voreinstellung ab 100', $knxRow('Preset')['values'][100] === 'Party');
setProp($dev, 'Presets', implode(', ', array_map(fn(int $i): string => "Eigen $i", range(1, 200))));
check('KNX: eigene Voreinstellungen nie über 255', max(array_keys($knxRow('Preset')['values'])) === 255 && isset($knxRow('Preset')['values'][9]) === false);
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Eigen 157');
receive($gw, EG . '/climate/klimaanlage/preset/state', 'Eigen 157');
check('Voreinstellung über der Grenze: keine Nummer, nur einmal gemerkt', val($dev, 'Preset') <= 255 && count(json_decode(Stub::$instances[$dev]->__getAttr('SeenPresets'), true)) <= 2, Stub::$instances[$dev]->__getAttr('SeenPresets'));
setProp($dev, 'Presets', SamsungKlimaCatalog::PRESET_DEFAULT);
Stub::$instances[$dev]->__setAttr('Turbo', false);
check('KNX: Turbo nur nach Meldung', !isset($knxRow('Fan')['values'][4]));
Stub::$instances[$dev]->__setAttr('Turbo', true);
check('KNX: Turbo gemeldet', $knxRow('Fan')['values'][4] === 'Turbo');
$before = $roles();
setProp($dev, 'AllowControl', false);
check('KNX: Rollen unabhängig von der Freigabe', $roles() === $before);
setProp($dev, 'AllowControl', true);
setProp($dev, 'Values', json_encode([['Show' => false, 'Ident' => 'Swing']]));
check('KNX: nur vorhandene Variablen', !isset($roles()['Swing']) && array_filter(array_keys($roles()), fn(string $ident): bool => vid($dev, $ident) === 0) === []);
$objects = Stub::$objects;
sent($gw);
Stub::$instances[$dev]->GetKNXDescription();
ob_start();
eval('foreach (IPS_GetInstanceListByModuleID("' . SamsungKlimaGUID::DEVICE . '") as $id) { echo IPS_GetName($id) . PHP_EOL . SKLIMAD_GetKNXDescription($id) . PHP_EOL . PHP_EOL; }');
$script = ob_get_clean();
check('KNX: Abfrage per Skript', str_contains($script, '{"version":1,"device":"Klimaanlage","variables":[{"ident":"Power","role":"climate_on"}'), $script);
check('KNX: beschreibt nur', Stub::$objects === $objects && sent($gw) === []);
$empty = Stub::CreateInstance('SamsungKlimaDevice');
check('KNX: leer ohne Variablen', Stub::$instances[$empty]->GetKNXDescription() === '');
check('KNX: nicht am Gateway und Konfigurator', !method_exists('SamsungKlimaGateway', 'GetKNXDescription') && !method_exists('SamsungKlimaConfigurator', 'GetKNXDescription'));

// ---------------------------------------------------------------- presets with the original names of the ESPHome component
$q = 'samsung/klima/x/original';
burst($gw, $q, ['switch/power/state' => 'ON', 'select/betriebsmodus/state' => 'Heat', 'climate/klimaanlage/preset/state' => 'none']);
$other = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => $q, 'AllowControl' => true], 0, $gw);
sent($gw);
$preset = function (int $number) use ($gw, $other): string { RequestAction(vid($other, 'Preset'), $number); buffer($other, 'Pending', '{}'); return sent($gw)[0]['Payload']; };
$says = fn(string $name) => receive($gw, "$q/climate/klimaanlage/preset/state", $name);
check('Name aus der Einstellung', $preset(2) === 'Leise');
$says('Quiet');
check('„Quiet“ gemeldet: gleiche Nummer', val($other, 'Preset') === 2);
$says('Fast');
$says('none');
check('… und so gesendet', $preset(2) === 'Quiet' && $preset(3) === 'Fast' && $preset(7) === 'Eco');
$says('Leise');
$says('none');
check('Im ESP umbenannt: letzter Name zählt', $preset(2) === 'Leise');
$says('Leise');
$says('Quiet');
$says('Leise');
$says('none');
check('Nichts doppelt gemerkt', count(json_decode(Stub::$instances[$other]->__getAttr('SeenPresets'), true)) === 3);
setProp($other, 'Presets', 'WindFree, Eco, Quiet, Sleep, Fast');
Stub::$instances[$other]->__setAttr('SeenPresets', '[]');
check('Einstellung mit Originalnamen', $preset(2) === 'Quiet' && $preset(3) === 'Fast');

$unsorted = [];
foreach (Stub::$objects as $id => $object) {
    $options = json_decode(is_array($object['profile'] ?? '') ? ($object['profile']['OPTIONS'] ?? '[]') : '[]', true) ?: [];
    $numbers = array_column($options, 'Value');
    $sorted = $numbers;
    sort($sorted);
    if ($numbers !== $sorted) {
        $unsorted[] = $object['name'] . ': ' . implode(', ', $numbers);
    }
}
check('Auswahllisten aufsteigend (WebFront zeigt sonst den falschen Eintrag)', $unsorted === [], $unsorted);
// ---------------------------------------------------------------- tile
$tq = 'samsung/klima/eg/kachel';
burst($gw, $tq, ['status' => 'online', 'switch/power/state' => 'ON', 'select/betriebsmodus/state' => 'Heat', 'number/solltemperatur/state' => '24.000', 'climate/klimaanlage/preset/state' => 'Eco',
    'climate/klimaanlage/fan_mode/state' => 'auto', 'climate/klimaanlage/swing_mode/state' => 'vertical', 'sensor/raumtemperatur/state' => '23.2', 'sensor/luftfeuchtigkeit/state' => '38',
    'sensor/au__entemperatur/state' => '7.4', 'sensor/momentanleistung/state' => '420', 'sensor/energieverbrauch/state' => '23.5', 'sensor/au__enger__t_betriebsmodus/state' => 'OP_NORMAL',
    'sensor/au__enger__t_heiz-k__hlstatus/state' => 'Heat', 'sensor/fehlercode_au__enger__t/state' => '0', 'sensor/wlan_rssi/state' => '-61', 'sensor/uptime/state' => '5000']);
$tile = Stub::CreateInstance('SamsungKlimaDevice', ['Topic' => $tq], 0, $gw);
IPS_SetName($tile, 'Klima Kachel');
(function () { $this->archive = null; })->bindTo(Stub::$instances[$tile], SamsungKlimaDevice::class)();
$page = fn(): string => Stub::$instances[$tile]->GetVisualizationTile();
$tileData = function () use ($tile): array {
    $html = Stub::$instances[$tile]->GetVisualizationTile();
    return preg_match('/<script>handleMessage\((".*")\);<\/script><\/body>/s', $html, $m) ? json_decode(json_decode($m[1]), true) : [];
};
$messages = function () use ($tile): array { $all = Stub::$visu[$tile] ?? []; Stub::$visu[$tile] = []; return array_map(fn(string $m): array => json_decode($m, true), $all); };
$command = fn(string $ident, $value) => IPS_RequestAction($tile, 'TileCommand', json_encode(['i' => $ident, 'v' => $value]));
$d = $tileData();
check('Kachel: Werte', [$d['design'], $d['ready'], $d['online'], $d['kind'], $d['state'], $d['running'], $d['room'], $d['outside'], $d['humidity'], $d['watt'], $d['target'], $d['signal'], $d['error']]
    == [0, true, 1, 'heat', 'Heizt', true, '23,2 °C', '7,4 °C', '38 %', '420 W', 24, '-61 dBm', ''], $d);
check('Kachel: gesperrt ohne Freigabe', $d['locked'] === true && $d['setback'] === null);
check('Kachel: Auswahl nur, was zur Betriebsart passt', array_column($d['choices']['Preset'][2], 1) === ['Keine', 'Sleep', 'Leise', 'Schnell', 'Eco'] && $d['choices']['Preset'][1] === 7 && $d['choices']['Mode'][1] === 4 && count($d['choices']['Fan'][2]) === 4, $d['choices']);
check('Kachel: ohne Archiv keine Auswertung', $d['today'] === null && $d['days'] === null && $d['curve'] === null);
sent($gw); $messages();
$command('Power', false);
$m = $messages();
check('Kachel: gesperrt → Hinweis statt Fehler, nichts gesendet', sent($gw) === [] && str_contains(end($m)['note']['text'] ?? '', 'nicht freigegeben'), $m);
setProp($tile, 'AllowControl', true);
Stub::FireTimer($tile, 'Tile'); $messages();
$command('Mode', 1);
$out = sent($gw); $m = $messages();
check('Kachel: Betriebsart', count($out) === 1 && $out[0]['Topic'] === "$tq/select/betriebsmodus/command" && $out[0]['Payload'] === 'Cool' && end($m)['wait'] == ['Mode' => 1] && end($m)['choices']['Mode'][1] === 4, $m);
receive($gw, "$tq/select/betriebsmodus/state", 'Cool');
receive($gw, "$tq/sensor/au__enger__t_heiz-k__hlstatus/state", 'Cool');
check('Kachel: gesammelt, erst der Timer sendet', $messages() === []);
Stub::FireTimer($tile, 'Tile');
$m = $messages();
check('Kachel: Rückmeldung, WindFree jetzt dabei', count($m) === 1 && $m[0]['wait'] === [] && $m[0]['kind'] === 'cool' && $m[0]['state'] === 'Kühlt' && in_array('WindFree', array_column($m[0]['choices']['Preset'][2], 1), true), $m);
IPS_RequestAction($tile, 'Tile', '');
check('Kachel: ohne Änderung keine Nachricht', $messages() === []);
buffer($tile, 'TileSent', explode(' ', buffer($tile, 'TileSent'))[0] . ' ' . (time() - 31));
IPS_RequestAction($tile, 'Tile', '');
check('Kachel: Zeit der letzten Daten alle 30 Sekunden', count($messages()) === 1);
foreach (['Target' => 22, 'Fan' => 3, 'Swing' => 0, 'Preset' => 9, 'Power' => false] as $ident => $value) {
    $command($ident, $value);
}
check('Kachel: alle Befehle', array_column(sent($gw), 'Payload') === ['22', 'high', 'off', 'WindFree', 'OFF']);
$command('Topic', 'x'); $command('Energy', 5); IPS_RequestAction($tile, 'TileCommand', 'kein JSON'); IPS_RequestAction($tile, 'TileCommand', '{"i":"Power","v":[1]}');
check('Kachel: anderes wird übergangen', sent($gw) === []);
$messages();
$command('Target', 40);
$m = $messages();
check('Kachel: Grenzen gelten, Hinweis im Klartext', sent($gw) === [] && str_contains(end($m)['note']['text'], 'zwischen 16 und 30'));
$command('OffTimer', 60);
$m = $messages();
check('Kachel: Abschalttimer', end($m)['offAt'] === date('H:i', time() + 3600) && end($m)['choices']['OffTimer'][1] === 60, end($m)['offAt']);
$command('OffTimer', 0);
setProp($tile, 'SetbackDelta', 2);
sent($gw); $command('Setback', true);
$d = $tileData();
check('Kachel: Absenkung', $d['setback'] === true && str_contains($d['targetText'], ','), $d['targetText']);
$command('Setback', false); setProp($tile, 'SetbackDelta', 0);
$pending = json_decode(buffer($tile, 'Pending'), true);
buffer($tile, 'Pending', json_encode(['Fan' => ['expected' => 3, 'time' => time() - 30]]));
Stub::FireTimer($tile, 'Verify');
check('Kachel: nicht übernommen', str_contains($tileData()['note']['text'] ?? '', '„Lüfterstufe“ nicht übernommen'), $tileData()['note']);
receive($gw, "$tq/sensor/fehlercode_au__enger__t/state", '101');
check('Kachel: Fehlercode', $tileData()['error'] === 'Fehlercode 101');
receive($gw, "$tq/sensor/fehlercode_au__enger__t/state", '0');
$sensor = Stub_CreateVariable(2, 21.7, 'Eigener Fühler');
setProp($tile, 'RoomSensor', $sensor);
check('Kachel: eigener Fühler geht vor', $tileData()['room'] === '21,7 °C');
setProp($tile, 'RoomSensor', 0);

// archive: consumption and curve
$panel = fn(string $name) => item(form($tile), $name);
check('Kachel: Abschnitt im Formular', $panel('TilePanel')['caption'] === 'Kachel – Standard' && str_starts_with($panel('TileHint')['caption'], 'Anlagenbild') && $panel('ArchivePanel')['caption'] === 'Archiv – 1 Variable fehlt');
IPS_RequestAction($tile, 'TileHint', 2);
check('Kachel: Text wechselt mit der Auswahl', $field($tile, 'TilePanel') === 'Kachel – Erweitert' && str_starts_with($field($tile, 'TileHint'), 'Wie Kompakt'));
setProp($tile, 'TileDesign', 2);
check('Archiv: Erweitert braucht drei Variablen', $panel('ArchivePanel')['caption'] === 'Archiv – 3 Variablen fehlen' && substr_count($panel('ArchiveLine')['caption'], '✗') === 3
    && $panel('ArchiveButton')['confirm'] === 'Archivierung für „Energieverbrauch“ (Typ „Zähler“), „Raumtemperatur“, „Solltemperatur“ einschalten?', $panel('ArchiveButton')['confirm']);
IPS_RequestAction($tile, 'Archive', '');
check('Archiv: alle drei, nur der Verbrauch als Zähler', $field($tile, 'ArchivePanel') === 'Archiv – vollständig' && Stub::$aggregation[vid($tile, 'Energy')] === 1 && (Stub::$aggregation[vid($tile, 'Room')] ?? 0) === 0 && Stub::$archived[vid($tile, 'Target')] === true);
$now = time();
foreach ([3.1, 3.62, 2.95, null, 4.02, 3.37, 2.84] as $i => $kwh) {
    if ($kwh !== null) {
        Stub::$aggregated[vid($tile, 'Energy')][] = ['TimeStamp' => strtotime('today -' . (6 - $i) . ' days'), 'Avg' => $kwh];
    }
}
$curve = [[-90000, 22.6], [-72000, 22.1], [-50000, 21.5], [-36000, 21.4], [-21600, 22.3], [-14400, 23.0], [-7200, 22.8], [-1800, 23.2]];
Stub::$logged[vid($tile, 'Room')] = array_map(fn(array $p): array => ['TimeStamp' => $now + $p[0], 'Value' => $p[1]], $curve);
Stub::$logged[vid($tile, 'Target')] = [['TimeStamp' => $now - 400000, 'Value' => 22.0], ['TimeStamp' => $now - 25000, 'Value' => 24.0]];
buffer($tile, 'TileArchive', '');
$d = $tileData();
check('Kachel: Verbrauch aus dem Archiv, Lücke bleibt Lücke', $d['today'] === '2,84 kWh' && count($d['days']) === 7 && $d['days'][3][1] === null && $d['days'][6][1] === 2.84 && $d['days'][0][0] !== '', $d['days']);
check('Kachel: Verlauf 24 Stunden, letzter Wert gilt weiter', count($d['curve']['room']) === 97 && $d['curve']['room'][0] === 22.6 && !in_array(null, $d['curve']['room'], true) && end($d['curve']['room']) === 23.2 && $d['curve']['target'][0] == 22 && end($d['curve']['target']) == 24, $d['curve']);
Stub::$logged[vid($tile, 'Room')] = array_slice(Stub::$logged[vid($tile, 'Room')], 4);
buffer($tile, 'TileArchive', '');
$d = $tileData();
check('Kachel: vor dem ersten Wert keine Linie', $d['curve']['room'][0] === null && end($d['curve']['room']) === 23.2);
Stub::$aggregation[vid($tile, 'Energy')] = 0;
buffer($tile, 'TileArchive', '');
check('Kachel: Energie nur als Zähler', $tileData()['today'] === null && $tileData()['days'] === null && $tileData()['curve'] !== null);
Stub::$aggregation[vid($tile, 'Energy')] = 1;
setProp($tile, 'TileDesign', 1);
$d = $tileData();
check('Kachel: Kompakt nur mit dem Verbrauch von heute', $d['today'] === '2,84 kWh' && $d['days'] === null && $d['curve'] === null);
check('Kachel: nur lesen im Archiv', array_filter(Stub::$log, fn($l) => str_contains($l, 'AC_GetLoggedValues')) === []);
receive($gw, "$tq/status", 'offline');
check('Kachel: offline', in_array($tileData()['online'], [0, 2], true));
receive($gw, "$tq/status", 'online');
$new = Stub::CreateInstance('SamsungKlimaDevice');
check('Kachel: noch nicht eingerichtet', str_contains(Stub::$instances[$new]->GetVisualizationTile(), '\\"ready\\":false'));
check('Kachel: Seite ohne fremde Adressen', !preg_match('~(src|href)\s*=|https?://|@import~', str_replace('http://www.w3.org', '', $page())));
check('Kachel: jeder Text der Seite kommt vom Modul', array_diff(array_unique((preg_match_all('/\bl\.([a-zA-Z]+)/', (string) file_get_contents("$root/SamsungKlimaDevice/module.html"), $mm) ? $mm[1] : [])), array_keys($tileData()['l'])) === [], $mm[1] ?? []);
if (($file = getenv('TILE_DATA')) !== false) { // for pictures of the tile
    setProp($tile, 'TileDesign', 2);
    file_put_contents($file, json_encode($tileData()));
}

check('Alle Texte übersetzt', Stub::$missingTranslations === [], array_keys(Stub::$missingTranslations));
check('Archiv: keine Warnung von Symcon', array_filter(Stub::$log, fn($l) => str_contains($l, 'AC_SetAggregationType')) === []);
check('Kein Buffer zu groß', array_filter(Stub::$log, fn($l) => str_contains($l, '[WARNUNG] Buffer')) === []);
echo "$passed Prüfungen bestanden, $failed Fehler" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
