<?php

declare(strict_types=1);

/*
 * Samsung Klima – Symcon module for Samsung air conditioners with an ESP32 (ESPHome) at the F1/F2 bus
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Air conditioner ("Samsung Klima Gerät"): one instance per air conditioner at the Samsung Klima Gateway.
 * Creates the values ticked in its list directly below itself and sends changes to the gateway. A variable
 * always shows what the air conditioner reports, never what was only sent.
 */

require_once __DIR__ . '/../libs/SamsungKlimaVersion.php';
require_once __DIR__ . '/../libs/SamsungKlimaGUID.php';
require_once __DIR__ . '/../libs/SamsungKlimaCatalog.php';
require_once __DIR__ . '/../libs/SamsungKlimaReferences.php';
require_once __DIR__ . '/../libs/SamsungKlimaPush.php';
require_once __DIR__ . '/../libs/SamsungKlimaComfort.php';
require_once __DIR__ . '/../libs/SamsungKlimaTile.php';

class SamsungKlimaDevice extends IPSModule
{
    use SamsungKlimaReferences;
    use SamsungKlimaPush;
    use SamsungKlimaComfort;
    use SamsungKlimaTile;

    private const STATUS_NO_GATEWAY = 201;
    private const STATUS_OFFLINE = 202;
    private const CHECK_MS = 60000;
    private const VERIFY_MS = 5000;
    private const VERIFY_AFTER = 20;      // seconds until a command must show up in the reported values
    private const LAST_DATA_EVERY = 60;   // update "last data received" at most once a minute
    private const STARTUP_GRACE = 180;    // seconds after a start of Symcon in which "offline" is not believed yet
    private const OFF_RETRY_MS = 60000;    // switching off by the timer failed (e.g. ESP offline): try again
    private const OFF_GIVE_UP = 3600;     // … for one hour at most
    private const START_TOLERANCE = 120;  // seconds the calculated start of the ESP may drift
    private const COUNTER = 1;            // aggregation type "Zähler" of the archive
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Push messages: name => [switch, default title, default text, placeholders, dialog]. */
    private const PUSH_MESSAGES = [
        'Offline' => ['ESP offline: send as push message too', '{Gerät}: offline', '{Grund}',
            'Placeholders: {Gerät} = name of the instance, {Grund} = what happened. At most 256 characters.',
            'Push message when the ESP is offline'],
        'Error' => ['Fault of the outdoor unit: send as push message too', '{Gerät}: fault', 'The outdoor unit reports the error code {Fehlercode}.',
            'Placeholders: {Gerät} = name of the instance, {Fehlercode} = reported code. At most 256 characters.',
            'Push message for a fault of the outdoor unit'],
        'Command' => ['Command not taken over: send as push message too', '{Gerät}: command', '"{Wert}" was not taken over: sent {Gesendet}, reported {Gemeldet}.',
            'Placeholders: {Gerät} = name of the instance, {Wert} = changed value, {Gesendet}, {Gemeldet}. At most 256 characters.',
            'Push message when a command is not taken over']
    ];

    /** Read once per call. */
    private ?array $data = null;
    private ?array $selection = null;
    private ?array $mapping = null;
    private ?int $archive = null;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(SamsungKlimaGUID::GATEWAY);

        $this->RegisterPropertyString('Topic', '');           // MQTT prefix ("topic_prefix" in ESPHome)
        $this->RegisterPropertyInteger('StaleMinutes', 30);   // measurements count as outdated after, 0 = never
        $this->RegisterPropertyBoolean('AllowControl', false);
        $this->RegisterPropertyString('Values', '[]');        // selection [{Show, Ident}]
        $this->RegisterPropertyString('Mapping', '[]');       // other names in ESPHome [{Ident, Entity}]
        $this->RegisterPropertyString('Presets', SamsungKlimaCatalog::PRESET_DEFAULT);
        $this->RegisterPropertyBoolean('PresetsOfMode', true); // offer only the presets that go with the mode

        $this->RegisterPropertyInteger('RoomSensor', 0);      // own temperature variable, only for the display
        $this->RegisterPropertyInteger('PowerSource', 0);     // own meter: power in W …
        $this->RegisterPropertyInteger('EnergySource', 0);    // … and counter
        $this->RegisterPropertyInteger('EnergyUnit', 0);      // unit of the counter: 0 = kWh, 1 = Wh
        $this->RegisterPushProperties();
        $this->RegisterComfort();
        $this->RegisterTile();

        $this->RegisterAttributeInteger('LastError', 0);      // error code already reported, 0 = none
        $this->RegisterAttributeString('Signatures', '{}');   // ident => md5 of type and display, to update only on change
        $this->RegisterAttributeString('SeenPresets', '[]');  // presets the device reported and that are not in the setting
        $this->RegisterAttributeBoolean('Turbo', false);      // fan speed "Turbo" was reported at least once
        $this->RegisterAttributeBoolean('FanMedium', false);  // this ESPHome says "medium" instead of "middle"
        $this->RegisterAttributeBoolean('StaleWarned', false);
        $this->RegisterAttributeInteger('OffMinutes', 0);     // switch-off timer: chosen minutes, 0 = off
        $this->RegisterAttributeInteger('OffTime', 0);        // … and when, survives a restart

        $this->RegisterTimer('Check', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Check\', \'\');');
        $this->RegisterTimer('Verify', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Verify\', \'\');');
        $this->RegisterTimer('Off', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Off\', \'\');');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->data = null;
        $this->selection = null;
        $this->mapping = null;
        $this->contacts = null;
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Created by the configurator, the instance is often connected to the gateway only after ApplyChanges
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->WatchGateway();
        $this->WatchVariables();

