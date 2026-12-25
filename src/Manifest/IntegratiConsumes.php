<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/** Marks a webhook (a controller method or class) that receives events matching $pattern at $path. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class IntegratiConsumes
{
    public function __construct(
        public readonly string $pattern,
        public readonly ?string $path = null,
        public readonly ?string $description = null,
        public readonly string $delivery = 'webhook',
    ) {
    }
}
