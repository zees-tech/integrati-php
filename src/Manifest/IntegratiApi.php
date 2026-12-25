<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/** Marks an endpoint other apps may call through the gateway: '*' is one segment, '**' (last) the rest. */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class IntegratiApi
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly ?string $description = null,
    ) {
    }
}
