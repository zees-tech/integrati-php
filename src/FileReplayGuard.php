<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/**
 * Remembers used assertions as files in a directory, so every PHP process on this machine shares the record (each
 * request is its own process). When the API runs on several machines, use a shared ReplayGuard instead (e.g. Redis's
 * SET NX with an expiry).
 */
final class FileReplayGuard implements ReplayGuard
{
    public function __construct(private readonly string $directory)
    {
    }

    public function use(string $id, int $until): bool
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Can't create {$this->directory} to record used assertions.");
        }
        if (random_int(1, 50) === 1) {
            $this->sweep();
        }
        $file = $this->directory . '/' . hash('sha256', $id);
        // 'x' creates the file only if it doesn't exist yet, atomically: the first request wins.
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            if (is_file($file) && (int) file_get_contents($file) < time()) {
                // Left from an expired assertion with the same id; such an assertion is refused as expired anyway.
                @unlink($file);
                return $this->use($id, $until);
            }
            return false;
        }
        fwrite($handle, (string) $until);
        fclose($handle);
        return true;
    }

    private function sweep(): void
    {
        $now = time();
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if ((int) @file_get_contents($file) < $now) {
                @unlink($file);
            }
        }
    }
}
