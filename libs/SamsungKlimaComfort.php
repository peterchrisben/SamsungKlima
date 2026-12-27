<?php

declare(strict_types=1);

/**
 * Window contacts and setback of an air conditioner.
 *
 * Both only change the unit for a while: "Target temperature" keeps the normal value (base) meanwhile, "Setpoint at the
 * unit" shows what is really set. A change by remote control or app is recognised and taken over.
 */
trait SamsungKlimaComfort
{
    /** Read once per call. */
    private ?array $contacts = null;

    private function RegisterComfort(): void
    {
        $this->RegisterPropertyString('WindowContacts', '[]');      // yes/no contacts [{VariableID, Inverted}]
        $this->RegisterPropertyString('WindowValueContacts', '[]'); // contacts with several states [{VariableID, OpenValues}]
        $this->RegisterPropertyInteger('WindowDelay', 60);          // seconds
        $this->RegisterPropertyInteger('WindowAction', SamsungKlimaCatalog::WINDOW_OFF);
        $this->RegisterPropertyInteger('SetbackDelta', 0);          // degrees, 0 = not used

        $this->RegisterAttributeBoolean('SetbackOn', false);
        $this->RegisterAttributeString('Window', '');      // what the module did for an open window, see WINDOW_… below
        $this->RegisterAttributeInteger('WindowAt', 0);    // … and when
        $this->RegisterAttributeString('Before', '{}');    // mode, fan speed and presets before that
        // base = normal target (0 = nothing changed), wanted = last sent, seen = confirmed (0 = not yet), at = time, due = to send again
        $this->RegisterAttributeString('TargetState', '{}');

        $this->RegisterTimer('Window', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Window\', \'\');');
        $this->RegisterTimer('Restore', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Restore\', \'\');');
    }

    /** Actions of timers and form; false = not one of these. */
    private function HandleComfortAction(string $ident, $value): bool
    {
        switch ($ident) {
            case 'Window':
                $this->WindowDue();
                return true;
            case 'Restore':
                $this->RestoreDue();
                return true;
            case 'Setback':
                $this->SetSetback((bool) $value);
                return true;
            case 'WindowHint':
                $this->UpdateFormField('WindowHint', 'caption', $this->WindowHint((int) $value));
                return true;
        }
        return false;
    }

    /** After every start and change of the settings, with current values. */
    private function ReviewComfort(): void
    {
        $this->TargetReported();
        $this->EvaluateWindows();
        $this->ApplyTarget();
    }

    /** Every minute: what no message has settled. */
    private function CheckComfort(): void
    {
        $this->WindowReported();
        $this->TargetReported();
        $state = $this->TargetState();
        if ($state['base'] > 0 && $state['seen'] === 0 && !$state['due'] && time() - $state['at'] > 60) {
            $this->GiveUpTarget($state); // not taken over – the warning has already been given
        }
        $this->ApplyTarget();
        if ($this->Window() === '' && $this->ReadJson('Before') !== [] && time() - $this->ReadAttributeInteger('WindowAt') > 300) {
            $this->WriteAttributeString('Before', '{}');
        }
    }

    /** A value was reported that windows and setback depend on. */
    private function ComfortReported(string $entity): void
    {
        if (in_array($entity, [$this->Source('Power'), $this->Source('Mode')], true)) {
            $this->WindowReported();
            $this->ApplyTarget();
        }
    }

    /** The user changes something from Symcon while the module has changed the unit: the choice of the user counts. */
    private function ChangedByUser(string $ident): void
    {
        $window = $this->Window();
        if (($ident === 'Power' && $window === SamsungKlimaCatalog::BY_WINDOW_OFF)
            || ($ident === 'Mode' && in_array($window, [SamsungKlimaCatalog::BY_WINDOW_FAN, SamsungKlimaCatalog::BY_WINDOW_WAIT], true))) {
            $this->SetWindow($this->WindowIsOpen() ? SamsungKlimaCatalog::BY_HAND : '');
            $this->WriteAttributeString('Before', '{}');
            return;
        }
        $before = $this->ReadJson('Before');
        if (in_array($ident, ['Fan', 'Preset', 'DryComfort'], true) && $before !== []) {
            unset($before[$ident]);
            if ($ident !== 'Fan') {
                unset($before['Preset'], $before['DryComfort']); // share one setting of the unit
            }
            $this->WriteAttributeString('Before', json_encode($before));
        }
    }

