<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** Remembers the gateway assertions already accepted, until they expire, so each is accepted once. */
interface ReplayGuard
{
    /**
     * True the first time $id is seen; false when it was already used.
     *
     * @param int $until When the assertion stops being valid (seconds since the epoch): it needn't be remembered after.
     */
    public function use(string $id, int $until): bool;
}
