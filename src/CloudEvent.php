<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * CloudEvents 1.0 messages as Integrati carries them, as plain arrays: specversion, id, type,
 * subject, time, tenantid, correlationid, data... Integrati sets source (the sending app), on
 * commands and replies commandid, and on events sent again from its history backfill.
 */
final class CloudEvent
{
    /**
     * A new event of $type (e.g. "blueraiz.crm.lead.created.v1") with a fresh id, unless $attributes has one.
     *
     * @param array<string, mixed> $attributes Other attributes: id, subject, tenantid, correlationid, ...
     * @return array<string, mixed>
     */
    public static function create(string $type, mixed $data = null, array $attributes = []): array
    {
        $event = ['specversion' => '1.0', 'id' => $attributes['id'] ?? self::uuid(), 'type' => $type] + $attributes;
        if ($data !== null) {
            $event['data'] = $data;
        }
        return $event;
    }

    /**
     * True when Integrati sent the event again from its history (it may have been handled before).
     *
     * @param array<string, mixed> $event
     */
    public static function isBackfill(array $event): bool
    {
        return isset($event['backfill']) && is_string($event['backfill']);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
