<?php

declare(strict_types=1);

/**
 * Tile of an air conditioner (HTML-SDK), three designs: standard, compact and extended.
 *
 * The page (module.html) only draws: texts, choices and values come from here. Curve and consumption are read from the
 * archive of Symcon only; what is not archived is not shown. The module keeps no points of its own.
 */
trait SamsungKlimaTile
{
    private function RegisterTile(): void
    {
        $this->RegisterPropertyInteger('TileDesign', SamsungKlimaCatalog::TILE_STANDARD);
        $this->RegisterTimer('Tile', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Tile\', \'\');');
        $this->SetVisualizationType(1);
    }

    /** Actions of timer, form and page; false = not one of these. */
    private function HandleTileAction(string $ident, $value): bool
    {
        switch ($ident) {
            case 'Tile':
                $this->TileSend();
                return true;
            case 'TileCommand':
                $this->TileCommand((string) $value);
                return true;
            case 'TileHint':
                $this->UpdateFormField('TilePanel', 'caption', $this->TileCaption((int) $value));
                $this->UpdateFormField('TileHint', 'caption', $this->TileHint((int) $value));
                return true;
        }
        return false;
    }

    // ------------------------------------------------------------ page

    private function TileHtml(): string
    {
        $data = json_encode($this->TileData(), self::JSON_FLAGS);
        $html = (string) file_get_contents(__DIR__ . '/../SamsungKlimaDevice/module.html');
        return str_replace('</body>', '<script>handleMessage(' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP) . ');</script></body>', $html);
    }

    /** Something changed: send soon, several messages of the ESP arrive together. */
    private function TileChanged(): void
    {
        if ($this->GetTimerInterval('Tile') === 0) {
            $this->SetTimerInterval('Tile', SamsungKlimaCatalog::TILE_DELAY_MS);
        }
    }

    private function TileSend(): void
    {
        $this->SetTimerInterval('Tile', 0);
        $data = $this->TileData();
        $state = $data;
        unset($state['now'], $state['last']);
        $hash = md5((string) json_encode($state, self::JSON_FLAGS));
        [$before, $time] = explode(' ', $this->GetBuffer('TileSent') . ' 0');
        if ($hash === $before && time() - (int) $time < SamsungKlimaCatalog::TILE_ALIVE) {
            return; // only the time of the last data is new
        }
        $this->SetBuffer('TileSent', $hash . ' ' . time());
        $this->UpdateVisualizationValue(json_encode($data, self::JSON_FLAGS));
    }

    /** A tap in the tile: {"i": ident, "v": value}. Problems appear in the tile instead of an error window. */
    private function TileCommand(string $json): void
    {
        $command = json_decode($json, true);
        $ident = (string) ($command['i'] ?? '');
        if (!in_array($ident, SamsungKlimaCatalog::CONTROLS, true) || !is_scalar($command['v'] ?? null)) {
            return;
        }
        try {
            $this->RequestAction($ident, $command['v']);
        } catch (Exception $e) {
            $this->TileNote($e->getMessage());
        }
        $this->SetBuffer('TileSent', ''); // the page waits for an answer, even if nothing changes
        $this->TileSend();
    }

    /** Shown in the tile for a few seconds. */
    private function TileNote(string $text): void
    {
        $this->SetBuffer('TileNote', json_encode(['text' => $text, 'time' => time()], self::JSON_FLAGS));
        $this->TileChanged();
    }

    // ------------------------------------------------------------ data

    private function TileData(): array
    {
        $design = $this->ReadPropertyInteger('TileDesign');
        $value = function (string $ident) {
            return $this->Convert($ident, $this->Raw($ident));
        };
        $power = $value('Power');
        $mode = $value('Mode');
        $state = $this->OperatingState();
        $target = $value('Target');
        $meter = $this->MeterValue('PowerSource') ?? $value('PowerNow');
        $room = $this->SensorValue() ?? $value('Room');
        $error = (int) $value('ErrorCode');
        $note = json_decode($this->GetBuffer('TileNote'), true);
        $text = function (string $ident, $value): ?string {
            return $value === null ? null : $this->FormatValue($ident, $value);
        };

        $data = [
            'design'  => $design,
            'ready'   => $this->Topic() !== '' && $this->Data()['Values'] !== [],
            'online'  => $this->IsOnline() ? 1 : ($this->IsStarting() ? 2 : 0),
            'locked'  => !$this->ReadPropertyBoolean('AllowControl'),
            'l'       => $this->TileLabels(),
            'kind'    => $this->TileKind($power, $mode, $state),
            'state'   => $this->TileStateText($power, $mode, $state),
            'running' => in_array($state, SamsungKlimaCatalog::STATES_RUNNING, true),
            'air'     => $power === true && $state !== SamsungKlimaCatalog::STATE_WAITING,
            'room'    => $text('Room', $room),
            'outside' => $text('Outside', $value('Outside')),
            'humidity' => $text('Humidity', $value('Humidity')),
            'watt'    => $text('PowerNow', $meter),
            'targetText' => $target === null ? null : $this->TargetText((float) $target),
            'today'   => null,
            'power'   => $power,
            'target'  => $target,
            'min'     => SamsungKlimaCatalog::TARGET_MIN,
            'max'     => SamsungKlimaCatalog::TARGET_MAX,
            'choices' => $this->TileChoices(),
            'setback' => $this->IsControl('Setback') && $this->Source('Target') !== null ? $this->ReadAttributeBoolean('SetbackOn') : null,
            'offAt'   => $this->ReadAttributeInteger('OffTime') > 0 ? date('H:i', $this->ReadAttributeInteger('OffTime')) : '',
            'wait'    => (object) array_map(static function (array $entry) {
                return $entry['expected'];
            }, $this->Pending()),
            'window'  => $this->Contacts() !== [] && $this->WindowIsOpen(),
            'error'   => $error !== 0 ? sprintf($this->Translate('Error code %d'), $error) : '',
            'stale'   => $this->IsStale(),
            'signal'  => $text('Signal', $value('Signal')),
            'note'    => isset($note['text'], $note['time']) && time() - $note['time'] < SamsungKlimaCatalog::TILE_NOTE ? $note : null,
            'last'    => $this->DataTime(),
            'now'     => time()
        ];
        return array_merge($data, $this->TileArchive($design));
    }

    /** Selections of the page: ident => [title, value, [[number, text], …]]; only what the air conditioner reports. */
    private function TileChoices(): array
    {
        $choices = [];
        foreach (['Mode', 'Fan', 'Swing', 'Preset'] as $ident) {
            if ($this->Source($ident) !== null) {
                $choices[$ident] = [$this->TileName($ident), $this->Convert($ident, $this->Raw($ident)), $this->TilePairs($this->Texts($ident, true))];
            }
        }
        if ($this->Source('Power') !== null) {
            $choices['OffTimer'] = [$this->TileName('OffTimer'), $this->ReadAttributeInteger('OffMinutes'), $this->TilePairs($this->Texts('OffTimer'))];
        }
        return $choices;
    }

    private function TilePairs(array $texts): array
    {
        return array_map(null, array_keys($texts), array_values($texts));
    }

    private function TileName(string $ident): string
    {
        return $this->Translate(SamsungKlimaCatalog::VALUES[$ident][1]);
    }

    private function TileLabels(): array
    {
        return [
            'on'       => $this->Translate('On'),
            'off'      => $this->Translate('Off'),
            'online'   => $this->Translate('Online'),
            'offline'  => $this->Translate('Offline'),
            'checking' => $this->Translate('Being checked'),
            'running'  => $this->Translate('Outdoor unit running'),
            'room'     => $this->TileName('Room'),
            'target'   => $this->TileName('Target'),
            'mode'     => $this->TileName('Mode'),
            'fan'      => $this->TileName('Fan'),
            'power'    => $this->Translate('Power'),
            'outside'  => $this->Translate('Outside'),
            'humidity' => $this->TileName('Humidity'),
            'today'    => $this->Translate('Energy today'),
            'setback'  => $this->TileName('Setback'),
            'control'  => $this->Translate('Operation'),
            'active'   => $this->Translate('%s active'),
            'hours'    => $this->Translate('last 24 hours'),
            'days'     => $this->Translate('last 7 days, kWh'),
            'energy'   => $this->Translate('Energy'),
            'now'      => $this->Translate('now'),
            'day'      => $this->Translate('today'),
            'roomLine' => $this->Translate('Room'),
            'targetLine' => $this->Translate('Target'),
            'link'     => $this->Translate('Connection'),
            'outdoor'  => $this->Translate('Outdoor unit'),
            'noError'  => $this->Translate('no fault'),
            'wifi'     => $this->Translate('WiFi of the ESP'),
            'window'   => $this->TileName('WindowOpen'),
            'lastS'    => $this->Translate('last data %d s ago'),
            'lastM'    => $this->Translate('last data %d min ago'),
            'lastAt'   => $this->Translate('last data %s'),
            'stale'    => $this->TileName('Stale'),
            'offAt'    => $this->Translate('off at %s'),
            'reach'    => $this->Translate('%s to %s'),
            'locked'   => $this->Translate('Display only – allow control in the instance.'),
            'empty'    => $this->Translate('No data of the air conditioner yet.'),
            'dec'      => $this->Translate('.')
        ];
    }

    /** Colour of the tile: heat, cool, dry, fan, auto or off. */
    private function TileKind(?bool $power, ?int $mode, ?int $state): string
    {
        if ($power !== true) {
            return 'off';
        }
        return SamsungKlimaCatalog::TILE_KINDS_STATE[$state] ?? SamsungKlimaCatalog::TILE_KINDS_MODE[$mode] ?? 'auto';
    }

    /** "Heizt", without a report of the outdoor unit the mode. */
    private function TileStateText(?bool $power, ?int $mode, ?int $state): string
    {
        if ($state !== null) {
            return $this->FormatValue('State', $state);
        }
        if ($power === null) {
            return '–';
        }
        return $power === false ? $this->Translate('Off') : ($mode === null ? $this->Translate('On') : $this->FormatValue('Mode', $mode));
    }

    // ------------------------------------------------------------ archive

    /** Variable the curve of the room comes from. */
    private function TileRoomIdent(): string
    {
        return $this->RoomSensor() > 0 ? 'RoomExtern' : 'Room';
    }

    /** Consumption of today, with the extended design also the last seven days and the curve of 24 hours. */
    private function TileArchive(int $design): array
    {
        $isExtended = $design === SamsungKlimaCatalog::TILE_EXTENDED;
        $idents = $isExtended ? [$this->ArchiveIdent(), $this->TileRoomIdent(), 'Target'] : [$this->ArchiveIdent()];
        $key = md5(json_encode([$design, intdiv(time(), SamsungKlimaCatalog::TILE_ARCHIVE_EVERY), array_map(function (string $ident): int {
            return $this->IsArchived($ident) ? (int) @$this->GetIDForIdent($ident) : 0;
        }, $idents)]));
        $cache = json_decode($this->GetBuffer('TileArchive'), true);
        if (is_array($cache) && ($cache['key'] ?? '') === $key) {
            return $cache['data'];
        }
        $data = ['days' => null, 'curve' => null, 'today' => null];
        $days = $this->TileDays($isExtended ? SamsungKlimaCatalog::TILE_DAYS : 1);
        if ($days !== []) {
            $today = end($days)[1];
            $data['today'] = $today === null ? null : number_format($today, 2, $this->Translate('.'), '') . ' kWh';
            $data['days'] = $isExtended ? $days : null;
        }
        if ($isExtended) {
            $room = $this->TileCurve($this->TileRoomIdent());
            if (array_filter($room, 'is_float') !== []) {
                $data['curve'] = ['end' => $this->TileCurveEnd(), 'step' => SamsungKlimaCatalog::TILE_STEP, 'room' => $room, 'target' => $this->TileCurve('Target')];
            }
        }
        $this->SetBuffer('TileArchive', json_encode(['key' => $key, 'data' => $data], self::JSON_FLAGS));
        return $data;
    }

    /** Consumption per day, today last: [[weekday, kWh or null], …]; [] = not archived as counter. */
    private function TileDays(int $count): array
    {
        if ($this->ArchiveState() !== 'ok') {
            return [];
        }
        $begin = strtotime('today -' . ($count - 1) . ' days');
        $rows = [];
        foreach (@AC_GetAggregatedValues($this->ArchiveID(), $this->GetIDForIdent($this->ArchiveIdent()), 1, $begin, time(), 0) ?: [] as $row) {
            $rows[date('Ymd', (int) $row['TimeStamp'])] = round((float) $row['Avg'], 3); // counter: growth of the day
        }
        $names = [$this->Translate('Su'), $this->Translate('Mo'), $this->Translate('Tu'), $this->Translate('We'), $this->Translate('Th'), $this->Translate('Fr'), $this->Translate('Sa')];
        $days = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $day = strtotime("today -$i days");
            $days[] = [$names[(int) date('w', $day)], $rows[date('Ymd', $day)] ?? null];
        }
        return $days;
    }

    private function TileCurveEnd(): int
    {
        return (intdiv(time(), SamsungKlimaCatalog::TILE_STEP) + 1) * SamsungKlimaCatalog::TILE_STEP;
    }

    /**
     * Value at the end of every step of the last 24 hours, null = nothing archived yet. Raw values, because a variable
     * is only written on a change: the last value counts until the next one.
     */
    private function TileCurve(string $ident): array
    {
        $end = $this->TileCurveEnd();
        $begin = $end - 86400;
        $records = [];
        if ($this->IsArchived($ident)) {
            $id = $this->GetIDForIdent($ident);
            // Newest first: the values of the 24 hours and the one that was valid at the beginning
            foreach ([[$begin + 1, $end, 0], [0, $begin, 1]] as [$from, $to, $limit]) {
                foreach (@AC_GetLoggedValues($this->ArchiveID(), $id, $from, $to, $limit) ?: [] as $row) {
                    $records[] = [(int) $row['TimeStamp'], (float) $row['Value']];
                }
            }
            $records = array_reverse($records);
        }
        $points = [];
        $value = null;
        $next = 0;
        for ($time = $begin; $time <= $end; $time += SamsungKlimaCatalog::TILE_STEP) {
            while (isset($records[$next]) && $records[$next][0] <= $time) {
                $value = round($records[$next++][1], 1);
            }
            $points[] = $value;
        }
        return $points;
    }

    // ------------------------------------------------------------ form

    private function TileDesignName(int $design): string
    {
        switch ($design) {
            case SamsungKlimaCatalog::TILE_COMPACT:
                return $this->Translate('Compact');
            case SamsungKlimaCatalog::TILE_EXTENDED:
                return $this->Translate('Extended');
        }
        return $this->Translate('Standard');
    }

    private function TileCaption(int $design): string
    {
        return sprintf($this->Translate('Tile – %s'), $this->TileDesignName($design));
    }

    private function TileHint(int $design): string
    {
        switch ($design) {
            case SamsungKlimaCatalog::TILE_COMPACT:
                return $this->Translate('All important values as a card, the operation below.');
            case SamsungKlimaCatalog::TILE_EXTENDED:
                return $this->Translate('Like Compact, plus room temperature of the last 24 hours, energy of the last 7 days and diagnosis. Needs space, best as a large tile.');
        }
        return $this->Translate('Picture of the system with outdoor unit and house, the operation below.');
    }
}
