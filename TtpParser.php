<?php

class TtpParser
{
    private string $file_path;
    /** @var resource|false */
    private $file_handle;
    private string $file_content;

    public function __construct(string $file_path)
    {
        if (!file_exists($file_path) || !is_readable($file_path)) {
            throw new Exception('The file does not exist or cannot be read.');
        }

        $this->file_path = $file_path;
        $this->file_handle = fopen($this->file_path, 'rb');
        $content = file_get_contents($this->file_path);

        if ($this->file_handle === false || $content === false) {
            throw new Exception('Failed to read the file.');
        }

        $this->file_content = $content;
    }

    public function __destruct()
    {
        if (is_resource($this->file_handle)) {
            fclose($this->file_handle);
        }
    }

    public function parse(): array
    {
        return [
            'player_info' => $this->extractPlayerInfo(),
            'core_stats' => self::inspectCoreStats($this->file_content),
            'death_state' => self::inspectDeathState($this->file_content),
            'progression' => self::inspectProgression($this->file_content),
            'quests_and_pois' => $this->extractQuestsAndPois(),
        ];
    }

    /**
     * Detects the four consecutive 24-byte Stat records used for
     * Health, Stamina, Food, and Water in the tested v2.2/v2.3 layout.
     */
    public static function inspectCoreStats(string $content): array
    {
        $names = ['health', 'stamina', 'food', 'water'];
        $recordSize = 24;
        $requiredSize = $recordSize * count($names);
        $length = strlen($content);
        $maxScanOffset = min(512, max(0, $length - $requiredSize));

        for ($baseOffset = 0; $baseOffset <= $maxScanOffset; $baseOffset++) {
            $stats = [];
            $versions = [];
            $valid = true;

            foreach ($names as $index => $name) {
                $recordOffset = $baseOffset + ($index * $recordSize);
                if ($recordOffset + $recordSize > $length) {
                    $valid = false;
                    break;
                }

                $version = self::readUInt32LE($content, $recordOffset);
                $current = self::readFloatLE($content, $recordOffset + 4);
                $reserved = self::readFloatLE($content, $recordOffset + 8);
                $maximum = self::readFloatLE($content, $recordOffset + 12);
                $baseA = self::readFloatLE($content, $recordOffset + 16);
                $baseB = self::readFloatLE($content, $recordOffset + 20);

                $values = [$current, $reserved, $maximum, $baseA, $baseB];
                if ($version < 1 || $version > 20 || !self::allFinite($values)) {
                    $valid = false;
                    break;
                }

                if ($current < -1 || $current > 10000
                    || $maximum < 1 || $maximum > 1000
                    || $baseA < 1 || $baseA > 1000
                    || $baseB < 1 || $baseB > 1000
                    || $current > ($maximum + 500)) {
                    $valid = false;
                    break;
                }

                $versions[] = $version;
                $stats[$name] = [
                    'name' => $name,
                    'version' => $version,
                    'record_offset' => $recordOffset,
                    'current_offset' => $recordOffset + 4,
                    'maximum_offset' => $recordOffset + 12,
                    'current' => $current,
                    'maximum' => $maximum,
                    'current_hex_le' => strtoupper(bin2hex(substr($content, $recordOffset + 4, 4))),
                    'maximum_hex_le' => strtoupper(bin2hex(substr($content, $recordOffset + 12, 4))),
                ];
            }

            if ($valid && count(array_unique($versions)) === 1) {
                return [
                    'detected' => true,
                    'base_offset' => $baseOffset,
                    'record_size' => $recordSize,
                    'version' => $versions[0],
                    'stats' => $stats,
                ];
            }
        }

        return [
            'detected' => false,
            'base_offset' => null,
            'record_size' => $recordSize,
            'version' => null,
            'stats' => [],
        ];
    }

