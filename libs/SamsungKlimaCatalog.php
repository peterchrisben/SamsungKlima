<?php

declare(strict_types=1);

/**
 * All values the module knows and where they come from.
 *
 * ESPHome publishes every value as <prefix>/<kind>/<name>/state. The names come from the ESPHome configuration of
 * the user, so each value has a list of usual names; the first one the device reports is used. Other names can be
 * assigned in the form. "@mode" etc. are the values of the climate entity (<prefix>/climate/<name>/mode/state).
 */
final class SamsungKlimaCatalog
{
    public const GROUP_OPERATION = 'Operation';
    public const GROUP_MEASURE   = 'Measurements';
    public const GROUP_ENERGY    = 'Energy';
    public const GROUP_DEVICE    = 'Device';

    /** Topic parts of ESPHome that carry values. */
    public const KINDS = ['climate', 'sensor', 'binary_sensor', 'switch', 'number', 'select'];

    /**
     * ident => [group, name, variable type, display kind, position, basic selection, sources].
     * Without sources the module provides the value itself.
     */
    public const VALUES = [
        'Power'       => [self::GROUP_OPERATION, 'On/off', VARIABLETYPE_BOOLEAN, 'onoff', 10, true, ['switch/power', '@mode']],
        'Mode'        => [self::GROUP_OPERATION, 'Mode', VARIABLETYPE_INTEGER, 'mode', 11, true, ['select/betriebsmodus', 'select/mode', '@mode']],
        'Target'      => [self::GROUP_OPERATION, 'Target temperature', VARIABLETYPE_FLOAT, 'target', 12, true, ['number/solltemperatur', 'number/target_temperature', '@target_temperature']],
        'Fan'         => [self::GROUP_OPERATION, 'Fan speed', VARIABLETYPE_INTEGER, 'fan', 13, true, ['@fan_mode']],
        'Swing'       => [self::GROUP_OPERATION, 'Louvres', VARIABLETYPE_INTEGER, 'swing', 14, true, ['@swing_mode']],
        'Preset'      => [self::GROUP_OPERATION, 'Preset', VARIABLETYPE_INTEGER, 'preset', 15, true, ['@preset']],
        'DryComfort'  => [self::GROUP_OPERATION, 'Dry comfort', VARIABLETYPE_BOOLEAN, 'onoff', 16, true, ['switch/trocknen_komfort', 'switch/dry_comfort']],
        'Clean'       => [self::GROUP_OPERATION, 'Automatic cleaning', VARIABLETYPE_BOOLEAN, 'onoff', 17, true, ['switch/automatische_reinigung', 'switch/automatic_cleaning']],

        'Room'        => [self::GROUP_MEASURE, 'Room temperature', VARIABLETYPE_FLOAT, 'temp', 30, true, ['sensor/raumtemperatur', 'sensor/room_temperature', '@current_temperature']],
        'RoomExtern'  => [self::GROUP_MEASURE, 'Room temperature external', VARIABLETYPE_FLOAT, 'temp', 35, true, []], // only with an own sensor
        'Humidity'    => [self::GROUP_MEASURE, 'Humidity', VARIABLETYPE_FLOAT, 'humidity', 31, true, ['sensor/luftfeuchtigkeit', 'sensor/room_humidity']],
        'Outside'     => [self::GROUP_MEASURE, 'Outside temperature', VARIABLETYPE_FLOAT, 'temp', 32, true, ['sensor/au__entemperatur', 'sensor/aussentemperatur', 'sensor/outdoor_temperature']],
        'EvaIn'       => [self::GROUP_MEASURE, 'Evaporator inlet', VARIABLETYPE_FLOAT, 'temp', 33, false, ['sensor/verdampfer_eintritt', 'sensor/indoor_eva_in_temperature']],
        'EvaOut'      => [self::GROUP_MEASURE, 'Evaporator outlet', VARIABLETYPE_FLOAT, 'temp', 34, false, ['sensor/verdampfer_austritt', 'sensor/indoor_eva_out_temperature']],

        'PowerNow'    => [self::GROUP_ENERGY, 'Current power', VARIABLETYPE_FLOAT, 'watt', 40, true, ['sensor/momentanleistung', 'sensor/outdoor_instantaneous_power']],
        'Energy'      => [self::GROUP_ENERGY, 'Energy consumption', VARIABLETYPE_FLOAT, 'kwh', 41, true, ['sensor/energieverbrauch', 'sensor/outdoor_cumulative_energy']],
        'Current'     => [self::GROUP_ENERGY, 'Current (ampere)', VARIABLETYPE_FLOAT, 'ampere', 42, false, ['sensor/stromst__rke', 'sensor/stromstaerke', 'sensor/outdoor_current']],
        'Voltage'     => [self::GROUP_ENERGY, 'Voltage', VARIABLETYPE_FLOAT, 'volt', 43, false, ['sensor/spannung', 'sensor/outdoor_voltage']],

        'Online'      => [self::GROUP_DEVICE, 'Connection', VARIABLETYPE_BOOLEAN, 'online', 60, true, []],
        'LastData'    => [self::GROUP_DEVICE, 'Last data received', VARIABLETYPE_INTEGER, 'time', 61, true, []],
        'Stale'       => [self::GROUP_DEVICE, 'Measurements outdated', VARIABLETYPE_BOOLEAN, 'yesno', 62, true, []],
        'ErrorCode'   => [self::GROUP_DEVICE, 'Error code outdoor unit', VARIABLETYPE_INTEGER, 'number', 63, true, ['sensor/fehlercode_au__enger__t', 'sensor/fehlercode_aussengeraet', 'sensor/error_code']],
        'OutdoorMode' => [self::GROUP_DEVICE, 'Operation outdoor unit', VARIABLETYPE_STRING, 'text', 64, false, ['sensor/au__enger__t_betriebsmodus', 'sensor/outdoor_operation_odu_mode']],
        'OutdoorHeat' => [self::GROUP_DEVICE, 'Heating/cooling outdoor unit', VARIABLETYPE_STRING, 'text', 65, false, ['sensor/au__enger__t_heiz-k__hlstatus', 'sensor/outdoor_operation_heatcool']],
        'Started'     => [self::GROUP_DEVICE, 'ESP started at', VARIABLETYPE_INTEGER, 'time', 66, false, ['sensor/uptime', 'sensor/laufzeit']],
        'Version'     => [self::GROUP_DEVICE, 'ESPHome version', VARIABLETYPE_STRING, 'text', 67, false, ['sensor/esphome_version', 'sensor/version']],
        'Address'     => [self::GROUP_DEVICE, 'IP address of the ESP', VARIABLETYPE_STRING, 'text', 68, false, ['sensor/ip-adresse', 'sensor/ip_address']],
        'Signal'      => [self::GROUP_DEVICE, 'WiFi signal', VARIABLETYPE_INTEGER, 'dbm', 69, false, ['sensor/wlan_rssi', 'sensor/wifi_signal']]
    ];

