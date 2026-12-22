<?php

declare(strict_types=1);

/*
 * Samsung Klima – Symcon module for Samsung air conditioners with an ESP32 (ESPHome) at the F1/F2 bus
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Configurator ("Samsung Klima Konfigurator"): hangs below the gateway and lists the air conditioners it found.
 * "Create" makes an instance per air conditioner – Symcon connects it to the gateway above the configurator.
 */

require_once __DIR__ . '/../libs/SamsungKlimaVersion.php';
require_once __DIR__ . '/../libs/SamsungKlimaGUID.php';

class SamsungKlimaConfigurator extends IPSModule
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(SamsungKlimaGUID::GATEWAY);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        // The configurator asks when its form is opened and needs no values in between
        $this->SetReceiveDataFilter('.*"Key":"-none-".*');
    }

    public function ReceiveData($JSONString)
    {
        return '';
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $devices = null;
        if ($this->HasActiveParent()) {
            $raw = @$this->SendDataToParent(json_encode(['DataID' => SamsungKlimaGUID::TO_GATEWAY, 'Function' => 'Devices']));
            $devices = is_string($raw) ? json_decode($raw, true) : null;
        }
        if (!is_array($devices)) {
            $form['actions'] = [['type' => 'Label', 'name' => 'Overview', 'caption' => $this->Translate('No connection to the Samsung Klima Gateway – check the gateway at the top ("Change gateway").')]];
            return json_encode(SamsungKlimaVersion::Append($form), self::JSON_FLAGS);
        }
        $rows = $this->Rows($devices);
        $created = count(array_filter($rows, static function (array $row): bool {
            return $row['instanceID'] > 0;
        }));
        $form['actions'][0]['caption'] = $devices === []
            ? $this->Translate('No air conditioner found yet.')
            : sprintf($this->Translate('Air conditioners found: %d, created: %d.'), count($devices), $created);
        $form['actions'][1]['values'] = $rows;
        return json_encode(SamsungKlimaVersion::Append($form), self::JSON_FLAGS);
    }

    private function Rows(array $devices): array
    {
        $existing = $this->Existing();
        $rows = [];
        foreach ($devices as $device) {
            $topic = (string) ($device['Topic'] ?? '');
            $id = $existing[$topic] ?? 0;
            $rows[] = [
                'name'       => $id > 0 ? IPS_GetName($id) : (string) ($device['Name'] ?? $topic),
                'topic'      => $topic,
                'connection' => (string) ($device['Connection'] ?? ''),
                'instanceID' => $id,
                'create'     => [
                    'moduleID'      => SamsungKlimaGUID::DEVICE,
                    'configuration' => ['Topic' => $topic],
                    'name'          => (string) ($device['Name'] ?? $topic)
                ]
            ];
            unset($existing[$topic]);
        }
        // Instances the gateway does not know (prefix empty or changed)
        foreach ($existing as $topic => $id) {
            $rows[] = ['name' => IPS_GetName($id), 'topic' => (string) $topic, 'connection' => '–', 'instanceID' => $id];
        }
        return $rows;
    }

    /** MQTT prefix => instance ID of all air conditioners at the same gateway. */
    private function Existing(): array
    {
        $gateway = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(SamsungKlimaGUID::DEVICE) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $gateway) {
                $result[trim(trim((string) IPS_GetProperty($id, 'Topic')), '/')] ??= $id;
            }
        }
        return $result;
    }
}