    // ------------------------------------------------------------ window contacts

    /** @return array<int, array{id: int, open: string[]}> contacts that exist; open = values that mean open, [] = automatic */
    private function Contacts(): array
    {
        if ($this->contacts === null) {
            $this->contacts = [];
            foreach ($this->Rows('WindowContacts') as $row) {
                $this->contacts[] = ['id' => (int) ($row['VariableID'] ?? 0), 'open' => empty($row['Inverted']) ? [] : ['false']];
            }
            foreach ($this->Rows('WindowValueContacts') as $row) {
                $values = array_map(static function (string $value): string {
                    return mb_strtolower(trim($value));
                }, preg_split('/[,;]/', (string) ($row['OpenValues'] ?? '')));
                $this->contacts[] = ['id' => (int) ($row['VariableID'] ?? 0), 'open' => array_values(array_filter($values, 'strlen'))];
            }
            $this->contacts = array_values(array_filter($this->contacts, static function (array $contact): bool {
                return $contact['id'] >= 10000 && IPS_VariableExists($contact['id']);
            }));
        }
        return $this->contacts;
    }

    private function WindowIsOpen(): bool
    {
        foreach ($this->Contacts() as $contact) {
            if ($this->IsContactOpen(GetValue($contact['id']), $contact['open'])) {
                return true;
            }
        }
        return false;
    }

    /** Automatic: true, a number above 0 or a word such as "offen"; else one of the given values. */
    private function IsContactOpen($value, array $open): bool
    {
        if (is_bool($value)) {
            return $open === [] ? $value : !$value;
        }
        $text = mb_strtolower(trim((string) $value));
        if ($open === []) {
            return is_numeric($text) ? (float) $text > 0 : in_array($text, SamsungKlimaCatalog::OPEN_WORDS, true);
        }
        foreach ($open as $wanted) {
            if ($text === $wanted || (is_numeric($text) && is_numeric($wanted) && (float) $text === (float) $wanted)) {
                return true;
            }
        }
        return false;
    }

    private function Window(): string
    {
        return $this->ReadAttributeString('Window');
    }

    private function SetWindow(string $window): void
    {
        $this->WriteAttributeString('Window', $window);
        $this->WriteAttributeInteger('WindowAt', time());
    }

    /** The unit may still report the state before a command of the module. */
    private function IsWindowFresh(): bool
    {
        return time() - $this->ReadAttributeInteger('WindowAt') <= SamsungKlimaCatalog::COMMAND_GRACE;
    }

    private function Reported(string $ident)
    {
        return $this->Convert($ident, $this->Raw($ident));
    }

    /** A contact or the settings changed: start the waiting time or undo what was done for the open window. */
    private function EvaluateWindows(): void
    {
        $this->StoreValue('WindowOpen');
        if ($this->Reported('Power') === null) {
            return; // no values yet
        }
        $isUsed = $this->Contacts() !== [] && $this->ReadPropertyBoolean('AllowControl');
        if ($isUsed && $this->WindowIsOpen()) {
            if ($this->Window() === SamsungKlimaCatalog::BY_WINDOW_WAIT) {
                $this->SetWindow(SamsungKlimaCatalog::BY_WINDOW_FAN);
            } elseif ($this->Window() === '' && $this->GetTimerInterval('Window') === 0) {
                $delay = max(0, $this->ReadPropertyInteger('WindowDelay'));
                $delay > 0 ? $this->SetTimerInterval('Window', $delay * 1000) : $this->OpenedLongEnough();
            }
            return;
        }
        $this->SetTimerInterval('Window', 0);
        try {
            switch ($this->Window()) {
                case SamsungKlimaCatalog::BY_WINDOW_OFF:
                    $this->EndWindowOff($isUsed);
                    break;
                case SamsungKlimaCatalog::BY_WINDOW_FAN:
                case SamsungKlimaCatalog::BY_WINDOW_WAIT:
                    $this->EndWindowFan();
                    break;
                case '':
                    return;
                default:
                    $this->SetWindow('');
            }
            $this->SetBuffer('WindowWarned', '');
        } catch (Exception $e) {
            $this->WindowFailed($e);
            return;
        }
        $this->ApplyTarget();
    }