    /** Values that can be changed. */
    public const CONTROLS = ['Power', 'Mode', 'Target', 'Fan', 'Swing', 'Preset', 'DryComfort', 'Clean'];

    /** Values the ESP sends about itself – they say nothing about data of the air conditioner. */
    public const ESP_VALUES = ['Started', 'Version', 'Address', 'Signal'];
    public const ESP_ENTITIES = ['sensor/mac-adresse', 'sensor/wlan_ssid', 'sensor/wlan_bssid', 'sensor/mac_address', 'sensor/ssid', 'sensor/bssid'];

    /** Key in the stored values: time of the last value of the air conditioner itself. */
    public const DATA_TIME = '_data';
    /** Key in the stored values: time of the last message at all, also of the ESP itself. */
    public const ANY_TIME = '_any';

    public const TARGET_MIN = 16;
    public const TARGET_MAX = 30;

    /** Numbers of the variables, with the texts for the display. */
    public const MODES = [0 => 'Auto', 1 => 'Cooling', 2 => 'Drying', 3 => 'Fan only', 4 => 'Heating'];
    public const FANS = [0 => 'Auto', 1 => 'Low', 2 => 'Medium', 3 => 'High', 4 => 'Turbo'];
    public const SWINGS = [0 => 'Off', 1 => 'Vertical', 2 => 'Horizontal', 3 => 'Both'];

    /** Texts of ESPHome (lower case) => number. */
    public const MODE_WORDS = ['auto' => 0, 'heat_cool' => 0, 'cool' => 1, 'dry' => 2, 'fan' => 3, 'fan_only' => 3, 'heat' => 4];
    public const FAN_WORDS = ['auto' => 0, 'low' => 1, 'middle' => 2, 'medium' => 2, 'high' => 3, 'turbo' => 4];
    public const SWING_WORDS = ['off' => 0, 'vertical' => 1, 'horizontal' => 2, 'both' => 3];

    /** Texts for commands: select entity and climate entity use different words for the mode. */
    public const MODE_SELECT = [0 => 'Auto', 1 => 'Cool', 2 => 'Dry', 3 => 'Fan', 4 => 'Heat'];
    public const MODE_CLIMATE = [0 => 'auto', 1 => 'cool', 2 => 'dry', 3 => 'fan_only', 4 => 'heat'];
    public const FAN_COMMANDS = [0 => 'auto', 1 => 'low', 2 => 'middle', 3 => 'high', 4 => 'Turbo'];
    public const SWING_COMMANDS = [0 => 'off', 1 => 'vertical', 2 => 'horizontal', 3 => 'both'];

