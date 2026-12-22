<?php

declare(strict_types=1);

/**
 * Targets of push messages, set once in the gateway for all air conditioners: tile visualization, WebFront or
 * Pushover. The using class registers the properties PushVisu1 and PushVisu2.
 */
trait SamsungKlimaPushTargets
{
    /** Selected targets that exist. */
    private function PushTargets(?array $ids = null): array
    {
        $ids = $ids ?? [$this->ReadPropertyInteger('PushVisu1'), $this->ReadPropertyInteger('PushVisu2')];
        return array_values(array_unique(array_filter($ids, static function ($id): bool {
            return is_int($id) && $id >= 10000 && IPS_InstanceExists($id);
        })));
    }

    /** What a target is: 'webfront', 'pushover', 'tile' (tile visualization) or '' (not supported). */
    private function TargetKind(int $id): string
    {
        if ($id < 10000 || !IPS_InstanceExists($id)) {
            return '';
        }
        $module = IPS_GetInstance($id)['ModuleInfo'];
        $name = (string) ($module['ModuleName'] ?? '');
        if ($module['ModuleID'] === SamsungKlimaGUID::WEBFRONT || stripos($name, 'WebFront') !== false) {
            return 'webfront';
        }
        if ($module['ModuleID'] === SamsungKlimaGUID::PUSHOVER || stripos($name, 'Pushover') !== false) {
            return 'pushover';
        }
        return stripos($name, 'Visu') !== false || stripos($name, 'Tile') !== false || stripos($name, 'Kachel') !== false ? 'tile' : '';
    }

    /** Text next to a target field: what the module recognised. */
    private function TargetKindText(int $id): string
    {
        if ($id < 10000) {
            return '';
        }
        $kind = $this->TargetKind($id);
        return [
            'tile'     => $this->Translate('tile visualization'),
            'webfront' => 'WebFront',
            'pushover' => 'Pushover',
            ''         => $this->Translate('is not supported')
        ][$kind];
    }

    /**
     * Sends a push message to the targets set here (for every air conditioner). Symcon sends it to all devices of a
     * visualization that have "Receive notifications" ticked, Pushover to the devices of the Pushover account.
     * Returns the names it went to and the errors.
     */
    private function SendPush(string $title, string $text, ?array $targets = null): array
    {
        $title = mb_substr(trim($title), 0, 32);
        $text = mb_substr(trim($text), 0, 256);
        $result = ['sent' => [], 'errors' => []];
        $targets = $this->PushTargets($targets);
        if ($targets === []) {
            $result['errors'][] = $this->Translate('No target is set in the gateway (section "Notifications").');
            return $result;
        }
        foreach ($targets as $id) {
            $name = IPS_GetName($id);
            $kind = $this->TargetKind($id);
            $function = ['webfront' => 'WFC_PushNotification', 'pushover' => 'TUPO_SendMessage', 'tile' => 'VISU_PostNotification'][$kind] ?? '';
            if ($function !== '' && !function_exists($function)) {
                $result['errors'][] = sprintf($this->Translate('Push to "%s" failed.'), $name);
                continue;
            }
            try {
                switch ($kind) {
                    case 'webfront':
                        $ok = WFC_PushNotification($id, $title, $text, '', 0);
                        break;
                    case 'pushover':
                        $ok = TUPO_SendMessage($id, $title, $text, 0);
                        break;
                    case 'tile':
                        $ok = VISU_PostNotification($id, $title, $text, 'Info', 0);
                        break;
                    default:
                        $result['errors'][] = sprintf($this->Translate('"%s" is not a tile visualization, WebFront or Pushover instance.'), $name);
                        continue 2;
                }
            } catch (Throwable $e) {
                $ok = false;
                $this->SendDebug('Push ' . $name, $e->getMessage(), 0);
            }
            if ($ok === false) {
                $result['errors'][] = sprintf($this->Translate('Push to "%s" failed.'), $name);
            } else {
                $result['sent'][] = $name;
            }
        }
        return $result;
    }

    /** Button "Send test push" – with the targets as they are in the form (also before "Apply changes"). */
    private function TargetTest(string $selection): void
    {
        $ids = json_decode($selection, true);
        $result = $this->SendPush('Samsung Klima Test', $this->Translate('Test message of the Samsung Klima Gateway – push messages arrive.'), is_array($ids) ? array_map('intval', $ids) : null);
        $this->UpdateFormField('PushResult', 'caption', $this->PushResultText($result));
    }

    private function PushResultText(array $result): string
    {
        $parts = [];
        if ($result['sent'] !== []) {
            $parts[] = sprintf($this->Translate('Test sent to %s – %s'), implode(', ', $result['sent']), date('H:i'));
        }
        return implode(' · ', array_merge($parts, $result['errors']));
    }
}