    private function WindowDue(): void
    {
        $this->SetTimerInterval('Window', 0);
        if ($this->Window() === '' && $this->Contacts() !== [] && $this->WindowIsOpen() && $this->ReadPropertyBoolean('AllowControl')) {
            $this->OpenedLongEnough();
        } else {
            $this->EvaluateWindows(); // second try after an error
        }
    }

    private function OpenedLongEnough(): void
    {
        $mode = $this->Reported('Mode');
        $action = $this->Reported('Power') === true ? SamsungKlimaCatalog::WindowAction($this->ReadPropertyInteger('WindowAction'), $mode) : SamsungKlimaCatalog::BY_HAND;
        if ($this->ReadJson('Before') === []) { // else the values from before the last window are not back yet
            $before = [];
            foreach (['Mode', 'Fan', 'Preset', 'DryComfort'] as $ident) {
                $before[$ident] = $this->Reported($ident);
            }
            $this->WriteAttributeString('Before', json_encode($before));
        }
        $this->SetWindow($action); // first, so that the reported change is not taken for one by hand
        try {
            switch ($action) {
                case SamsungKlimaCatalog::BY_WINDOW_OFF:
                    $this->Send('Power', false);
                    $this->LogMessage($this->Translate('Window open – air conditioner switched off.'), KL_MESSAGE);
                    break;
                case SamsungKlimaCatalog::BY_WINDOW_FAN:
                    $this->Send('Mode', 3);
                    $this->LogMessage($this->Translate('Window open – air conditioner switched to fan only.'), KL_MESSAGE);
                    break;
                case SamsungKlimaCatalog::BY_WINDOW_LOW:
                    $this->WriteAttributeString('Before', '{}');
                    $this->LogMessage($this->Translate('Window open – air conditioner turned down.'), KL_MESSAGE);
                    $this->ApplyTarget();
                    break;
                default: // off or only a fan: nothing to do, and nothing to undo later
                    $this->WriteAttributeString('Before', '{}');
            }
            $this->SetBuffer('WindowWarned', '');
        } catch (Exception $e) {
            $this->SetWindow('');
            $this->WriteAttributeString('Before', '{}');
            $this->WindowFailed($e);
        }
    }

    /** Warns once and tries again every minute. */
    private function WindowFailed(Exception $e): void
    {
        if ($this->GetBuffer('WindowWarned') === '') {
            $this->SetBuffer('WindowWarned', '1');
            $this->LogMessage(sprintf($this->Translate('Window contact: the air conditioner could not be switched: %s'), $e->getMessage()), KL_WARNING);
        }
        $this->SetTimerInterval('Window', 60000);
    }

    /** @param bool $isUsed false = control was locked or the contacts removed: then nothing is switched on */
    private function EndWindowOff(bool $isUsed): void
    {
        if (!$isUsed || ($this->Reported('Power') === true && !$this->IsWindowFresh())) {
            $this->SetWindow('');
            $this->WriteAttributeString('Before', '{}');
            return;
        }
        $mode = $this->ReadJson('Before')['Mode'] ?? null;
        if ($mode !== null && $this->IsClimateMode('Power')) {
            $this->Send('Mode', $mode); // only the climate entity: choosing the mode switches on
        } else {
            $this->Send('Power', true);
        }
        $this->SetWindow('');
        $this->LogMessage($this->Translate('All windows closed – air conditioner switched on again.'), KL_MESSAGE);
    }