    /**
     * Presets: names are free in ESPHome. Known ones get the number of the Samsung bus, others 100, 101 … in the
     * order of the setting – so the numbers of the usual presets never change.
     */
    public const PRESET_DEFAULT = 'WindFree, Eco, Leise, Sleep, Schnellkühlung';
    public const PRESET_NUMBERS = [
        'sleep' => 1, 'schlafen' => 1, 'quiet' => 2, 'leise' => 2, 'fast' => 3, 'schnellkühlung' => 3, 'schnellkuehlung' => 3,
        'longreach' => 6, 'long reach' => 6, 'eco' => 7, 'windfree' => 9
    ];
    public const PRESET_OWN = 100;

    /**
     * Text of an MQTT message. The MQTT server hands over every byte as a character of its own, so "ü" arrives as
     * "Ã¼". Text that is correct already stays as it is.
     */
    public static function Text(string $payload): string
    {
        $bytes = mb_convert_encoding($payload, 'ISO-8859-1', 'UTF-8');
        return mb_check_encoding($payload, 'UTF-8') && mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1') === $payload && mb_check_encoding($bytes, 'UTF-8')
            ? $bytes : $payload;
    }

    /** Splits a topic: [prefix, entity, sub topic of the climate entity] – null if it carries no value. */
    public static function SplitTopic(string $topic): ?array
    {
        if (!preg_match('#^(.+)/(' . implode('|', self::KINDS) . ')/([^/]+)/(?:([^/]+)/)?state$#', $topic, $m)) {
            return null;
        }
        $sub = $m[4] ?? '';
        if (($m[2] === 'climate') !== ($sub !== '')) {
            return null; // only the climate entity has sub topics
        }
        return [$m[1], $m[2] . '/' . $m[3], $sub];
    }

    /**
     * Entity a value comes from: assigned by the user, else the first usual name the device reports; null = not reported.
     *
     * @param string[] $entities reported entities, climate values as "climate/<name>/<value>"
     * @param array<string,string> $mapping assignments of the user (ident => entity, "Climate" => climate entity)
     */
    public static function Resolve(string $ident, array $entities, array $mapping): ?string
    {
        $own = $mapping[$ident] ?? '';
        if ($own !== '') {
            return in_array($own, $entities, true) ? $own : null;
        }
        $climate = self::ClimateEntity($entities);
        foreach (self::VALUES[$ident][6] ?? [] as $source) {
            if ($source[0] === '@') {
                if ($climate === null) {
                    continue;
                }
                $source = $climate . '/' . substr($source, 1);
            }
            if (in_array($source, $entities, true)) {
                return $source;
            }
        }
        return null;
    }

    /** Values of the ESP itself (state, uptime, WiFi …) – they keep coming even if the air conditioner is silent. */
    public static function IsFromEsp(string $entity): bool
    {
        if ($entity === 'status' || in_array($entity, self::ESP_ENTITIES, true)) {
            return true;
        }
        foreach (self::ESP_VALUES as $ident) {
            if (in_array($entity, self::VALUES[$ident][6], true)) {
                return true;
            }
        }
        return false;
    }

    /** First climate entity of the device ("climate/klimaanlage"). */
    public static function ClimateEntity(array $entities): ?string
    {
        foreach ($entities as $entity) {
            if (strncmp($entity, 'climate/', 8) === 0) {
                return implode('/', array_slice(explode('/', $entity), 0, 2));
            }
        }
        return null;
    }

    /** Name from the MQTT prefix: "samsung/klima/eg/wohnzimmer" → "EG Wohnzimmer". */
    public static function PlaceFromTopic(string $prefix): string
    {
        $words = [];
        foreach (preg_split('#[/_\-\s]+#', $prefix, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (in_array(mb_strtolower($part), ['samsung', 'klima', 'klimaanlage', 'esphome', 'hvac', 'ac'], true)) {
                continue;
            }
            $words[] = mb_strlen($part) <= 2 ? mb_strtoupper($part) : mb_strtoupper(mb_substr($part, 0, 1)) . mb_substr($part, 1);
        }
        return implode(' ', $words);
    }

    /** Number in a message; null for "nan" and everything that is no number. */
    public static function Number($raw): ?float
    {
        $raw = trim((string) $raw);
        return is_numeric($raw) && is_finite((float) $raw) ? (float) $raw : null;
    }
}