        $topic = $this->Topic();
        $this->SetReceiveDataFilter('.*"Key":"(' . ($topic === '' ? '-none-' : md5($topic) . '|all') . ')".*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if ($this->GetBuffer('Started') === '') {
            $this->SetBuffer('Started', (string) time());
        }
        $this->SetTimerInterval('Check', $topic === '' ? 0 : self::CHECK_MS);
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            $this->WriteAttributeInteger('OffMinutes', 0);
            $this->WriteAttributeInteger('OffTime', 0);
        }
        if (!$this->ReadPropertyBoolean('AllowControl') || $this->ReadPropertyInteger('SetbackDelta') <= 0) {
            $this->WriteAttributeBoolean('SetbackOn', false);
        }
        $this->ArmOffTimer();
        $this->SetBuffer('TileArchive', '');
        $this->Activate();
        $this->TileChanged();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->ApplyChanges();
                break;
            case VM_UPDATE:
                if ($SenderID === $this->RoomSensor()) {
                    $this->StoreValue('RoomExtern');
                }
                if ($SenderID === $this->OwnVariable('PowerSource')) {
                    $this->StoreValue('PowerExtern');
                }
                if ($SenderID === $this->OwnVariable('EnergySource')) {
                    $this->StoreValue('EnergyExtern');
                }
                if (in_array($SenderID, array_column($this->Contacts(), 'id'), true)) {
                    $this->EvaluateWindows();
                }
                $this->TileChanged();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === (int) $this->GetBuffer('Gateway')) {
                    $this->Activate();
                }
                break;
        }
    }

    /** Values and notices of the gateway. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $topic = $this->Topic();
        if (!is_array($data) || $topic === '' || !in_array($data['Key'] ?? '', [md5($topic), 'all'], true)) {
            return '';
        }
        if (($data['Event'] ?? '') === 'value' && $this->GetBuffer('Data') !== '') {
            $this->HandleValue((string) ($data['Entity'] ?? ''), (string) ($data['Value'] ?? ''));
        } else {
            $this->Activate();
        }
        $this->TileChanged();
        return '';
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Check':
                $this->Check();
                $this->CheckComfort();
                $this->TileChanged();
                return;
            case 'Verify':
                $this->VerifyPending();
                return;
            case 'Off':
                $this->OffTimerDue();
                return;
            case 'OffTimer':
                $this->SetOffTimer((int) $Value);
                return;
            case 'Archive':
                $this->ArchiveNeeded();
                return;
            case 'Select':
                $this->UpdateFormField('Values', 'values', json_encode($this->SelectionRows((string) $Value), self::JSON_FLAGS));
                return;
            case 'Details':
                $this->ShowDetails((string) $Value);
                return;
            case 'OpenWizard':
                $this->UpdateFormField('SetupWizard', 'visible', true);
                return;
        }
        if ($this->HandleTileAction((string) $Ident, $Value)) {
            return;
        }
        if ($this->HandleComfortAction((string) $Ident, $Value)) {
            $this->TileChanged();
            return;
        }
        if ($this->HandlePushAction((string) $Ident, is_string($Value) ? $Value : '')) {
            return;
        }
        if (!in_array($Ident, SamsungKlimaCatalog::CONTROLS, true)) {
            throw new Exception('Invalid ident: ' . $Ident);
        }
        $this->Control((string) $Ident, $Value);
        $this->TileChanged();
    }

    /** Page of the tile (HTML-SDK), asked for once per open tile. */
    public function GetVisualizationTile()
    {
        return $this->TileHtml();
    }

    public function GetConfigurationForm()
    {
        if ($this->Topic() !== '') {
            $this->Refresh();
        }
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($form['elements']);
        $form['actions'] = $this->FillForm($form['actions']);
        return json_encode(SamsungKlimaVersion::Append($form), self::JSON_FLAGS);
    }

    // ------------------------------------------------------------ interface for connect2KNX

    /**
     * Tells what the variables are, so that connect2KNX can suggest the data types. Only describes: changes nothing,
     * no network. Empty without variables. The roles do not depend on whether control is allowed.
     */
    public function GetKNXDescription(): string
    {
        $variables = [];
        foreach (SamsungKlimaCatalog::KNX_ROLES as $ident => $role) {
            if (@$this->GetIDForIdent($ident) === false) {
                continue;
            }
            $variable = ['ident' => $ident, 'role' => $role];
            if (in_array($role, SamsungKlimaCatalog::KNX_ROLES_WITH_VALUES, true)) {
                // Always all presets, not only those of the current mode. Objects, otherwise JSON turns 0, 1, 2 … into a list without numbers
                $variable['values'] = (object) $this->Texts($ident, $ident === 'Fan');
            }
            if ($role === 'climate_mode') {
                $variable['modes'] = (object) SamsungKlimaCatalog::KNX_MODES;
            }
            if (isset(SamsungKlimaCatalog::KNX_UNITS[$ident])) {
                $variable['unit'] = SamsungKlimaCatalog::KNX_UNITS[$ident];
            }
            $variables[] = $variable;
        }
        return $variables === [] ? '' : json_encode(['version' => 1, 'device' => $this->Translate('Air conditioning'), 'variables' => $variables], self::JSON_FLAGS);
    }

    // ------------------------------------------------------------ setup assistant (instances created by hand)

    /** Page "air conditioner": empty text = go on, else the text of the problem. */
    public function WizardCheck(string $Found, string $Manual): string
    {
        $topic = $this->WizardTopic($Found, $Manual);
        if ($topic === '') {
            return $this->Translate('Please select an air conditioner or enter its MQTT prefix.');
        }
        if (preg_match('/[#+"]/', $topic)) {
            return $this->Translate('The MQTT prefix must not contain # + or quotation marks.');
        }
        foreach (IPS_GetInstanceListByModuleID(SamsungKlimaGUID::DEVICE) as $id) {
            if ($id !== $this->InstanceID && trim(trim((string) IPS_GetProperty($id, 'Topic')), '/') === $topic) {
                return sprintf($this->Translate('This air conditioner is already created: "%s" (%d).'), IPS_GetName($id), $id);
            }
        }
        return '';
    }

    /** Puts the prefix into the form; saved with "Apply changes". */
    public function WizardApply(string $Found, string $Manual): void
    {
        $this->UpdateFormField('Topic', 'value', $this->WizardTopic($Found, $Manual));
    }

    public function WizardRevert(): void
    {
        $this->UpdateFormField('Topic', 'value', $this->ReadPropertyString('Topic'));
    }

    private function WizardTopic(string $found, string $manual): string
    {
        $manual = trim(trim($manual), '/');
        return $manual !== '' ? $manual : trim(trim($found), '/');
    }

    // ------------------------------------------------------------ data of the gateway

    private function Activate(): void
    {
        if ($this->Topic() === '') {
            $this->SetStatusIfChanged(104);
            return;
        }
        if (!$this->Refresh()) {
            $this->SetStatusIfChanged(self::STATUS_NO_GATEWAY);
            return;
        }
        $this->NoteSpecials();
        $this->MaintainValues();
        foreach (array_keys(SamsungKlimaCatalog::VALUES) as $ident) {
            $this->StoreValue($ident);
        }
        $this->EndOffTimerWhenOff();
        $this->CheckErrorCode();
        $this->Check();
        $this->ReviewComfort();
    }

    private function WatchGateway(): void
    {
        $before = (int) $this->GetBuffer('Gateway');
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
        $this->SetBuffer('Gateway', (string) $now);
    }

    /** Follows room sensor, meter and window contacts and forgets the ones used before. */
    private function WatchVariables(): void
    {
        $before = json_decode($this->GetBuffer('Watched'), true) ?: [];
        $now = array_values(array_unique(array_filter(array_merge([$this->RoomSensor(), $this->OwnVariable('PowerSource'), $this->OwnVariable('EnergySource')], array_column($this->Contacts(), 'id')))));
        foreach (array_diff($before, $now) as $id) {
            $this->UnregisterMessage($id, VM_UPDATE);
        }
        foreach (array_diff($now, $before) as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
        $this->SetBuffer('Watched', json_encode($now));
        $this->SyncReferences($now);
    }

    private function RoomSensor(): int
    {
        $id = $this->ReadPropertyInteger('RoomSensor');
        return $id >= 10000 ? $id : 0;
    }

    /** Temperature of the own sensor, null = none chosen, deleted or no number. */
    private function SensorValue(): ?float
    {
        $id = $this->RoomSensor();
        return $id > 0 && IPS_VariableExists($id) ? SamsungKlimaCatalog::Number((string) GetValue($id)) : null;
    }

    /** Variable chosen for the own meter, 0 = none. Values of this air conditioner itself do not count, they would feed themselves. */
    private function OwnVariable(string $property): int
    {
        $id = $this->ReadPropertyInteger($property);
        return $id >= 10000 && !(IPS_ObjectExists($id) && IPS_GetParent($id) === $this->InstanceID) ? $id : 0;
    }

    /** Value of the own meter in W or kWh, null = none chosen, deleted or no number. */
    private function MeterValue(string $property): ?float
    {
        $id = $this->OwnVariable($property);
        $value = $id > 0 && IPS_VariableExists($id) ? SamsungKlimaCatalog::Number((string) GetValue($id)) : null;
        return $value !== null && $property === 'EnergySource' && $this->ReadPropertyInteger('EnergyUnit') === 1 ? $value / 1000 : $value;
    }

    /** Fetches the reported entities and values of this air conditioner. */
    private function Refresh(): bool
    {
        $data = $this->Ask(['Function' => 'Data', 'Topic' => $this->Topic()]);
        if (!isset($data['Entities'], $data['Values'])) {
            return false;
        }
        $this->data = $data;
        $this->SetBuffer('Data', json_encode($data, self::JSON_FLAGS));
        return true;
    }

    /** Request to the gateway; null without an answer. */
    private function Ask(array $request): ?array
    {
        if (!$this->HasActiveParent()) {
            return null;
        }
        $raw = @$this->SendDataToParent(json_encode(['DataID' => SamsungKlimaGUID::TO_GATEWAY] + $request, self::JSON_FLAGS));
        $answer = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($answer) ? $answer : null;
    }

    private function Data(): array
    {
        if ($this->data === null) {
            $data = json_decode($this->GetBuffer('Data'), true);
            $this->data = is_array($data) ? $data : ['Entities' => [], 'Values' => []];
        }
        return $this->data;
    }

    private function HandleValue(string $entity, string $value): void
    {
        $key = 'SamsungKlima' . $this->InstanceID . '_Data';
        $entered = IPS_SemaphoreEnter($key, 2000);
        try {
            $this->data = null; // another message may have changed the buffer meanwhile
            $data = $this->Data();
            $data['Values'][$entity] = $value;
            $data['Values'][SamsungKlimaCatalog::ANY_TIME] = time();
            if (!SamsungKlimaCatalog::IsFromEsp($entity)) {
                $data['Values'][SamsungKlimaCatalog::DATA_TIME] = time();
            }
            $this->data = $data;
            $this->SetBuffer('Data', json_encode($data, self::JSON_FLAGS));
        } finally {
            if ($entered) {
                IPS_SemaphoreLeave($key);
            }
        }

        if ($entity === 'status') {
            $this->Check();
            return;
        }
        if ($this->Source('Target') === $entity) {
            $this->TargetReported();
        }
        // A new preset or "Turbo" extends the selection list, the mode decides which presets are offered
        if ($this->NoteSpecials() || in_array($entity, [$this->Source('Mode'), $this->Source('Preset'), $this->Source('DryComfort')], true)) {
            $this->MaintainValues();
        }
        foreach (array_keys(SamsungKlimaCatalog::VALUES) as $ident) {
            // Dry comfort decides whether the preset text still counts
            if ($this->Source($ident) === $entity || ($ident === 'Preset' && $this->Source('DryComfort') === $entity)) {
                $this->StoreValue($ident);
                $this->ConfirmPending($ident);
            }
        }
        foreach (SamsungKlimaCatalog::STATE_SOURCES as $ident) {
            if ($this->Source($ident) === $entity) {
                $this->StoreValue('State');
                break;
            }
        }
        if ($this->Source('Power') === $entity) {
            $this->EndOffTimerWhenOff();
        }
        $this->ComfortReported($entity);
        if ($this->Source('ErrorCode') === $entity) {
            $this->CheckErrorCode();
        }
        if (!SamsungKlimaCatalog::IsFromEsp($entity)) {
            $this->StoreLastData();
        }
        if ($this->GetStatus() !== 102 || $this->IsStaleShown()) {
            $this->Check();
        }
    }

    /** Remembers presets and the fan speed "Turbo" when they are reported for the first time. */
    private function NoteSpecials(): bool
    {
        $changed = false;
        $preset = trim((string) $this->Raw('Preset'));
        if ($preset !== '' && mb_strtolower($preset) !== 'none') {
            $seen = $this->ReadJson('SeenPresets');
            $number = $this->PresetNumbers()[mb_strtolower($preset)] ?? null;
            // Unknown so far, or known under another name ("Leise" in the setting, "Quiet" in ESPHome): the last reported counts
            if ($number === null ? !in_array($preset, $seen, true) : $this->PresetWords()[$number] !== $preset) {
                $seen = array_values(array_diff($seen, [$preset]));
                $seen[] = $preset;
                $this->WriteAttributeString('SeenPresets', json_encode($seen, self::JSON_FLAGS));
                $changed = true;
            }
        }
        $fan = strtolower((string) $this->Raw('Fan'));
        if (in_array($fan, ['medium', 'middle'], true) && $this->ReadAttributeBoolean('FanMedium') !== ($fan === 'medium')) {
            $this->WriteAttributeBoolean('FanMedium', $fan === 'medium');
        }
        if ($fan === 'turbo' && !$this->ReadAttributeBoolean('Turbo')) {
            $this->WriteAttributeBoolean('Turbo', true);
            $changed = true;
        }
        return $changed;
    }

    /** Entity a value comes from, null = not reported. */
    private function Source(string $ident): ?string
    {
        $ident = $ident === 'UnitTarget' ? 'Target' : $ident; // the same value, see SamsungKlimaComfort
        return SamsungKlimaCatalog::Resolve($ident, $this->Data()['Entities'], $this->Mapping());
    }

    private function Raw(string $ident): ?string
    {
        $source = $this->Source($ident);
        $value = $source === null ? null : ($this->Data()['Values'][$source] ?? null);
        return $value === null ? null : (string) $value;
    }

    /** Assignments of the user: ident => entity. */
    private function Mapping(): array
    {
        if ($this->mapping === null) {
            $this->mapping = [];
            foreach ($this->Rows('Mapping') as $row) {
                if (($row['Entity'] ?? '') !== '' && isset($row['Ident'])) {
                    $this->mapping[(string) $row['Ident']] = (string) $row['Entity'];
                }
            }
        }
        return $this->mapping;
    }

    // ------------------------------------------------------------ values

    /** Value for the variable; null = nothing (valid) reported, the variable stays as it is. */
    private function Convert(string $ident, ?string $raw)
    {
        switch ($ident) {
            case 'Online':
                if ($this->IsOnline()) {
                    return SamsungKlimaCatalog::ONLINE;
                }
                return $this->IsStarting() ? SamsungKlimaCatalog::CHECKING : SamsungKlimaCatalog::OFFLINE;
            case 'State':
                return $this->OperatingState();
            case 'OffTimer':
                return $this->ReadAttributeInteger('OffMinutes');
            case 'OffAt':
                $time = $this->ReadAttributeInteger('OffTime');
                return $time > 0 ? date('H:i', $time) : '–';
            case 'LastData':
                $time = $this->DataTime();
                return $time > 0 ? $time : null;
            case 'Stale':
                return $this->IsStale();
            case 'RoomExtern':
                return $this->SensorValue();
            case 'PowerExtern':
                return $this->MeterValue('PowerSource');
            case 'EnergyExtern':
                return $this->MeterValue('EnergySource');
            case 'Setback':
                return $this->ReadAttributeBoolean('SetbackOn');
            case 'WindowOpen':
                return $this->WindowIsOpen(); // without contacts: closed
            case 'Target':
                $base = $this->TargetState()['base'];
                if ($base > 0) {
                    return (float) $base; // the unit has another one for the moment
                }
                break;
        }
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $word = mb_strtolower(trim($raw));
        switch ($ident) {
            case 'Power':
                if ($this->IsClimateMode($ident)) {
                    return $word !== 'off';
                }
                return ['on' => true, 'off' => false][$word] ?? null;
            case 'DryComfort':
            case 'Clean':
            case 'Light':
                return ['on' => true, 'off' => false][$word] ?? null;
            case 'Mode':
                return SamsungKlimaCatalog::MODE_WORDS[$word] ?? null; // "off" of the climate entity is no mode
            case 'Fan':
                return SamsungKlimaCatalog::FAN_WORDS[$word] ?? null;
            case 'Swing':
                return SamsungKlimaCatalog::SWING_WORDS[$word] ?? null;
            case 'Preset':
                // Dry comfort and presets share one setting of the air conditioner; ESPHome then keeps the old preset text
                if ($word === 'none' || strtolower((string) $this->Raw('DryComfort')) === 'on') {
                    return 0;
                }
                return $this->PresetNumbers()[$word] ?? null;
            case 'Started':
                $uptime = SamsungKlimaCatalog::Number($raw);
                return $uptime === null ? null : time() - (int) $uptime;
            case 'Version':
                return $this->VersionText($raw);
            case 'OutdoorHeat':
                if ($word === 'undefined') {
                    return $this->Translate('not specified');
                }
                return isset(SamsungKlimaCatalog::MODE_WORDS[$word]) ? $this->Translate(SamsungKlimaCatalog::MODES[SamsungKlimaCatalog::MODE_WORDS[$word]]) : trim($raw);
        }
        switch (SamsungKlimaCatalog::VALUES[$ident][2]) {
            case VARIABLETYPE_FLOAT:
                return SamsungKlimaCatalog::Number($raw);
            case VARIABLETYPE_INTEGER:
                $number = SamsungKlimaCatalog::Number($raw);
                return $number === null ? null : (int) round($number);
        }
        return trim($raw);
    }

    /** What the air conditioner really does: switched on and heating does not mean that the compressor runs. */
    private function OperatingState(): ?int
    {
        $power = $this->Convert('Power', $this->Raw('Power'));
        $outdoor = strtoupper(trim((string) $this->Raw('OutdoorMode')));
        if ($power === null || $outdoor === '') {
            return null;
        }
        if ($power === false) {
            return SamsungKlimaCatalog::STATE_OFF;
        }
        $mode = $this->Convert('Mode', $this->Raw('Mode'));
        if ($mode === 3) {
            return SamsungKlimaCatalog::STATE_OF_MODE[3]; // only the fan, without the outdoor unit
        }
        if (isset(SamsungKlimaCatalog::OUTDOOR_STATES[$outdoor])) {
            return SamsungKlimaCatalog::OUTDOOR_STATES[$outdoor];
        }
        if ($mode === 0) {
            $mode = SamsungKlimaCatalog::MODE_WORDS[strtolower(trim((string) $this->Raw('OutdoorHeat')))] ?? null;
        }
        return SamsungKlimaCatalog::STATE_OF_MODE[$mode] ?? SamsungKlimaCatalog::STATE_RUNNING;
    }

    /** "2026.8.2 (config hash 0x58739a0f, built 2026-09-01 14:57:57 +0200)" → "2026.8.2 (gebaut 01.09.2026 14:57)". */
    private function VersionText(string $raw): string
    {
        if (preg_match('/^(\S+).*?built (\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/', trim($raw), $m)) {
            return sprintf($this->Translate('%s (built %s)'), $m[1], $m[4] . '.' . $m[3] . '.' . $m[2] . ' ' . $m[5]);
        }
        return trim($raw);
    }

    private function StoreValue(string $ident): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return;
        }
        $value = $this->Convert($ident, $this->Raw($ident));
        if ($value === null) {
            return;
        }
        $isFirst = IPS_GetVariable($id)['VariableUpdated'] === 0;
        $now = $this->GetValue($ident);
        if ($ident === 'Started' && !$isFirst && abs((int) $now - $value) <= self::START_TOLERANCE) {
            return; // the same start, only calculated a little differently
        }
        if ($isFirst || $now !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function StoreLastData(): void
    {
        if (@$this->GetIDForIdent('LastData') === false) {
            $this->MaintainValues(); // created with the first data, so that it never shows 1970
        }
        if (@$this->GetIDForIdent('LastData') !== false && $this->DataTime() - (int) $this->GetValue('LastData') >= self::LAST_DATA_EVERY) {
            $this->StoreValue('LastData');
        }
    }

    // ------------------------------------------------------------ connection and outdated values

    /** Time of the last value of the air conditioner itself, 0 = none since the start of Symcon. */
    private function DataTime(): int
    {
        return (int) ($this->Data()['Values'][SamsungKlimaCatalog::DATA_TIME] ?? 0);
    }

    private function IsOnline(): bool
    {
        $values = $this->Data()['Values'];
        return $values !== [] && ($values['status'] ?? 'online') !== 'offline' && !$this->IsSilent();
    }

    /**
     * No message at all, although this ESP reports itself regularly (uptime, WiFi signal): "online" is only sent
     * when it connects and says nothing about hours later.
     */
    private function IsSilent(): bool
    {
        $reportsItself = array_filter($this->Data()['Entities'], [SamsungKlimaCatalog::class, 'IsFromEsp']) !== [];
        return $reportsItself && $this->IsTooOld((int) ($this->Data()['Values'][SamsungKlimaCatalog::ANY_TIME] ?? 0));
    }

    private function IsStale(): bool
    {
        return $this->IsTooOld($this->DataTime());
    }

    /** Older than the setting; without any message the start of the instance counts. */
    private function IsTooOld(int $time): bool
    {
        $minutes = $this->ReadPropertyInteger('StaleMinutes');
        $since = $time > 0 ? $time : (int) $this->GetBuffer('Started');
        return $minutes > 0 && $since > 0 && time() - $since > $minutes * 60;
    }

    private function IsStaleShown(): bool
    {
        return $this->ReadAttributeBoolean('StaleWarned') || (@$this->GetIDForIdent('Stale') !== false && $this->GetValue('Stale') === true);
    }

    /**
     * Shortly after a start of Symcon or an update of the module: the ESP has to connect again first, and the MQTT
     * server may still have stored "offline" from the interruption.
     */
    private function IsStarting(): bool
    {
        $started = $this->GetBuffer('Started'); // still empty: the gateway was faster than this instance
        return $started === '' || time() - (int) $started < self::STARTUP_GRACE;
    }

    /** Every minute and on every change of the connection. */
    private function Check(): void
    {
        if ($this->Topic() === '') {
            $this->SetStatusIfChanged(104);
            return;
        }
        if (!$this->HasActiveParent()) {
            $this->SetStatusIfChanged(self::STATUS_NO_GATEWAY);
            return;
        }
        $before = $this->GetStatus();
        $isSilent = $this->IsSilent();
        $isOffline = $isSilent || ($this->Data()['Values']['status'] ?? '') === 'offline';
        if ($isOffline && $before !== self::STATUS_OFFLINE && $this->IsStarting()) {
            $this->SetStatusIfChanged(102);
            $this->StoreValue('Online');
            return; // looked at again every minute
        }
        if ($isOffline && $before !== self::STATUS_OFFLINE) {
            $reason = $this->OfflineReason($isSilent);
            $this->LogMessage($reason, KL_WARNING);
            $this->PushIfEnabled('Offline', $this->PushFill(['{Grund}' => $reason]));
        } elseif (!$isOffline && $before === self::STATUS_OFFLINE) {
            $this->LogMessage($this->Translate('The ESP of the air conditioner is online again.'), KL_NOTIFY);
        }
        $this->SetStatusIfChanged($isOffline ? self::STATUS_OFFLINE : 102);
        $this->StoreValue('Online');
        $this->StoreValue('Stale');
        $this->WarnStale($isOffline);
    }

    private function OfflineReason(bool $isSilent): string
    {
        return $isSilent
            ? sprintf($this->Translate('The ESP of the air conditioner has sent nothing for more than %d minutes.'), $this->ReadPropertyInteger('StaleMinutes'))
            : $this->Translate('The ESP of the air conditioner is offline.');
    }

    /** One warning per error code of the outdoor unit, a notice when it is gone. */
    private function CheckErrorCode(): void
    {
        $code = $this->Convert('ErrorCode', $this->Raw('ErrorCode'));
        $before = $this->ReadAttributeInteger('LastError');
        if ($code === null || $code === $before) {
            return;
        }
        $this->WriteAttributeInteger('LastError', $code);
        if ($code === 0) {
            $this->LogMessage(sprintf($this->Translate('The outdoor unit no longer reports a fault (before: error code %d).'), $before), KL_NOTIFY);
            return;
        }
        $this->LogMessage(sprintf($this->Translate('The outdoor unit reports the error code %d.'), $code), KL_WARNING);
        $this->PushIfEnabled('Error', $this->PushFill(['{Fehlercode}' => $code]));
    }

    /**
     * Warning only while the air conditioner is on: after switching off its bus can fall asleep, then old values
     * are normal. Offline has its own warning.
     */
    private function WarnStale(bool $isOffline): void
    {
        $isWarned = $this->ReadAttributeBoolean('StaleWarned');
        $isStale = $this->IsStale();
        if ($isStale && !$isWarned && !$isOffline && $this->Convert('Power', $this->Raw('Power')) === true) {
            $this->WriteAttributeBoolean('StaleWarned', true);
            $this->LogMessage(sprintf($this->Translate('The ESP is online, but there have been no values of the air conditioner for more than %d minutes.'), $this->ReadPropertyInteger('StaleMinutes')), KL_WARNING);
        } elseif (!$isStale && $isWarned) {
            $this->WriteAttributeBoolean('StaleWarned', false);
            $this->LogMessage($this->Translate('The air conditioner sends values again.'), KL_NOTIFY);
        }
    }

    // ------------------------------------------------------------ variables

    /** Creates, updates or removes the variables according to the selection. */
    private function MaintainValues(): void
    {
        $signatures = $this->ReadJson('Signatures');
        $before = $signatures;
        foreach (SamsungKlimaCatalog::VALUES as $ident => [, $name, $type, , $position]) {
            $id = @$this->GetIDForIdent($ident);
            if (!$this->IsShown($ident) && !$this->IsArchived($ident)) {
                if ($id !== false) {
                    $this->UnregisterVariable($ident);
                    unset($signatures[$ident]);
                }
                continue;
            }
            if ($id === false && !$this->IsAvailable($ident)) {
                continue; // appears as soon as it is reported
            }
            $isWritable = $this->IsWritable($ident);
            $display = $this->Display($ident, $isWritable);
            $signature = md5((string) json_encode([$display, $isWritable], self::JSON_FLAGS));
            if ($id !== false && ($signatures[$ident] ?? '') === $signature) {
                continue;
            }
            // An existing variable keeps the name and position the user gave it
            $name = $id !== false ? IPS_GetName($id) : $this->Translate($name);
            $position = $id !== false ? (int) IPS_GetObject($id)['ObjectPosition'] : $position;
            $this->MaintainVariable($ident, $name, $type, $display, $position, true);
            if ($isWritable) {
                $this->EnableAction($ident);
            } else {
                $this->DisableAction($ident);
            }
            $signatures[$ident] = $signature;
            $this->StoreValue($ident);
        }
        if ($signatures !== $before) {
            $this->WriteAttributeString('Signatures', json_encode($signatures));
        }
    }

    private function IsAvailable(string $ident): bool
    {
        if ($ident === 'LastData') {
            return $this->DataTime() > 0;
        }
        if ($ident === 'RoomExtern') {
            return $this->SensorValue() !== null;
        }
        if ($ident === 'PowerExtern' || $ident === 'EnergyExtern') {
            return $this->Convert($ident, null) !== null;
        }
        if ($ident === 'State') {
            return $this->Source('Power') !== null && $this->Source('OutdoorMode') !== null;
        }
        if ($ident === 'OffTimer' || $ident === 'OffAt') {
            return $this->Source('Power') !== null;
        }
        if ($ident === 'UnitTarget' || $ident === 'Setback') {
            return $this->Source('Target') !== null;
        }
        return SamsungKlimaCatalog::VALUES[$ident][6] === [] || $this->Source($ident) !== null;
    }

    private function IsWritable(string $ident): bool
    {
        return $this->ReadPropertyBoolean('AllowControl') && $this->IsControl($ident);
    }

    /** Can be changed when control is allowed; a setback by 0 degrees would be a switch without effect. */
    private function IsControl(string $ident): bool
    {
        return in_array($ident, SamsungKlimaCatalog::CONTROLS, true) && ($ident !== 'Setback' || $this->ReadPropertyInteger('SetbackDelta') > 0);
    }

    private function Display(string $ident, bool $isWritable): array
    {
        $value = static function (string $suffix, int $digits): array {
            return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => $suffix, 'DIGITS' => $digits];
        };
        switch (SamsungKlimaCatalog::VALUES[$ident][3]) {
            case 'onoff':
                return $isWritable ? ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH] : $this->BoolDisplay('Off', 'On');
            case 'yesno':
                return $this->BoolDisplay('No', 'Yes');
            case 'online':
            case 'state':
            case 'offtimer':
            case 'mode':
            case 'fan':
            case 'swing':
            case 'preset':
                $texts = $this->Texts($ident, $isWritable);
                return $isWritable ? $this->Enumeration($texts) : $this->TextIntervals($texts);
            case 'target':
                return $isWritable ? [
                    'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
                    'MIN'          => (float) SamsungKlimaCatalog::TARGET_MIN,
                    'MAX'          => (float) SamsungKlimaCatalog::TARGET_MAX,
                    'STEP_SIZE'    => 1,
                    'DIGITS'       => 0,
                    'SUFFIX'       => ' °C',
                    'USAGE_TYPE'   => 0
                ] : $value(' °C', 0);
            case 'temp':
                return $value(' °C', 1);
            case 'humidity':
                return $value(' %', 0);
            case 'watt':
                return $value(' W', 0);
            case 'kwh':
                return $value(' kWh', 3);
            case 'ampere':
                return $value(' A', 2);
            case 'volt':
                return $value(' V', 0);
            case 'dbm':
                return $value(' dBm', 0);
            case 'time':
                return ['PRESENTATION' => VARIABLE_PRESENTATION_DATE_TIME, 'DATE' => 1, 'MONTH_TEXT' => false, 'DAY_OF_THE_WEEK' => false, 'TIME' => 1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION];
    }

    /** Number => text of the values with a selection. */
    private function Texts(string $ident, bool $isWritable = false): array
    {
        $texts = ['Mode' => SamsungKlimaCatalog::MODES, 'Fan' => SamsungKlimaCatalog::FANS, 'Swing' => SamsungKlimaCatalog::SWINGS,
            'Online' => SamsungKlimaCatalog::CONNECTIONS, 'State' => SamsungKlimaCatalog::STATES, 'OffTimer' => SamsungKlimaCatalog::OFF_TIMES][$ident] ?? null;
        if ($texts === null) {
            $texts = [0 => $this->Translate('None')];
            foreach ($this->PresetNames() as $name) {
                $number = $this->PresetNumbers()[mb_strtolower($name)];
                $texts[$number] ??= $number === SamsungKlimaCatalog::PRESET_FAST ? $this->Translate('Fast') : $name;
            }
            ksort($texts); // the old WebFront marks the wrong entry if the numbers are not in ascending order
            return $isWritable ? $this->PresetsOfMode($texts) : $texts;
        }
        if ($ident === 'Fan' && $isWritable && !$this->ReadAttributeBoolean('Turbo')) {
            unset($texts[4]); // not every air conditioner accepts Turbo – offered once it was reported
        }
        return array_map(function (string $text): string {
            return $this->Translate($text);
        }, $texts);
    }

    /** Leaves out the presets that do not go with the mode; the active one always stays. */
    private function PresetsOfMode(array $texts): array
    {
        $mode = $this->Convert('Mode', $this->Raw('Mode'));
        if ($mode === null || !$this->ReadPropertyBoolean('PresetsOfMode')) {
            return $texts;
        }
        $hidden = array_diff(SamsungKlimaCatalog::PRESETS_KNOWN, SamsungKlimaCatalog::PRESETS_OF_MODE[$mode], [$this->Convert('Preset', $this->Raw('Preset'))]);
        return array_diff_key($texts, array_flip($hidden));
    }

    /** Presets of the setting and those reported additionally, as written in ESPHome. */
    private function PresetNames(): array
    {
        $names = [];
        foreach ($this->AllPresetNames() as $name) {
            $names[mb_strtolower($name)] ??= $name;
        }
        $own = array_slice(array_diff_key($names, SamsungKlimaCatalog::PRESET_NUMBERS), SamsungKlimaCatalog::PRESET_OWN_MAX);
        return array_values(array_diff_key($names, $own));
    }

    /** Setting first, then the reported ones in the order they were reported; the same preset may appear twice. */
    private function AllPresetNames(): array
    {
        $names = [];
        foreach (array_merge(explode(',', $this->ReadPropertyString('Presets')), $this->ReadJson('SeenPresets')) as $name) {
            $name = trim(SamsungKlimaCatalog::Text((string) $name)); // Build 1 remembered umlauts garbled
            if ($name !== '' && mb_strtolower($name) !== 'none') {
                $names[] = $name;
            }
        }
        return $names;
    }

    /** Number of the variable => name to send. Several names for one number: the one reported last. */
    private function PresetWords(): array
    {
        $numbers = $this->PresetNumbers();
        $words = [0 => 'none'];
        foreach ($this->AllPresetNames() as $name) {
            if (isset($numbers[mb_strtolower($name)])) {
                $words[$numbers[mb_strtolower($name)]] = $name;
            }
        }
        return $words;
    }

    /** Preset in lower case => number of the variable. */
    private function PresetNumbers(): array
    {
        $numbers = [];
        $own = SamsungKlimaCatalog::PRESET_OWN;
        foreach ($this->PresetNames() as $name) {
            $key = mb_strtolower($name);
            $numbers[$key] = SamsungKlimaCatalog::PRESET_NUMBERS[$key] ?? $own++;
        }
        return $numbers;
    }

    private function BoolDisplay(string $false, string $true): array
    {
        $options = [];
        foreach ([[false, $false], [true, $true]] as [$value, $caption]) {
            $options[] = [
                'Value' => $value, 'Caption' => $this->Translate($caption),
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'OPTIONS' => json_encode($options, JSON_UNESCAPED_UNICODE)];
    }

    /** Integer with action: selection. */
    private function Enumeration(array $texts): array
    {
        $options = [];
        foreach ($texts as $value => $text) {
            $options[] = ['Value' => $value, 'Caption' => $text, 'IconActive' => false, 'IconValue' => '', 'Color' => -1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($options, JSON_UNESCAPED_UNICODE)];
    }

    /** Integer without action: one interval with a fixed text per value. */
    private function TextIntervals(array $texts): array
    {
        $intervals = [];
        foreach ($texts as $value => $text) {
            $intervals[] = [
                'IntervalMinValue' => $value, 'IntervalMaxValue' => $value,
                'ConstantActive' => true, 'ConstantValue' => $text,
                'ConversionFactor' => 1,
                'PrefixActive' => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
                'DigitsActive' => false, 'DigitsValue' => 0,
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'INTERVALS_ACTIVE' => true, 'INTERVALS' => json_encode($intervals, JSON_UNESCAPED_UNICODE)];
    }

    private function IsArchived(string $ident): bool
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return false;
        }
        return $this->ArchiveID() > 0 && AC_GetLoggingStatus($this->ArchiveID(), $id);
    }

    private function ArchiveID(): int
    {
        if ($this->archive === null) {
            $this->archive = IPS_GetInstanceListByModuleID(SamsungKlimaGUID::ARCHIVE)[0] ?? 0;
        }
        return $this->archive;
    }

    // ------------------------------------------------------------ archive (evaluations only ever come from there)

    /** Counter needed for the consumption per day: the own meter if there is one. */
    private function ArchiveIdent(): string
    {
        return $this->OwnVariable('EnergySource') > 0 ? 'EnergyExtern' : 'Energy';
    }

    /** Variables the evaluations need; the curve only belongs to the extended tile. */
    private function ArchiveIdents(): array
    {
        $energy = $this->ArchiveIdent();
        $idents = $energy === 'Energy' && $this->Source('Energy') === null ? [] : [$energy];
        if ($this->ReadPropertyInteger('TileDesign') === SamsungKlimaCatalog::TILE_EXTENDED) {
            array_push($idents, $this->TileRoomIdent(), 'Target');
        }
        return $idents;
    }

    private function IsCounter(string $ident): bool
    {
        return $ident === $this->ArchiveIdent();
    }

    /** "ok", "off" = not archived, "type" = archived, but not as counter, "missing" = variable not created. */
    private function ArchiveState(string $ident = ''): string
    {
        $ident = $ident === '' ? $this->ArchiveIdent() : $ident;
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return 'missing';
        }
        if (!$this->IsArchived($ident)) {
            return 'off';
        }
        return !$this->IsCounter($ident) || AC_GetAggregationType($this->ArchiveID(), $id) === self::COUNTER ? 'ok' : 'type';
    }

    private function ValueName(string $ident): string
    {
        $id = @$this->GetIDForIdent($ident);
        return $id !== false ? IPS_GetName($id) : $this->Translate(SamsungKlimaCatalog::VALUES[$ident][1]);
    }

    /** Variables the button would archive. */
    private function ArchiveOff(): array
    {
        return array_values(array_filter($this->ArchiveIdents(), function (string $ident): bool {
            return $this->ArchiveState($ident) === 'off';
        }));
    }

    /** "1012 W  ·  418,207 kWh" for the caption of the section. */
    private function MeterText(): string
    {
        $parts = [];
        foreach (['PowerExtern' => 'PowerSource', 'EnergyExtern' => 'EnergySource'] as $ident => $property) {
            if ($this->OwnVariable($property) > 0) {
                $value = $this->MeterValue($property);
                $parts[] = $value === null ? $this->Translate('no valid value') : $this->FormatValue($ident, $value);
            }
        }
        return $parts === [] ? $this->Translate('not used') : implode('  ·  ', $parts);
    }

    private function ArchiveCaption(): string
    {
        $missing = count(array_filter($this->ArchiveIdents(), function (string $ident): bool {
            return $this->ArchiveState($ident) !== 'ok';
        }));
        if ($missing === 0) {
            return $this->Translate('Archive – complete');
        }
        return $missing === 1 ? $this->Translate('Archive – 1 variable missing') : sprintf($this->Translate('Archive – %d variables missing'), $missing);
    }

    private function ArchiveLine(string $ident): string
    {
        $isCounter = $this->IsCounter($ident);
        $texts = [
            'ok'      => $isCounter ? $this->Translate('archived as counter') : $this->Translate('archived'),
            'off'     => $isCounter ? $this->Translate('not archived (needed for the consumption per day)') : $this->Translate('not archived (needed for the curve)'),
            'type'    => $this->Translate('archived as "Standard" – please change to "Counter" in the archive'),
            'missing' => $this->Translate('not created – tick it under "Values" first')
        ];
        $state = $this->ArchiveState($ident);
        return ($state === 'ok' ? '✓ ' : '✗ ') . $this->ValueName($ident) . ' – ' . $texts[$state];
    }

    /** One line per variable, in one label. */
    private function ArchiveLines(): string
    {
        return implode("\n", array_map([$this, 'ArchiveLine'], $this->ArchiveIdents()));
    }

    private function ArchiveQuestion(): string
    {
        $names = array_map(function (string $ident): string {
            return $this->IsCounter($ident) ? sprintf($this->Translate('"%s" (type "Counter")'), $this->ValueName($ident)) : sprintf($this->Translate('"%s"'), $this->ValueName($ident));
        }, $this->ArchiveOff());
        return sprintf($this->Translate('Switch on archiving for %s?'), implode(', ', $names));
    }

    /** Button in the form, only after the user has confirmed the question. */
    private function ArchiveNeeded(): void
    {
        $archive = $this->ArchiveID();
        $idents = $archive > 0 ? $this->ArchiveOff() : [];
        foreach ($idents as $ident) {
            $id = $this->GetIDForIdent($ident);
            AC_SetLoggingStatus($archive, $id, true); // first: Symcon only accepts the type for an archived variable
            if ($this->IsCounter($ident)) {
                AC_SetAggregationType($archive, $id, self::COUNTER);
            }
        }
        if ($idents !== [] && IPS_HasChanges($archive)) {
            IPS_ApplyChanges($archive); // the archive, confirmed by the user – never the own settings
        }
        $this->TileChanged();
        $this->UpdateFormField('ArchivePanel', 'caption', $this->ArchiveCaption());
        $this->UpdateFormField('ArchiveLine', 'caption', $this->ArchiveLines());
        $this->UpdateFormField('ArchiveButton', 'visible', $this->ArchiveOff() !== []);
    }

    // ------------------------------------------------------------ switch-off timer

    private function SetOffTimer(int $minutes): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            throw new Exception($this->Translate('Control is not allowed. Switch on "Allow control" in the instance first.'));
        }
        $texts = $this->Texts('OffTimer');
        if (!isset($texts[$minutes])) {
            throw new Exception($this->SelectionError($texts));
        }
        if ($minutes > 0 && $this->Convert('Power', $this->Raw('Power')) !== true) {
            throw new Exception($this->Translate('The air conditioner is off – switch it on first.'));
        }
        $this->StoreOffTimer($minutes, $minutes > 0 ? time() + $minutes * 60 : 0);
    }

    private function StoreOffTimer(int $minutes, int $time): void
    {
        $this->WriteAttributeInteger('OffMinutes', $minutes);
        $this->WriteAttributeInteger('OffTime', $time);
        $this->ArmOffTimer();
        $this->StoreValue('OffTimer');
        $this->StoreValue('OffAt');
        $this->TileChanged();
    }

    private function ArmOffTimer(): void
    {
        $time = $this->ReadAttributeInteger('OffTime');
        $this->SetTimerInterval('Off', $time === 0 ? 0 : max(1, $time - time()) * 1000);
    }

    /** Switched off in another way: the timer must not end the next run. */
    private function EndOffTimerWhenOff(): void
    {
        // Off because of an open window: it runs on, the unit may be switched on again
        if ($this->ReadAttributeInteger('OffTime') > 0 && $this->Window() !== SamsungKlimaCatalog::BY_WINDOW_OFF && $this->Convert('Power', $this->Raw('Power')) === false) {
            $this->StoreOffTimer(0, 0);
        }
    }

    private function OffTimerDue(): void
    {
        $time = $this->ReadAttributeInteger('OffTime');
        if ($time === 0 || time() < $time) {
            $this->ArmOffTimer();
            return;
        }
        if ($this->Window() === SamsungKlimaCatalog::BY_WINDOW_OFF) {
            $this->SetWindow(SamsungKlimaCatalog::BY_HAND); // stays off when the windows are closed
            $this->WriteAttributeString('Before', '{}');
        }
        try {
            if ($this->Convert('Power', $this->Raw('Power')) !== false) {
                $this->Control('Power', false);
            }
        } catch (Exception $e) {
            if (time() - $time < self::OFF_GIVE_UP) {
                $this->SetTimerInterval('Off', self::OFF_RETRY_MS);
                return;
            }
            $this->LogMessage(sprintf($this->Translate('The switch-off timer could not switch off the air conditioner: %s'), $e->getMessage()), KL_WARNING);
        }
        $this->StoreOffTimer(0, 0);
    }

    // ------------------------------------------------------------ control

    private function Control(string $ident, $value): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            throw new Exception($this->Translate('Control is not allowed. Switch on "Allow control" in the instance first.'));
        }
        if ($ident === 'Target' && $this->SetNormalTarget($value)) {
            return;
        }
        $this->Send($ident, $value);
        $this->ChangedByUser($ident);
    }

    /** Command to the unit, checked by the value it reports afterwards. */
    private function Send(string $ident, $value): void
    {
        $path = $this->Source($ident);
        if ($path === null) {
            throw new Exception($this->Translate('The air conditioner does not report this value, so it cannot be changed.'));
        }
        [$payload, $expected] = $this->Command($ident, $value);
        $answer = $this->Ask(['Function' => 'Write', 'Topic' => $this->Topic(), 'Path' => $path, 'Payload' => $payload]);
        if ($answer === null) {
            throw new Exception($this->Translate('The Samsung Klima Gateway did not answer.'));
        }
        if (isset($answer['error'])) {
            throw new Exception((string) $answer['error']);
        }
        $pending = $this->Pending();
        if ($this->Convert($ident, $this->Raw($ident)) === $expected) {
            unset($pending[$ident]); // already so – the air conditioner need not report it again
            $this->SavePending($pending);
            return;
        }
        $pending[$ident] = ['expected' => $expected, 'time' => time()];
        $this->SetBuffer('Pending', json_encode($pending));
        $this->SetTimerInterval('Verify', self::VERIFY_MS);
    }

    /** [text for ESPHome, value expected back]. */
    private function Command(string $ident, $value): array
    {
        switch ($ident) {
            case 'Power':
                $isOn = (bool) $value;
                if (!$this->IsClimateMode($ident)) {
                    return [$isOn ? 'ON' : 'OFF', $isOn];
                }
                // Only the climate entity: switching on means choosing a mode
                $mode = @$this->GetIDForIdent('Mode') !== false ? (int) $this->GetValue('Mode') : 0;
                return [$isOn ? SamsungKlimaCatalog::MODE_CLIMATE[$mode] ?? 'auto' : 'off', $isOn];
            case 'DryComfort':
            case 'Clean':
            case 'Light':
                return [(bool) $value ? 'ON' : 'OFF', (bool) $value];
            case 'Target':
            case 'UnitTarget':
                $target = (int) round((float) $value);
                if ($target < SamsungKlimaCatalog::TARGET_MIN || $target > SamsungKlimaCatalog::TARGET_MAX) {
                    throw new Exception(sprintf($this->Translate('The target temperature must be between %d and %d °C.'), SamsungKlimaCatalog::TARGET_MIN, SamsungKlimaCatalog::TARGET_MAX));
                }
                return [(string) $target, (float) $target];
        }
        $number = (int) $value;
        $words = [];
        switch ($ident) {
            case 'Mode':
                $words = $this->IsClimateMode($ident) ? SamsungKlimaCatalog::MODE_CLIMATE : SamsungKlimaCatalog::MODE_SELECT;
                break;
            case 'Fan':
                $words = SamsungKlimaCatalog::FAN_COMMANDS;
                if ($this->ReadAttributeBoolean('FanMedium')) {
                    $words[2] = 'medium';
                }
                break;
            case 'Swing':
                $words = SamsungKlimaCatalog::SWING_COMMANDS;
                break;
            case 'Preset':
                $words = $this->PresetWords();
                break;
        }
        if (!isset($words[$number])) {
            throw new Exception($this->SelectionError($this->Texts($ident, true)));
        }
        return [$words[$number], $number];
    }

    /** The value comes from the mode of the climate entity (no own switch or select in ESPHome). */
    private function IsClimateMode(string $ident): bool
    {
        $source = (string) $this->Source($ident);
        return strncmp($source, 'climate/', 8) === 0 && str_ends_with($source, '/mode');
    }

    private function Pending(): array
    {
        $pending = json_decode($this->GetBuffer('Pending'), true);
        return is_array($pending) ? $pending : [];
    }

    private function ConfirmPending(string $ident): void
    {
        $pending = $this->Pending();
        // Not strict: JSON turns 22.0 into 22
        if (isset($pending[$ident]) && $this->Convert($ident, $this->Raw($ident)) == $pending[$ident]['expected']) {
            unset($pending[$ident]);
            $this->SavePending($pending);
        }
    }

    private function VerifyPending(): void
    {
        $pending = $this->Pending();
        foreach ($pending as $ident => $entry) {
            if (time() - (int) $entry['time'] < self::VERIFY_AFTER) {
                continue;
            }
            unset($pending[$ident]);
            $id = @$this->GetIDForIdent($ident);
            $name = $id !== false ? IPS_GetName($id) : $this->Translate(SamsungKlimaCatalog::VALUES[$ident][1]);
            $wanted = $this->FormatValue($ident, $entry['expected']);
            $reported = $this->FormatValue($ident, $this->Convert($ident, $this->Raw($ident)));
            $text = sprintf($this->Translate('The air conditioner did not take over "%s": sent %s, reported %s.'), $name, $wanted, $reported);
            $this->LogMessage($text, KL_WARNING);
            $this->TileNote($text);
            $this->PushIfEnabled('Command', $this->PushFill(['{Wert}' => $name, '{Gesendet}' => $wanted, '{Gemeldet}' => $reported]));
        }
        $this->SavePending($pending);
    }

    private function SavePending(array $pending): void
    {
        $this->SetBuffer('Pending', json_encode($pending));
        if ($pending === []) {
            $this->SetTimerInterval('Verify', 0);
        }
    }

    // ------------------------------------------------------------ push messages

    private function PushFill(array $fill): array
    {
        return ['{Gerät}' => IPS_GetName($this->InstanceID)] + $fill;
    }

    /** Values for preview and test; without a real case an example. */
    protected function PushValues(string $name): array
    {
        switch ($name) {
            case 'Offline':
                return $this->PushFill(['{Grund}' => $this->OfflineReason(false)]);
            case 'Error':
                return $this->PushFill(['{Fehlercode}' => $this->ReadAttributeInteger('LastError') ?: 101]);
        }
        return $this->PushFill([
            '{Wert}'     => $this->Translate('Mode'),
            '{Gesendet}' => $this->Translate('Heating'),
            '{Gemeldet}' => $this->Translate('Cooling')
        ]);
    }

    protected function DeliverPush(string $title, string $text): array
    {
        $answer = $this->Ask(['Function' => 'Push', 'Title' => $title, 'Text' => $text]);
        if (!isset($answer['errors'], $answer['result'])) {
            $error = $this->Translate('The Samsung Klima Gateway did not answer.');
            return ['errors' => [$error], 'result' => $error];
        }
        return $answer;
    }

    private function PushTargetText(): string
    {
        $names = $this->Data()['PushTargets'] ?? [];
        return $names === []
            ? $this->Translate('No target is set in the gateway yet ("Notifications").')
            : sprintf($this->Translate('Set the target in the gateway under "Notifications" – currently: %s.'), implode(', ', $names));
    }

    // ------------------------------------------------------------ selection and form

    private function SelectionError(array $texts): string
    {
        $choices = [];
        foreach ($texts as $choice => $text) {
            $choices[] = $choice . ' = ' . $text;
        }
        return sprintf($this->Translate('This selection does not exist. Possible: %s.'), implode(', ', $choices));
    }

    /** Values this instance offers – some only with a sensor, with control or if reported. */
    private function OfferedValues(): array
    {
        return array_filter(SamsungKlimaCatalog::VALUES, function (string $ident): bool {
            return $this->IsOffered($ident);
        }, ARRAY_FILTER_USE_KEY);
    }

    private function IsOffered(string $ident): bool
    {
        // Once created it stays with its ID, even if control is locked or the function is not used at the moment:
        // links, archive, scripts and other modules rely on it. Only unticking it in the list removes it.
        if (@$this->GetIDForIdent($ident) !== false) {
            return true;
        }
        switch ($ident) {
            case 'RoomExtern':
                return $this->RoomSensor() > 0;
            case 'PowerExtern':
                return $this->OwnVariable('PowerSource') > 0;
            case 'EnergyExtern':
                return $this->OwnVariable('EnergySource') > 0;
            case 'WindowOpen':
                return $this->Contacts() !== [];
            case 'Setback':
                if ($this->ReadPropertyInteger('SetbackDelta') <= 0) {
                    return false;
                }
                break;
            case 'UnitTarget':
                $isLowering = $this->Contacts() !== [] && in_array($this->ReadPropertyInteger('WindowAction'), [SamsungKlimaCatalog::WINDOW_LOW, SamsungKlimaCatalog::WINDOW_MULTI], true);
                if ($this->ReadPropertyInteger('SetbackDelta') <= 0 && !$isLowering) {
                    return false;
                }
                break;
        }
        if (in_array($ident, ['OffTimer', 'OffAt', 'Setback', 'UnitTarget'], true)) {
            return $this->ReadPropertyBoolean('AllowControl');
        }
        return !in_array($ident, SamsungKlimaCatalog::OPTIONAL, true) || $this->Source($ident) !== null;
    }

    private function IsShown(string $ident): bool
    {
        if (!$this->IsOffered($ident)) {
            return false;
        }
        if ($this->selection === null) {
            $this->selection = [];
            foreach ($this->Rows('Values') as $row) {
                if (isset($row['Ident'])) {
                    $this->selection[(string) $row['Ident']] = (bool) ($row['Show'] ?? false);
                }
            }
        }
        return $this->selection[$ident] ?? SamsungKlimaCatalog::VALUES[$ident][5];
    }

    /** Rows of the value list; mode "basic", "all" or "none" for the buttons, else the saved selection. */
    private function SelectionRows(string $mode = ''): array
    {
        $rows = [];
        $group = '';
        foreach ($this->OfferedValues() as $ident => [$valueGroup, $name, , , , $isBasic]) {
            $id = @$this->GetIDForIdent($ident);
            $rows[] = [
                'Show'    => ['basic' => $isBasic, 'all' => true, 'none' => false][$mode] ?? $this->IsShown($ident),
                'Group'   => $valueGroup === $group ? '' : $this->Translate($valueGroup),
                'Name'    => $id !== false ? IPS_GetName($id) : $this->Translate($name),
                'Value'   => $this->IsAvailable($ident) ? $this->FormatValue($ident, $this->Convert($ident, $this->Raw($ident))) : $this->Translate('– not reported'),
                'Access'  => $this->IsControl($ident) ? $this->Translate('yes') : '–',
                'Archive' => $this->IsArchived($ident) ? $this->Translate('archived – stays') : '–',
                'Ident'   => $ident
            ];
            $group = $valueGroup;
        }
        return $rows;
    }

    private function FormatValue(string $ident, $value): string
    {
        if ($value === null) {
            return '–';
        }
        $number = function (float $value, int $digits, string $unit): string {
            return number_format($value, $digits, $this->Translate('.'), '') . $unit;
        };
        switch (SamsungKlimaCatalog::VALUES[$ident][3]) {
            case 'onoff':
                return $value ? $this->Translate('On') : $this->Translate('Off');
            case 'yesno':
                return $value ? $this->Translate('Yes') : $this->Translate('No');
            case 'online':
            case 'state':
            case 'offtimer':
            case 'mode':
            case 'fan':
            case 'swing':
            case 'preset':
                return $this->Texts($ident)[$value] ?? (string) $value;
            case 'target':
                return $number((float) $value, 0, ' °C');
            case 'temp':
                return $number((float) $value, 1, ' °C');
            case 'humidity':
                return $number((float) $value, 0, ' %');
            case 'watt':
                return $number((float) $value, 0, ' W');
            case 'kwh':
                return $number((float) $value, 3, ' kWh');
            case 'ampere':
                return $number((float) $value, 2, ' A');
            case 'volt':
                return $number((float) $value, 0, ' V');
            case 'dbm':
                return $value . ' dBm';
            case 'time':
                return date('d.m.Y H:i', (int) $value);
        }
        return (string) $value;
    }

    /** Line under the list: where the value comes from and what was reported (List "onSelectionChanged", Symcon 9.1). */
    private function ShowDetails(string $ident): void
    {
        if (!isset(SamsungKlimaCatalog::VALUES[$ident])) {
            return;
        }
        $source = $this->Source($ident);
        if ($ident === 'RoomExtern') {
            $id = $this->RoomSensor();
            $text = sprintf($this->Translate('Own sensor: %s'), $id > 0 && IPS_VariableExists($id) ? IPS_GetLocation($id) . ' (' . $id . ')' : '–');
        } elseif ($ident === 'PowerExtern' || $ident === 'EnergyExtern') {
            $id = $this->OwnVariable($ident === 'PowerExtern' ? 'PowerSource' : 'EnergySource');
            $text = sprintf($this->Translate('Own meter: %s'), $id > 0 && IPS_VariableExists($id) ? IPS_GetLocation($id) . ' (' . $id . ')' : '–');
        } elseif (SamsungKlimaCatalog::VALUES[$ident][6] === []) {
            $text = $this->Translate('Provided by the module itself.');
        } elseif ($source === null) {
            $text = $this->Translate('Not reported by ESPHome (yet). If it has another name there, assign it under "Assignment".');
        } else {
            $text = sprintf($this->Translate('Topic %s  ·  reported: %s'), $this->Topic() . '/' . $source . '/state', $this->Raw($ident) ?? '–');
        }
        $this->UpdateFormField('Details', 'caption', $text);
    }

    private function MappingRows(): array
    {
        $rows = [];
        foreach (SamsungKlimaCatalog::VALUES as $ident => [, $name, , , , , $sources]) {
            if ($sources !== []) {
                $rows[] = [
                    'Name'     => $this->Translate($name),
                    'Detected' => $this->Source($ident) ?? $this->Translate('not found'),
                    'Entity'   => $this->Mapping()[$ident] ?? '',
                    'Ident'    => $ident
                ];
            }
        }
        return $rows;
    }

    private function MissingCount(): int
    {
        return count(array_filter(SamsungKlimaCatalog::VALUES, function (array $value, string $ident): bool {
            return $value[6] !== [] && !in_array($ident, SamsungKlimaCatalog::OPTIONAL, true) && $this->Source($ident) === null;
        }, ARRAY_FILTER_USE_BOTH));
    }

    private function FillForm(array $items): array
    {
        $hasTopic = $this->Topic() !== '';
        $result = [];
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            switch ($item['name'] ?? '') {
                case 'Overview':
                    $item['caption'] = $this->OverviewText();
                    break;
                case 'ConnectionPanel':
                    $item['expanded'] = !$hasTopic;
                    $item['caption'] = $hasTopic ? sprintf($this->Translate('Connection – %s'), $this->Topic()) : $this->Translate('Connection');
                    break;
                case 'StartSetup':
                    if ($hasTopic) {
                        continue 2;
                    }
                    break;
                case 'ValuesPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $created = count(array_filter(array_keys($this->OfferedValues()), function (string $ident): bool {
                        return @$this->GetIDForIdent($ident) !== false;
                    }));
                    $item['caption'] = sprintf($this->Translate('Values – %d of %d created'), $created, count($this->OfferedValues()));
                    break;
                case 'SensorPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $value = $this->SensorValue();
                    $item['caption'] = sprintf($this->Translate('External room sensor – %s'), $this->RoomSensor() === 0
                        ? $this->Translate('not used')
                        : ($value === null ? $this->Translate('no valid value') : $this->FormatValue('RoomExtern', $value)));
                    break;
                case 'MeterPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $item['caption'] = sprintf($this->Translate('External energy meter – %s'), $this->MeterText());
                    break;
                case 'WindowPanel':
                case 'SetbackPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $item['caption'] = $item['name'] === 'WindowPanel' ? $this->WindowCaption() : $this->SetbackCaption();
                    break;
                case 'WindowHint':
                    $item['caption'] = $this->WindowHint($this->ReadPropertyInteger('WindowAction'));
                    break;
                case 'PresetsOfMode':
                case 'PresetsOfModeInfo':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    break;
                case 'ArchivePanel':
                    if (!$hasTopic || $this->ArchiveIdents() === []) {
                        continue 2;
                    }
                    $item['caption'] = $this->ArchiveCaption();
                    break;
                case 'ArchiveLine':
                    $item['caption'] = $this->ArchiveLines();
                    break;
                case 'ArchiveButton':
                    $item['visible'] = $this->ArchiveOff() !== [];
                    $item['confirm'] = $this->ArchiveQuestion();
                    break;
                case 'TilePanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $item['caption'] = $this->TileCaption($this->ReadPropertyInteger('TileDesign'));
                    break;
                case 'TileHint':
                    $item['caption'] = $this->TileHint($this->ReadPropertyInteger('TileDesign'));
                    break;
                case 'PushPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $active = count(array_filter(array_keys(self::PUSH_MESSAGES), function (string $name): bool {
                        return $this->ReadPropertyBoolean($name . 'Push');
                    }));
                    $item['caption'] = $active === 0 ? $this->Translate('Messages – none as push') : sprintf($this->Translate('Messages – %d as push'), $active);
                    break;
                case 'PushRowOffline':
                case 'PushRowError':
                case 'PushRowCommand':
                    $item = $this->PushElements(substr($item['name'], 7));
                    break;
                case 'PushTargetInfo':
                    $item['caption'] = $this->PushTargetText();
                    break;
                case 'Values':
                    $item['values'] = $this->SelectionRows();
                    break;
                case 'MappingPanel':
                    if (!$hasTopic) {
                        continue 2;
                    }
                    $missing = $this->MissingCount();
                    $item['caption'] = $missing === 0 ? $this->Translate('Assignment – everything recognised') : sprintf($this->Translate('Assignment – %d values not found'), $missing);
                    break;
                case 'Mapping':
                    $item['values'] = $this->MappingRows();
                    foreach ($item['columns'] as &$column) {
                        if ($column['name'] === 'Entity') {
                            $column['edit']['options'] = $this->EntityOptions();
                        }
                    }
                    unset($column);
                    break;
                case 'SetupWizard':
                    $item['visible'] = !$hasTopic;
                    $item['popup']['pages'][0]['items'] = $this->FillForm($item['popup']['pages'][0]['items']);
                    break;
                case 'WizardFound':
                    $item['options'] = $hasTopic ? [] : $this->FoundOptions();
                    $item['value'] = '';
                    break;
            }
            $result[] = $item;
        }
        return $result;
    }

    private function EntityOptions(): array
    {
        $entities = array_unique(array_merge($this->Data()['Entities'], array_values($this->Mapping())));
        sort($entities);
        $options = [['caption' => $this->Translate('– automatic –'), 'value' => '']];
        foreach ($entities as $entity) {
            $options[] = ['caption' => $entity, 'value' => $entity];
        }
        return $options;
    }

    /** Air conditioners the gateway found, for the setup assistant. */
    private function FoundOptions(): array
    {
        $options = [['caption' => $this->Translate('– please select –'), 'value' => '']];
        foreach ($this->Ask(['Function' => 'Devices']) ?? [] as $device) {
            $options[] = ['caption' => ($device['Name'] ?? '') . ' (' . ($device['Topic'] ?? '') . ')', 'value' => (string) ($device['Topic'] ?? '')];
        }
        return $options;
    }

    private function OverviewText(): string
    {
        if ($this->Topic() === '') {
            return $this->Translate('Not set up yet – select the air conditioner or enter its MQTT prefix.');
        }
        if (!$this->HasActiveParent()) {
            return '● ' . $this->Translate('No connection to the Samsung Klima Gateway – check the gateway at the top ("Change gateway").');
        }
        if (!$this->IsOnline() && $this->IsStarting()) {
            return '● ' . $this->Translate('Just started – the connection to the ESP is being checked.');
        }
        $values = $this->Data()['Values'];
        if ($values === []) {
            return '● ' . $this->Translate('No message of this air conditioner yet – check the MQTT prefix and whether the ESP is on.');
        }
        if (!$this->IsOnline()) {
            return '● ' . $this->Translate('The ESP of the air conditioner is offline.');
        }
        $parts = ['● ' . $this->Translate('Connected')];
        $power = $this->Convert('Power', $this->Raw('Power'));
        if ($power !== null) {
            $mode = $this->Convert('Mode', $this->Raw('Mode'));
            $text = $power === false ? $this->Translate('Off') : ($mode === null ? $this->Translate('On') : $this->FormatValue('Mode', $mode));
            $state = $this->OperatingState();
            if (in_array($state, [SamsungKlimaCatalog::STATE_WAITING, SamsungKlimaCatalog::STATE_STARTING, SamsungKlimaCatalog::STATE_DEFROST], true)) {
                $text .= ' (' . mb_strtolower($this->FormatValue('State', $state)) . ')';
            }
            if (in_array($this->Window(), [SamsungKlimaCatalog::BY_WINDOW_OFF, SamsungKlimaCatalog::BY_WINDOW_FAN], true)) {
                $text = sprintf($this->Translate('%s (window open)'), $power === false ? $this->Translate('Off') : $text);
            }
            $parts[] = $text;
        }
        foreach (['Room' => 'Room %s', 'Target' => 'Target %s'] as $ident => $text) {
            $value = $this->Convert($ident, $this->Raw($ident));
            $external = $ident === 'Room' ? $this->SensorValue() : null;
            if ($external !== null) {
                $parts[] = $value === null
                    ? sprintf($this->Translate($text), $this->FormatValue('RoomExtern', $external))
                    : sprintf($this->Translate('Room %s (air conditioner %s)'), $this->FormatValue('RoomExtern', $external), $this->FormatValue($ident, $value));
            } elseif ($value !== null) {
                $parts[] = $ident === 'Target' ? $this->TargetText($value) : sprintf($this->Translate($text), $this->FormatValue($ident, $value));
            }
        }
        if ($this->DataTime() > 0) {
            $parts[] = sprintf($this->Translate('last data %s'), date(date('Ymd') === date('Ymd', $this->DataTime()) ? 'H:i' : 'd.m. H:i', $this->DataTime()));
        }
        if ($this->IsStale()) {
            $parts[] = $this->Translate('measurements outdated');
        }
        return implode('  ·  ', $parts);
    }

    // ------------------------------------------------------------ helpers

    private function Topic(): string
    {
        return trim(trim($this->ReadPropertyString('Topic')), '/');
    }

    /** Rows of a list property. */
    private function Rows(string $property): array
    {
        $rows = json_decode($this->ReadPropertyString($property), true);
        return is_array($rows) ? array_filter($rows, 'is_array') : [];
    }

    private function ReadJson(string $attribute): array
    {
        $value = json_decode($this->ReadAttributeString($attribute), true);
        return is_array($value) ? $value : [];
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