    private function EndWindowFan(): void
    {
        $mode = $this->ReadJson('Before')['Mode'] ?? null;
        if ($mode === null || ($this->Reported('Mode') !== 3 && !$this->IsWindowFresh() && $this->Reported('Power') === true)) {
            $this->SetWindow('');
            $this->WriteAttributeString('Before', '{}');
            return;
        }
        if ($this->Reported('Power') !== true) {
            // Switched off meanwhile: choosing a mode now could switch it on
            $this->SetWindow(SamsungKlimaCatalog::BY_WINDOW_WAIT);
            return;
        }
        $this->Send('Mode', $mode);
        $this->SetWindow('');
        $this->LogMessage($this->Translate('All windows closed – previous mode set again.'), KL_MESSAGE);
    }

    /** Recognises changes by remote control or app and goes on with what waits for the unit. */
    private function WindowReported(): void
    {
        $power = $this->Reported('Power');
        $mode = $this->Reported('Mode');
        switch ($this->Window()) {
            case SamsungKlimaCatalog::BY_WINDOW_OFF:
                $isByHand = $power === true;
                break;
            case SamsungKlimaCatalog::BY_WINDOW_FAN:
                $isByHand = $power === true && $mode !== 3;
                break;
            case SamsungKlimaCatalog::BY_WINDOW_WAIT:
                if ($power === true) {
                    $this->EvaluateWindows();
                }
                return;
            case '':
                $before = $this->ReadJson('Before');
                if ($before !== [] && $power === true && $mode === ($before['Mode'] ?? null) && $this->GetTimerInterval('Restore') === 0) {
                    $this->SetTimerInterval('Restore', SamsungKlimaCatalog::RESTORE_AFTER * 1000);
                }
                return;
            default:
                return;
        }
        if ($isByHand && !$this->IsWindowFresh()) {
            $this->SetWindow(SamsungKlimaCatalog::BY_HAND);
            $this->WriteAttributeString('Before', '{}');
        }
    }

