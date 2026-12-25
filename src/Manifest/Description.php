<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/** A description for an event class or one of its properties, kept in its schema. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class Description
{
    public function __construct(public readonly string $text)
    {
    }
}