    /**
     * Detects the death-state trailer:
     * int32 deathUpdateTime, float32 currentLife, byte bDead,
     * byte 0x58 marker, byte moddedSaveFlag.
     */
    public static function inspectDeathState(string $content): array
    {
        $length = strlen($content);
        $candidates = [];

        for ($markerOffset = 9; $markerOffset < $length - 1; $markerOffset++) {
            if (ord($content[$markerOffset]) !== 0x58) {
                continue;
            }

            $deadFlag = ord($content[$markerOffset - 1]);
            $moddedFlag = ord($content[$markerOffset + 1]);
            if (!in_array($deadFlag, [0, 1], true) || !in_array($moddedFlag, [0, 1], true)) {
                continue;
            }

            $deathUpdateOffset = $markerOffset - 9;
            $currentLifeOffset = $markerOffset - 5;
            $deadFlagOffset = $markerOffset - 1;
            $deathUpdateTime = self::readInt32LE($content, $deathUpdateOffset);
            $currentLife = self::readFloatLE($content, $currentLifeOffset);

            if (!is_finite($currentLife) || $currentLife < 0 || $currentLife > 1000000000) {
                continue;
            }
            if ($deathUpdateTime < -1) {
                continue;
            }

            $score = 0;
            if ($markerOffset > 256) $score++;
            if ($deathUpdateTime <= 10000000) $score++;
            if ($currentLife <= 10000000) $score++;

            $candidates[] = [
                'score' => $score,
                'detected' => true,
                'dead' => ($deadFlag === 1),
                'dead_flag' => $deadFlag,
                'dead_flag_offset' => $deadFlagOffset,
                'marker_offset' => $markerOffset,
                'modded_flag_offset' => $markerOffset + 1,
                'modded_flag' => $moddedFlag,
                'death_update_time_offset' => $deathUpdateOffset,
                'death_update_time' => $deathUpdateTime,
                'current_life_offset' => $currentLifeOffset,
                'current_life' => $currentLife,
            ];
        }

        if (!$candidates) {
            return ['detected' => false, 'dead' => null, 'candidates_found' => 0];
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return $a['marker_offset'] <=> $b['marker_offset'];
            }
            return $b['score'] <=> $a['score'];
        });

        $best = $candidates[0];
        $best['candidates_found'] = count($candidates);
        unset($best['score']);
        return $best;
    }

    /**
     * Parses the embedded progressionData block.
     *
     * Observed v3 header:
     *   byte   version
     *   uint16 player level
     *   uint32 experience (raw saved value)
     *   uint16 unspent skill points
     *   uint32 entry count
     *
     * Observed entry:
     *   byte   entry version
     *   string progression name (.NET 7-bit length prefix)
     *   byte   human-facing level/value
     *   uint32 auxiliary game-owned value (preserved unchanged)
     *
     * The old editor read four bytes BEFORE each keyword. Those bytes are
     * record metadata/string-length bytes and are not the progression value.
     */
    public static function inspectProgression(string $content): array
    {
        $anchor = 'attperception';
        $searchOffset = 0;
        $length = strlen($content);
        $candidates = [];

        while (($nameOffset = strpos($content, $anchor, $searchOffset)) !== false) {
            $searchOffset = $nameOffset + 1;

            // The first vanilla record is: 0x01, 0x0D, "attperception".
            if ($nameOffset < 15
                || ord($content[$nameOffset - 2]) !== 1
                || ord($content[$nameOffset - 1]) !== strlen($anchor)) {
                continue;
            }

            $blockStart = $nameOffset - 15;
            $lengthOffset = $blockStart - 4;
            if ($lengthOffset < 0 || $blockStart + 13 > $length) {
                continue;
            }

            $blockLength = self::readUInt32LE($content, $lengthOffset);
            $blockEnd = $blockStart + $blockLength;
            if ($blockLength < 32 || $blockEnd > $length) {
                continue;
            }

            $version = ord($content[$blockStart]);
            $playerLevel = self::readUInt16LE($content, $blockStart + 1);
            $experience = self::readUInt32LE($content, $blockStart + 3);
            $skillPoints = self::readUInt16LE($content, $blockStart + 7);
            $entryCount = self::readUInt32LE($content, $blockStart + 9);

            if ($version < 1 || $version > 20
                || $playerLevel > 1000
                || $entryCount < 1 || $entryCount > 10000) {
                continue;
            }

            $position = $blockStart + 13;
            $entries = [];
            $valid = true;

            for ($index = 0; $index < $entryCount; $index++) {
                $entryStart = $position;
                if ($position >= $blockEnd) {
                    $valid = false;
                    break;
                }

                $entryVersion = ord($content[$position]);
                $position++;

                try {
                    [$nameLength, $position, $lengthPrefixSize] = self::read7BitEncodedInt($content, $position, $blockEnd);
                } catch (Throwable $e) {
                    $valid = false;
                    break;
                }

                if ($nameLength < 1 || $nameLength > 1024 || $position + $nameLength + 5 > $blockEnd) {
                    $valid = false;
                    break;
                }

                $name = substr($content, $position, $nameLength);
                if (!preg_match('/^[A-Za-z0-9_.$-]+$/', $name)) {
                    $valid = false;
                    break;
                }
                $nameOffsetInFile = $position;
                $position += $nameLength;

                // The actual human-facing level is the first byte AFTER the name.
                $valueOffset = $position;
                $value = ord($content[$position]);
                $position++;

                // Preserve this game-owned value; its meaning varies by entry type.
                $auxiliaryOffset = $position;
                $auxiliary = self::readUInt32LE($content, $position);
                $position += 4;

                $entries[] = [
                    'index' => $index,
                    'entry_start' => $entryStart,
                    'entry_version' => $entryVersion,
                    'length_prefix_size' => $lengthPrefixSize,
                    'name' => $name,
                    'name_offset' => $nameOffsetInFile,
                    'value' => $value,
                    'value_offset' => $valueOffset,
                    'auxiliary' => $auxiliary,
                    'auxiliary_offset' => $auxiliaryOffset,
                    'category' => self::progressionCategory($name),
                ];
            }

            if (!$valid || !$entries || ($entries[0]['name'] ?? '') !== $anchor) {
                continue;
            }

            $tailLength = $blockEnd - $position;
            if ($tailLength < 0 || $tailLength > 64) {
                continue;
            }

            $candidates[] = [
                'detected' => true,
                'length_offset' => $lengthOffset,
                'block_start' => $blockStart,
                'block_length' => $blockLength,
                'block_end' => $blockEnd,
                'version' => $version,
                'level' => $playerLevel,
                'level_offset' => $blockStart + 1,
                'experience' => $experience,
                'experience_offset' => $blockStart + 3,
                'skill_points' => $skillPoints,
                'skill_points_offset' => $blockStart + 7,
                'entry_count' => $entryCount,
                'entries_start' => $blockStart + 13,
                'entries_end' => $position,
                'tail_length' => $tailLength,
                'tail_hex' => strtoupper(bin2hex(substr($content, $position, $tailLength))),
                'entries' => $entries,
            ];
        }

        if (!$candidates) {
            return [
                'detected' => false,
                'entries' => [],
                'entry_count' => 0,
            ];
        }

        usort($candidates, static fn(array $a, array $b): int => $b['entry_count'] <=> $a['entry_count']);
        return $candidates[0];
    }

    private static function progressionCategory(string $name): string
    {
        if (str_starts_with($name, 'att')) return 'attributes';
        if (str_starts_with($name, 'crafting')) return 'crafting';
        if (str_starts_with($name, 'perk')) return 'perks';
        if (str_starts_with($name, 'skill')) return 'skills';
        return 'other';
    }

    /** @return array{0:int,1:int,2:int} */
    private static function read7BitEncodedInt(string $content, int $offset, int $limit): array
    {
        $result = 0;
        $shift = 0;
        $start = $offset;

        while ($offset < $limit) {
            $byte = ord($content[$offset]);
            $offset++;
            $result |= (($byte & 0x7F) << $shift);

            if (($byte & 0x80) === 0) {
                return [$result, $offset, $offset - $start];
            }

            $shift += 7;
            if ($shift > 28) {
                break;
            }
        }

        throw new RuntimeException('Invalid 7-bit encoded integer.');
    }

    private static function readUInt16LE(string $content, int $offset): int
    {
        $value = unpack('vvalue', substr($content, $offset, 2));
        return (int)($value['value'] ?? 0);
    }

    private static function readUInt32LE(string $content, int $offset): int
    {
        $value = unpack('Vvalue', substr($content, $offset, 4));
        return (int)($value['value'] ?? 0);
    }

    private static function readInt32LE(string $content, int $offset): int
    {
        $unsigned = self::readUInt32LE($content, $offset);
        return $unsigned > 0x7FFFFFFF ? $unsigned - 0x100000000 : $unsigned;
    }

    private static function readFloatLE(string $content, int $offset): float
    {
        $value = unpack('gvalue', substr($content, $offset, 4));
        return (float)($value['value'] ?? NAN);
    }

    private static function allFinite(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_finite($value)) return false;
        }
        return true;
    }

    private function extractPlayerInfo(): array
    {
        $info = ['name' => 'Automatic detection failed'];
        $anchor = "\xFF\xFF";
        $firstPos = strpos($this->file_content, $anchor);

        if ($firstPos !== false) {
            $secondPos = strpos($this->file_content, $anchor, $firstPos + strlen($anchor));
            if ($secondPos !== false) {
                $subject = substr($this->file_content, $secondPos + strlen($anchor));
                if (preg_match('/([ -~]{3,})/', $subject, $matches)) {
                    $info['name'] = trim($matches[1]);
                }
            }
        }

        if (preg_match('/(EOS\s[0-9a-f]{32})/', $this->file_content, $matches)) {
            $info['eos_id'] = $matches[1];
        }

        return $info;
    }

    private function extractQuestsAndPois(): array
    {
        preg_match_all('/(quest_[a-zA-Z0-9_]+|tier[1-9]_[a-zA-Z0-9_]+|POIName\s[^\x00-\x1F]+)/', $this->file_content, $matches);
        $quests = array_unique($matches[0]);
        return array_slice($quests, 0, 50);
    }
}