    /** Some time after the unit runs again: set what it did not keep by itself. */
    private function RestoreDue(): void
    {
        $this->SetTimerInterval('Restore', 0);
        $before = $this->ReadJson('Before');
        if ($this->Window() !== '' || $before === []) {
            return;
        }
        $this->WriteAttributeString('Before', '{}');
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            return;
        }
        $wanted = [];
        if (!in_array($this->Reported('Mode'), [0, 2], true)) { // in these modes the unit chooses the fan speed
            $wanted['Fan'] = $before['Fan'] ?? null;
        }
        $isDryComfort = ($before['DryComfort'] ?? null) === true;
        $wanted[$isDryComfort ? 'DryComfort' : 'Preset'] = $isDryComfort ? true : ($before['Preset'] ?? null);
        foreach ($wanted as $ident => $value) {
            if ($value === null || $this->Source($ident) === null || $this->Reported($ident) === $value) {
                continue;
            }
            try {
                $this->Send($ident, $value);
            } catch (Exception $e) {
                $this->SendDebug('Restore ' . $ident, $e->getMessage(), 0);
            }
        }
    }

    // ------------------------------------------------------------ setback and target temperature

    private function SetSetback(bool $isOn): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            throw new Exception($this->Translate('Control is not allowed. Switch on "Allow control" in the instance first.'));
        }
        if ($this->ReadPropertyInteger('SetbackDelta') <= 0) {
            throw new Exception($this->Translate('Enter by how many degrees under "Setback" in the instance first.'));
        }
        $this->WriteAttributeBoolean('SetbackOn', $isOn);
        $this->StoreValue('Setback');
        $this->ApplyTarget();
    }

    private function TargetState(): array
    {
        return $this->ReadJson('TargetState') + ['base' => 0, 'wanted' => 0, 'seen' => 0, 'at' => 0, 'due' => false];
    }

    private function SaveTargetState(array $state): void
    {
        $this->WriteAttributeString('TargetState', json_encode($state));
        $this->StoreValue('Target');
        $this->StoreValue('UnitTarget');
    }

    private function UnitTarget(): ?int
    {
        $target = SamsungKlimaCatalog::Number($this->Raw('UnitTarget'));
        return $target === null ? null : (int) round($target);
    }

    /** Degrees the setback changes the target by in this mode: heating down, cooling and drying up. */
    private function SetbackOffset(?int $mode): int
    {
        if (!$this->ReadAttributeBoolean('SetbackOn') || !$this->ReadPropertyBoolean('AllowControl')) {
            return 0;
        }
        return $this->ReadPropertyInteger('SetbackDelta') * ([1 => 1, 2 => 1, 4 => -1][$mode] ?? 0);
    }

    /** Target the unit should have now; null = the normal one. */
    private function ChangedTarget(int $base, ?int $mode): ?int
    {
        if ($this->Window() === SamsungKlimaCatalog::BY_WINDOW_LOW && in_array($mode, [1, 2, 4], true)) {
            return $mode === 4 ? SamsungKlimaCatalog::TARGET_MIN : SamsungKlimaCatalog::TARGET_MAX;
        }
        $offset = $this->SetbackOffset($mode);
        return $offset === 0 ? null : $this->LimitTarget($base + $offset);
    }

    private function LimitTarget(int $target): int
    {
        return max(SamsungKlimaCatalog::TARGET_MIN, min(SamsungKlimaCatalog::TARGET_MAX, $target));
    }

    /**
     * Sends the target if it has to change. Only while the unit runs, and not in "fan only", where it takes none:
     * it is made up for as soon as that is over.
     */
    private function ApplyTarget(): void
    {
        $mode = $this->Reported('Mode');
        $reported = $this->UnitTarget();
        if ($this->Reported('Power') !== true || $mode === null || $mode === 3 || $reported === null) {
            return;
        }
        $state = $this->TargetState();
        $base = $state['base'] > 0 ? $state['base'] : (int) ($this->Pending()['Target']['expected'] ?? $reported);
        $changed = $this->ChangedTarget($base, $mode);
        if ($changed === null && $state['base'] === 0) {
            return;
        }
        $target = $changed ?? $base;
        if ($target === $state['wanted'] && !$state['due']) {
            return;
        }
        $isDue = $state['due'];
        $state = ['base' => $base, 'wanted' => $target, 'seen' => 0, 'at' => time(), 'due' => false];
        $pending = $this->Pending();
        $isUnderway = isset($pending['Target']) || isset($pending['UnitTarget']); // then the reported value is about to change
        unset($pending['Target'], $pending['UnitTarget']); // replaced by this command
        $this->SavePending($pending);
        if ($reported === $target && !$isUnderway) {
            $state['seen'] = $target;
            $this->SaveTargetState($changed === null ? [] : $state);
            return;
        }
        $this->SaveTargetState($state);
        try {
            $this->Send('UnitTarget', $target);
        } catch (Exception $e) {
            $this->SaveTargetState(['due' => true] + $state); // again with the next check
            if (!$isDue) {
                $this->LogMessage(sprintf($this->Translate('The target temperature could not be set: %s'), $e->getMessage()), KL_WARNING);
            }
        }
    }

    /** Compares the reported target with the one sent: confirmed, or changed by remote control or app. */
    private function TargetReported(): void
    {
        $state = $this->TargetState();
        $reported = $this->UnitTarget();
        if ($state['base'] === 0 || $state['due'] || $reported === null) {
            return;
        }
        $mode = $this->Reported('Mode');
        if ($state['seen'] === 0) {
            if ($reported === $state['wanted']) {
                $state['seen'] = $reported;
                $this->SaveTargetState($this->ChangedTarget($state['base'], $mode) === null && $mode !== 3 ? [] : $state);
            }
            return;
        }
        if ($reported === $state['seen'] || time() - $state['at'] <= SamsungKlimaCatalog::COMMAND_GRACE) {
            return;
        }
        if ($this->Window() === SamsungKlimaCatalog::BY_WINDOW_LOW) {
            $this->SetWindow(SamsungKlimaCatalog::BY_HAND);
        }
        $this->GiveUpTarget($state);
    }

    /**
     * What the unit has now counts. Changed by hand: it is the new normal target, with the setback calculated back.
     * Command not taken over: the normal target stays, nothing is sent again.
     */
    private function GiveUpTarget(array $state): void
    {
        $mode = $this->Reported('Mode');
        $reported = $this->UnitTarget();
        $base = $state['seen'] === 0 ? $state['base'] : $this->LimitTarget((int) $reported - $this->SetbackOffset($mode));
        if ($reported === null || $this->ChangedTarget($base, $mode) === null) {
            $this->SaveTargetState([]);
            return;
        }
        $this->SaveTargetState(['base' => $base, 'wanted' => $this->ChangedTarget($base, $mode), 'seen' => $reported, 'at' => time(), 'due' => false]);
    }

    /** "Target temperature" changed in Symcon while the unit has another one; false = nothing special. */
    private function SetNormalTarget($value): bool
    {
        $state = $this->TargetState();
        if ($state['base'] === 0) {
            return false;
        }
        [, $target] = $this->Command('UnitTarget', $value); // checks the limits
        $state['base'] = (int) $target;
        $this->SaveTargetState($state);
        $this->ApplyTarget();
        return true;
    }

    // ------------------------------------------------------------ form

    private function WindowCaption(): string
    {
        $count = count($this->Contacts());
        if ($count === 0) {
            return $this->Translate('Window contacts – not used');
        }
        $state = $this->WindowIsOpen() ? $this->Translate('open') : $this->Translate('all closed');
        return $count === 1
            ? sprintf($this->Translate('Window contacts – 1 contact, %s'), $this->WindowIsOpen() ? $this->Translate('open') : $this->Translate('closed'))
            : sprintf($this->Translate('Window contacts – %d contacts, %s'), $count, $state);
    }

    private function SetbackCaption(): string
    {
        $delta = $this->ReadPropertyInteger('SetbackDelta');
        if ($delta <= 0) {
            return $this->Translate('Setback – not used');
        }
        return sprintf($this->ReadAttributeBoolean('SetbackOn') ? $this->Translate('Setback – by %d °C, on now') : $this->Translate('Setback – by %d °C, off now'), $delta);
    }

    private function WindowHint(int $action): string
    {
        switch ($action) {
            case SamsungKlimaCatalog::WINDOW_LOW:
                return sprintf($this->Translate('The air conditioner stays on, with %d °C when heating and %d °C when cooling. In "Auto" it is switched off instead.'), SamsungKlimaCatalog::TARGET_MIN, SamsungKlimaCatalog::TARGET_MAX);
            case SamsungKlimaCatalog::WINDOW_FAN:
                return $this->Translate('The air conditioner only ventilates. Afterwards the previous mode applies again.');
            case SamsungKlimaCatalog::WINDOW_MULTI:
                return $this->Translate('For outdoor units with several indoor units: none of them can ventilate while another one is heating. In "Auto" it is switched off.');
        }
        return $this->Translate('The air conditioner is switched off after the waiting time. When all windows are closed, it is switched on again – but only if the module switched it off.');
    }

    /** "Target 22 °C", with what applies at the moment instead. */
    private function TargetText(float $target): string
    {
        $text = sprintf($this->Translate('Target %s'), $this->FormatValue('Target', $target));
        $changed = $this->TargetState()['base'] > 0 ? $this->ChangedTarget((int) $target, $this->Reported('Mode')) : null;
        if ($changed === null || $changed === (int) $target) {
            return $text;
        }
        $value = $this->FormatValue('Target', $changed);
        if ($this->Window() === SamsungKlimaCatalog::BY_WINDOW_LOW) {
            return $text . sprintf($this->Translate(', window open: %s'), $value);
        }
        return $text . sprintf($changed < $target ? $this->Translate(', lowered to %s') : $this->Translate(', raised to %s'), $value);
    }
}
