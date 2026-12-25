<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/**
 * Marks an event's data class: the manifest lists it under "publishes", with a JSON Schema made from
 * its typed properties, and IntegratiClient::publishEvent() takes the event type from it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class IntegratiEvent
{
    public function __construct(public readonly string $type, public readonly ?string $description = null)
    {
    }
}
