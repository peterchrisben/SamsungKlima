<?php

declare(strict_types=1);

/*
 * Samsung Klima – Symcon module for Samsung air conditioners with an ESP32 (ESPHome) at the F1/F2 bus
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Gateway: receives the values by MQTT (ESPHome sends them by itself, nothing is polled), finds the air
 * conditioners by their topics and hands the values to the instances ("Samsung Klima Gerät"). Commands go out
 * here too – further ways to connect only have to be added in this module, the air conditioners stay as they are.
 */

require_once __DIR__ . '/../libs/SamsungKlimaVersion.php';
require_once __DIR__ . '/../libs/SamsungKlimaGUID.php';
require_once __DIR__ . '/../libs/SamsungKlimaCatalog.php';
require_once __DIR__ . '/../libs/SamsungKlimaReferences.php';
require_once __DIR__ . '/../libs/SamsungKlimaPushTargets.php';

class SamsungKlimaGateway extends IPSModule
{
    use SamsungKlimaReferences;
    use SamsungKlimaPushTargets;

    private const STATUS_NO_PARENT = 201;
    private const WATCH_MS = 60000;
    private const FORGET_AFTER = 7 * 86400;   // air conditioner without instance and without messages leaves the list
    private const SEEN_EVERY = 3600;          // write "last seen" at most hourly (attribute)
    private const RETAINED_MS = 1000;         // fetch the stored values of the MQTT server a moment later, never while it sends
    private const OFFLINE_BELIEVED = 10;      // seconds: a value later than this after "offline" proves that the ESP is back
    private const CANDIDATES_MAX = 50;        // other ESPHome devices that are no air conditioner (yet)
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(SamsungKlimaGUID::MQTT_SERVER);
        $this->RegisterPropertyInteger('PushVisu1', 0); // targets of push messages (tile visualization, WebFront, Pushover)
        $this->RegisterPropertyInteger('PushVisu2', 0);
        $this->RegisterAttributeString('Devices', '{}'); // prefix => {entities, seen}: found air conditioners
        $this->RegisterTimer('Watch', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Watch\', \'\');');
        $this->RegisterTimer('Retained', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Retained\', \'\');');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // A new gateway is often connected to the MQTT server only after ApplyChanges
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->WatchServer();
        $this->SyncReferences([$this->ReadPropertyInteger('PushVisu1'), $this->ReadPropertyInteger('PushVisu2')]);
        // Only topics that can carry values or the state of an ESP – debug logs of ESPHome stay outside
        $this->SetReceiveDataFilter('.*"Topic":"[^"]*(climate|sensor|switch|number|select|status)[^"]*".*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->SetTimerInterval('Watch', self::WATCH_MS);
        $this->Watch();
        $this->SetTimerInterval('Retained', self::RETAINED_MS);
        $this->SendToDevice('*', ['Event' => 'refresh']);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->ApplyChanges();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === (int) $this->GetBuffer('Server')) {
                    $this->Watch();
                    $this->SetTimerInterval('Retained', self::RETAINED_MS);
                }
                break;
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Watch':
                $this->Watch();
                return;
            case 'Retained':
                $this->SetTimerInterval('Retained', 0);
                $this->LoadRetained();
                return;
            case 'TargetTest':
                $this->TargetTest((string) $Value);
                return;
            case 'TargetKind':
                $field = json_decode((string) $Value, true);
                if (is_array($field) && in_array($field[0] ?? '', ['PushVisu1Kind', 'PushVisu2Kind'], true)) {
                    $this->UpdateFormField($field[0], 'caption', $this->TargetKindText((int) ($field[1] ?? 0)));
                }
                return;
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'][0]['caption'] = $this->OverviewText();
        $form['elements'][1] = $this->FillNotifyPanel($form['elements'][1]);
        $configurator = $this->ConfiguratorID();
        $rows = $this->DeviceRows();
        foreach ($form['actions'] as &$item) {
            if (($item['name'] ?? '') === 'ConfiguratorRow') {
                // Either the button to create it or the one to open it
                $item['items'] = array_values(array_filter($item['items'], static function (array $button) use ($configurator): bool {
                    return ($button['name'] ?? '') !== ($configurator > 0 ? 'CreateConfigurator' : 'OpenConfigurator');
                }));
                foreach ($item['items'] as &$button) {
                    if (($button['name'] ?? '') === 'OpenConfigurator') {
                        $button['objectID'] = $configurator;
                    }
                }
                unset($button);
            } elseif (($item['name'] ?? '') === 'Devices') {
                $item['values'] = $rows;
                $item['rowCount'] = min(max(count($rows), 3), 15);
            }
        }
        unset($item);
        return json_encode(SamsungKlimaVersion::Append($form), self::JSON_FLAGS);
    }

    private function FillNotifyPanel(array $panel): array
    {
        $names = array_map('IPS_GetName', $this->PushTargets());
        $panel['caption'] = sprintf($this->Translate('Notifications – %s'), $names === [] ? $this->Translate('no target set') : implode(', ', $names));
        foreach ($panel['items'] as &$row) {
            foreach ($row['items'] ?? [] as $index => $item) {
                if (in_array($item['name'] ?? '', ['PushVisu1Kind', 'PushVisu2Kind'], true)) {
                    $row['items'][$index]['caption'] = $this->TargetKindText($this->ReadPropertyInteger(substr($item['name'], 0, -4)));
                }
            }
        }
        unset($row);
        return $panel;
    }

    /** Messages of the MQTT server. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $topic = (string) $data['Topic'];
        $payload = trim(SamsungKlimaCatalog::Text((string) ($data['Payload'] ?? '')));
        if ($this->GetStatus() !== 102) {
            $this->Watch(); // a message proves the connection
        }
        if (str_ends_with($topic, '/status')) {
            $state = strtolower($payload);
            if ($state === 'online' || $state === 'offline') {
                $this->HandleValue(substr($topic, 0, -strlen('/status')), 'status', $state);
            }
            return '';
        }
        $parts = SamsungKlimaCatalog::SplitTopic($topic);
        if ($parts !== null) {
            [$prefix, $entity, $sub] = $parts;
            $this->HandleValue($prefix, $sub === '' ? $entity : $entity . '/' . $sub, $payload);
        }
        return '';
    }

    /** Requests of the air conditioners and the configurator. */
    public function ForwardData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data)) {
            return '';
        }
        $prefix = (string) ($data['Topic'] ?? '');
        switch ($data['Function'] ?? '') {
            case 'Data':
                if ($prefix === '') {
                    return '';
                }
                $device = $this->Devices()[$prefix] ?? null;
                if ($device === null) {
                    $device = $this->Register($prefix);
                    $this->SetTimerInterval('Retained', self::RETAINED_MS);
                }
                return json_encode(['Entities' => $device['entities'], 'Values' => $this->Values($prefix), 'PushTargets' => array_map('IPS_GetName', $this->PushTargets())], self::JSON_FLAGS);
            case 'Devices':
                return json_encode($this->DeviceList(), self::JSON_FLAGS);
            case 'Push':
                $result = $this->SendPush((string) ($data['Title'] ?? ''), (string) ($data['Text'] ?? ''));
                return json_encode(['errors' => $result['errors'], 'result' => $this->PushResultText($result)], self::JSON_FLAGS);
            case 'Write':
                return json_encode($this->Write($prefix, (string) ($data['Path'] ?? ''), (string) ($data['Payload'] ?? '')), self::JSON_FLAGS);
        }
        return '';
    }

    /**
     * Creates the "Samsung Klima Konfigurator" at this gateway (button with confirmation in the form) and returns
     * its ID. If there is one already, returns that one.
     */
    public function CreateConfigurator(): int
    {
        $existing = $this->ConfiguratorID();
        if ($existing > 0) {
            return $existing;
        }
        $id = IPS_CreateInstance(SamsungKlimaGUID::CONFIGURATOR);
        // With several gateways Symcon could otherwise pick another one
        if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
            if (IPS_GetInstance($id)['ConnectionID'] > 0) {
                IPS_DisconnectInstance($id);
            }
            IPS_ConnectInstance($id, $this->InstanceID);
        }
        IPS_SetName($id, $this->Translate('Samsung Klima Configurator'));
        $this->LogMessage(sprintf($this->Translate('Configurator created (%d).'), $id), KL_NOTIFY);
        $this->ReloadForm();
        return $id;
    }

    // ------------------------------------------------------------ values

    private function HandleValue(string $prefix, string $entity, string $value): void
    {
        $devices = $this->Devices();
        if (!isset($devices[$prefix])) {
            $this->CollectCandidate($prefix, $entity, $value);
            return;
        }
        $this->SendDebug($prefix, $entity . ' = ' . $value, 0);
        $this->StoreValue($prefix, $entity, $value);
        if ($entity !== 'status' && $this->IsBack($prefix)) {
            $this->SendDebug($prefix, 'sends values again after "offline" – taken as online', 0);
            $this->HandleValue($prefix, 'status', 'online');
        }
        $this->SetBuffer('LastMessage', (string) time());

        $isNew = $entity !== 'status' && !in_array($entity, $devices[$prefix]['entities'], true);
        if ($isNew || time() - (int) $devices[$prefix]['seen'] > self::SEEN_EVERY) {
            $this->UpdateDevice($prefix, $entity);
        }
        $this->SendToDevice($prefix, $isNew ? ['Event' => 'refresh'] : ['Event' => 'value', 'Entity' => $entity, 'Value' => $value]);
    }

    /** Devices that have not shown to be an air conditioner: keep their values until they do. */
    private function CollectCandidate(string $prefix, string $entity, string $value): void
    {
        $found = $this->Locked('Candidates', function () use ($prefix, $entity, $value): ?array {
            $candidates = json_decode($this->GetBuffer('Candidates'), true);
            $candidates = is_array($candidates) ? $candidates : [];
            $values = $candidates[$prefix] ?? [];
            $values[$entity] = $value;
            unset($candidates[$prefix]);
            if ($this->IsAirConditioner(array_map('strval', array_keys($values)))) {
                $this->SetBuffer('Candidates', json_encode($candidates, self::JSON_FLAGS));
                return $values;
            }
            $candidates[$prefix] = $values; // newest last, the oldest one drops out
            $this->SetBuffer('Candidates', json_encode(array_slice($candidates, -self::CANDIDATES_MAX, null, true), self::JSON_FLAGS));
            return null;
        });
        if ($found === null) {
            return;
        }
        $this->SendDebug('Found', $prefix, 0);
        $entities = array_values(array_diff(array_map('strval', array_keys($found)), ['status']));
        $found[SamsungKlimaCatalog::ANY_TIME] = time();
        $found[SamsungKlimaCatalog::DATA_TIME] = time(); // recognised by a value of the air conditioner itself
        $this->SetBuffer($this->ValuesBuffer($prefix), json_encode($found, self::JSON_FLAGS));
        $this->SetBuffer('LastMessage', (string) time());
        $this->Register($prefix, $entities);
        $this->SetTimerInterval('Retained', self::RETAINED_MS); // values that only come on a change
        $this->SendToDevice($prefix, ['Event' => 'refresh']);
    }

    /**
     * Fetches the values the MQTT server has stored. ESPHome sends some of them only when they change (switches) or
     * when it connects (version, address) – a new instance would otherwise miss them until then. Values received
     * meanwhile are newer and stay; the time of the last message is not touched, stored values can be old.
     */
    private function LoadRetained(): void
    {
        $server = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($server === 0 || !$this->HasActiveParent() || !function_exists('MQTT_GetRetainedMessageTopicList')
            || IPS_GetInstance($server)['ModuleInfo']['ModuleID'] !== SamsungKlimaGUID::MQTT_SERVER) {
            return;
        }
        $found = [];
        foreach ((array) @MQTT_GetRetainedMessageTopicList($server) as $topic) {
            $topic = (string) $topic;
            if (str_ends_with($topic, '/status')) {
                $prefix = substr($topic, 0, -strlen('/status'));
                $entity = 'status';
            } else {
                $parts = SamsungKlimaCatalog::SplitTopic($topic);
                if ($parts === null || $parts[1] === 'sensor/uptime') {
                    continue; // an old uptime would give a wrong start time, the ESP sends it every minute anyway
                }
                $prefix = $parts[0];
                $entity = $parts[2] === '' ? $parts[1] : $parts[1] . '/' . $parts[2];
            }
            $found[$prefix][$entity] = $topic;
        }
        foreach ($found as $prefix => $topics) {
            $prefix = (string) $prefix;
            $entities = array_values(array_diff(array_keys($topics), ['status']));
            if (!isset($this->Devices()[$prefix]) && !$this->IsAirConditioner($entities)) {
                continue;
            }
            $values = [];
            foreach ($topics as $entity => $topic) {
                $message = @MQTT_GetRetainedMessage($server, $topic);
                if (is_array($message) && isset($message['Payload'])) {
                    $text = trim(SamsungKlimaCatalog::Text((string) $message['Payload']));
                    $values[$entity] = $entity === 'status' ? strtolower($text) : $text;
                }
            }
            $this->AddRetained($prefix, $values);
        }
    }

    private function AddRetained(string $prefix, array $values): void
    {
        $missing = $this->Locked('Values', function () use ($prefix, $values): array {
            $known = $this->Values($prefix);
            $missing = array_diff_key($values, $known);
            if ($missing !== []) {
                $this->SetBuffer($this->ValuesBuffer($prefix), json_encode($known + $missing, self::JSON_FLAGS));
            }
            return $missing;
        });
        if ($missing === []) {
            return;
        }
        $this->SendDebug('Stored values', $prefix . ': ' . implode(', ', array_keys($missing)), 0);
        $this->Register($prefix);
        $this->Locked('Devices', function () use ($prefix, $missing): void {
            $devices = $this->Devices();
            $entities = array_diff(array_keys($missing), ['status']);
            $devices[$prefix]['entities'] = array_values(array_unique(array_merge($devices[$prefix]['entities'], $entities)));
            $this->WriteAttributeString('Devices', json_encode($devices, self::JSON_FLAGS));
        });
        $this->SendToDevice($prefix, ['Event' => 'refresh']);
    }

    /** Climate entity – or both evaporator temperatures, which only an air conditioner has. */
    private function IsAirConditioner(array $entities): bool
    {
        return SamsungKlimaCatalog::ClimateEntity($entities) !== null
            || (SamsungKlimaCatalog::Resolve('EvaIn', $entities, []) !== null && SamsungKlimaCatalog::Resolve('EvaOut', $entities, []) !== null);
    }

    /** Adds an air conditioner to the list (found by its messages or entered by hand in an instance). */
    private function Register(string $prefix, array $entities = []): array
    {
        return $this->Locked('Devices', function () use ($prefix, $entities): array {
            $devices = $this->Devices();
            $devices[$prefix] ??= ['entities' => $entities, 'seen' => time()];
            ksort($devices);
            $this->WriteAttributeString('Devices', json_encode($devices, self::JSON_FLAGS));
            return $devices[$prefix];
        });
    }

    private function UpdateDevice(string $prefix, string $entity): void
    {
        $this->Locked('Devices', function () use ($prefix, $entity): void {
            $devices = $this->Devices();
            if (!isset($devices[$prefix])) {
                return;
            }
            if ($entity !== 'status' && !in_array($entity, $devices[$prefix]['entities'], true)) {
                $devices[$prefix]['entities'][] = $entity;
            }
            $devices[$prefix]['seen'] = time();
            $this->WriteAttributeString('Devices', json_encode($devices, self::JSON_FLAGS));
        });
    }

    /**
     * An ESP that comes back quickly says "online" before the MQTT server gives up its old connection and publishes
     * the last will "offline" of it. Nothing would ever correct that, so later values do.
     */
    private function IsBack(string $prefix): bool
    {
        $values = $this->Values($prefix);
        return ($values['status'] ?? '') === 'offline'
            && time() - (int) ($values[SamsungKlimaCatalog::OFFLINE_TIME] ?? 0) > self::OFFLINE_BELIEVED;
    }

    private function StoreValue(string $prefix, string $entity, string $value): void
    {
        $this->Locked('Values', function () use ($prefix, $entity, $value): void {
            $values = $this->Values($prefix);
            $values[$entity] = $value;
            if ($entity === 'status' && $value === 'offline') {
                $values[SamsungKlimaCatalog::OFFLINE_TIME] = time();
            }
            $values[SamsungKlimaCatalog::ANY_TIME] = time();
            if (!SamsungKlimaCatalog::IsFromEsp($entity)) {
                $values[SamsungKlimaCatalog::DATA_TIME] = time();
            }
            $this->SetBuffer($this->ValuesBuffer($prefix), json_encode($values, self::JSON_FLAGS));
        });
    }

    private function Devices(): array
    {
        $devices = json_decode($this->ReadAttributeString('Devices'), true);
        return is_array($devices) ? $devices : [];
    }

    /** entity => last value (lost on a restart, ESPHome sends again). */
    private function Values(string $prefix): array
    {
        $values = json_decode($this->GetBuffer($this->ValuesBuffer($prefix)), true);
        return is_array($values) ? $values : [];
    }

    private function ValuesBuffer(string $prefix): string
    {
        return 'Values_' . md5($prefix);
    }

    /** Several messages can arrive at the same time: read – change – write one after the other. */
    private function Locked(string $name, callable $work)
    {
        $key = 'SamsungKlima' . $this->InstanceID . '_' . $name;
        $entered = IPS_SemaphoreEnter($key, 2000);
        try {
            return $work();
        } finally {
            if ($entered) {
                IPS_SemaphoreLeave($key);
            }
        }
    }

    private function SendToDevice(string $prefix, array $data): void
    {
        // The key instead of the prefix in the filter: no trouble with slashes and special characters
        $data = ['DataID' => SamsungKlimaGUID::TO_DEVICE, 'Key' => $prefix === '*' ? 'all' : md5($prefix)] + $data;
        $this->SendDataToChildren(json_encode($data, self::JSON_FLAGS));
    }

    // ------------------------------------------------------------ control

    /** Sends a command; the caller waits for the value the device reports back. */
    private function Write(string $prefix, string $path, string $payload): array
    {
        if ($prefix === '' || $path === '') {
            return ['error' => $this->Translate('This value cannot be changed.')];
        }
        if (!$this->HasActiveParent()) {
            return ['error' => $this->Translate('The MQTT server is not active.')];
        }
        if (($this->Values($prefix)['status'] ?? '') === 'offline') {
            return ['error' => $this->Translate('The ESP of the air conditioner is offline.')];
        }
        $topic = $prefix . '/' . $path . '/command';
        $this->SendDebug('Send ' . $topic, $payload, 0);
        // Never retained: otherwise the command would run again after every restart of the ESP
        $this->SendDataToParent(json_encode([
            'DataID'           => SamsungKlimaGUID::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => $topic,
            'Payload'          => mb_convert_encoding($payload, 'UTF-8', 'ISO-8859-1') // byte by byte, see Catalog::Text
        ]));
        return ['ok' => true];
    }

    // ------------------------------------------------------------ status and form

    private function WatchServer(): void
    {
        $before = (int) $this->GetBuffer('Server');
        $now = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($before === $now) {
            return;
        }
        if ($before > 0) {
            $this->UnregisterMessage($before, IM_CHANGESTATUS);
        }
        if ($now > 0) {
            $this->RegisterMessage($now, IM_CHANGESTATUS);
        }
        $this->SetBuffer('Server', (string) $now);
    }

    private function Watch(): void
    {
        $status = $this->HasActiveParent() ? 102 : self::STATUS_NO_PARENT;
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
        $this->ForgetOld();
    }

    private function ForgetOld(): void
    {
        $instances = $this->Instances();
        $isOld = static function (array $device, string $prefix) use ($instances): bool {
            return !isset($instances[$prefix]) && time() - (int) $device['seen'] > self::FORGET_AFTER;
        };
        if (array_filter($this->Devices(), $isOld, ARRAY_FILTER_USE_BOTH) === []) {
            return;
        }
        $this->Locked('Devices', function () use ($isOld): void {
            $keep = array_filter($this->Devices(), static function (array $device, string $prefix) use ($isOld): bool {
                return !$isOld($device, $prefix);
            }, ARRAY_FILTER_USE_BOTH);
            $this->WriteAttributeString('Devices', $keep === [] ? '{}' : json_encode($keep, self::JSON_FLAGS));
        });
    }

    /** prefix => instance ID of the air conditioners at this gateway. */
    private function Instances(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(SamsungKlimaGUID::DEVICE) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $this->InstanceID) {
                $topic = trim(trim((string) IPS_GetProperty($id, 'Topic')), '/');
                if ($topic !== '') {
                    $result[$topic] ??= $id;
                }
            }
        }
        return $result;
    }

    private function ConfiguratorID(): int
    {
        foreach (IPS_GetInstanceListByModuleID(SamsungKlimaGUID::CONFIGURATOR) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $this->InstanceID) {
                return $id;
            }
        }
        return 0;
    }

    /** Found air conditioners for the configurator. */
    private function DeviceList(): array
    {
        $list = [];
        foreach (array_keys($this->Devices()) as $prefix) {
            $prefix = (string) $prefix;
            $list[] = ['Topic' => $prefix, 'Name' => $this->SuggestedName($prefix), 'Connection' => $this->ConnectionText($prefix)];
        }
        return $list;
    }

    private function SuggestedName(string $prefix): string
    {
        return trim(sprintf($this->Translate('Air conditioner %s'), SamsungKlimaCatalog::PlaceFromTopic($prefix)));
    }

    /** true/false = the ESP reported itself, null = nothing heard since the start of Symcon. */
    private function IsOnline(string $prefix): ?bool
    {
        $values = $this->Values($prefix);
        return $values === [] ? null : ($values['status'] ?? 'online') !== 'offline';
    }

    private function ConnectionText(string $prefix): string
    {
        $online = $this->IsOnline($prefix);
        return $online === null ? '–' : $this->Translate($online ? 'Online' : 'Offline');
    }

    private function DeviceRows(): array
    {
        $rows = [];
        $instances = $this->Instances();
        foreach ($this->Devices() as $prefix => $device) {
            $prefix = (string) $prefix;
            $id = $instances[$prefix] ?? 0;
            $mapping = [];
            foreach ($id > 0 ? (json_decode((string) IPS_GetProperty($id, 'Mapping'), true) ?: []) : [] as $row) {
                $mapping[(string) ($row['Ident'] ?? '')] = (string) ($row['Entity'] ?? '');
            }
            $online = $this->IsOnline($prefix);
            $read = function (string $ident) use ($prefix, $device, $mapping): ?string {
                $entity = SamsungKlimaCatalog::Resolve($ident, $device['entities'], $mapping);
                return $entity === null ? null : ($this->Values($prefix)[$entity] ?? null);
            };
            $rows[] = [
                'Name'       => $id > 0 ? IPS_GetName($id) : $this->SuggestedName($prefix),
                'Connection' => $this->ConnectionText($prefix),
                'State'      => $online ? $this->StateText($read('Power'), $read('Mode')) : '–',
                'Room'       => $online ? $this->NumberText($this->ExternalRoom($id) ?? $read('Room'), 1, ' °C') : '–',
                'Target'     => $online ? $this->NumberText($read('Target'), 0, ' °C') : '–',
                'Power'      => $online ? $this->NumberText($read('PowerNow'), 0, ' W') : '–',
                'Instance'   => $id > 0 ? sprintf($this->Translate('created (%d)'), $id) : $this->Translate('not yet')
            ];
        }
        return $rows;
    }

    /** Value of the own room sensor chosen in the air conditioner, null = none. */
    private function ExternalRoom(int $id): ?string
    {
        $sensor = $id > 0 ? (int) IPS_GetProperty($id, 'RoomSensor') : 0;
        return $sensor > 0 && IPS_VariableExists($sensor) ? (string) GetValue($sensor) : null;
    }

    private function StateText(?string $power, ?string $mode): string
    {
        if ($power === null) {
            return '–';
        }
        if (strtolower($power) === 'off') {
            return $this->Translate('Off');
        }
        $number = SamsungKlimaCatalog::MODE_WORDS[strtolower((string) $mode)] ?? null;
        return $this->Translate($number === null ? 'On' : SamsungKlimaCatalog::MODES[$number]);
    }

    private function NumberText(?string $raw, int $digits, string $unit): string
    {
        $number = $raw === null ? null : SamsungKlimaCatalog::Number($raw);
        return $number === null ? '–' : number_format($number, $digits, $this->Translate('.'), '') . $unit;
    }

    private function OverviewText(): string
    {
        if (!$this->HasActiveParent()) {
            return '● ' . $this->Translate('No connection to the MQTT server – check the MQTT server at the top ("Change gateway").');
        }
        $devices = array_map('strval', array_keys($this->Devices()));
        if ($devices === []) {
            return '● ' . $this->Translate('Connected – waiting for messages of an air conditioner. In ESPHome the MQTT server of Symcon must be entered as broker.');
        }
        $online = count(array_filter($devices, function (string $prefix): bool {
            return $this->IsOnline($prefix) === true;
        }));
        $parts = [
            '● ' . $this->Translate('Connected'),
            count($devices) === 1 ? $this->Translate('1 air conditioner found') : sprintf($this->Translate('%d air conditioners found'), count($devices)),
            sprintf($this->Translate('%d online'), $online)
        ];
        $last = (int) $this->GetBuffer('LastMessage');
        if ($last > 0) {
            $parts[] = sprintf($this->Translate('last message %s'), date('H:i', $last));
        }
        return implode('  ·  ', $parts);
    }
}
