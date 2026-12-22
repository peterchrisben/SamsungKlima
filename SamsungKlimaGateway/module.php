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

class SamsungKlimaGateway extends IPSModule
{
    private const STATUS_NO_PARENT = 201;
    private const WATCH_MS = 60000;
    private const FORGET_AFTER = 7 * 86400;   // air conditioner without instance and without messages leaves the list
    private const SEEN_EVERY = 3600;          // write "last seen" at most hourly (attribute)
    private const CANDIDATES_MAX = 50;        // other ESPHome devices that are no air conditioner (yet)
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(SamsungKlimaGUID::MQTT_SERVER);
        $this->RegisterAttributeString('Devices', '{}'); // prefix => {entities, seen}: found air conditioners
        $this->RegisterTimer('Watch', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Watch\', \'\');');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Only topics that can carry values or the state of an ESP – debug logs of ESPHome stay outside
        $this->SetReceiveDataFilter('.*"Topic":"[^"]*(climate|sensor|switch|number|select|status)[^"]*".*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->SetTimerInterval('Watch', self::WATCH_MS);
        $this->Watch();
        $this->SendToDevice('*', ['Event' => 'refresh']);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident !== 'Watch') {
            throw new Exception('Invalid ident: ' . $Ident);
        }
        $this->Watch();
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'][0]['caption'] = $this->OverviewText();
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

    /** Messages of the MQTT server. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $topic = (string) $data['Topic'];
        $payload = trim((string) ($data['Payload'] ?? ''));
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
                $device = $this->Devices()[$prefix] ?? $this->Register($prefix);
                return json_encode(['Entities' => $device['entities'], 'Values' => $this->Values($prefix)], self::JSON_FLAGS);
            case 'Devices':
                return json_encode($this->DeviceList(), self::JSON_FLAGS);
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

    private function StoreValue(string $prefix, string $entity, string $value): void
    {
        $this->Locked('Values', function () use ($prefix, $entity, $value): void {
            $values = $this->Values($prefix);
            $values[$entity] = $value;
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
            'Payload'          => $payload
        ]));
        return ['ok' => true];
    }

    // ------------------------------------------------------------ status and form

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
                'Room'       => $online ? $this->NumberText($read('Room'), 1, ' °C') : '–',
                'Target'     => $online ? $this->NumberText($read('Target'), 0, ' °C') : '–',
                'Power'      => $online ? $this->NumberText($read('PowerNow'), 0, ' W') : '–',
                'Instance'   => $id > 0 ? sprintf($this->Translate('created (%d)'), $id) : $this->Translate('not yet')
            ];
        }
        return $rows;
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
