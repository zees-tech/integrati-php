<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** A request that failed verification: not from Integrati, altered, or too old. */
final class VerificationException extends \RuntimeException
{
}
