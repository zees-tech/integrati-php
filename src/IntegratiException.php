<?php

declare(strict_types=1);

namespace Blueraiz\Integrati;

/** Integrati (or the token endpoint) refused a request. Title, detail and errors come from the problem details response. */
final class IntegratiException extends \RuntimeException
{
    /** @param array<string, list<string>> $errors Validation errors by field, e.g. "data/lines/0/qty". */
    public function __construct(
        public readonly int $status,
        public readonly string $title,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
    ) {
        $message = "{$status} {$title}";
        if ($detail !== null && $detail !== '') {
            $message .= ": {$detail}";
        }
        if ($errors !== []) {
            $parts = [];
            foreach ($errors as $field => $messages) {
                $parts[] = $field . ': ' . implode(' ', (array) $messages);
            }
            $message .= ' (' . implode('; ', $parts) . ')';
        }
        parent::__construct($message, $status);
    }

    /** Worth retrying later (broker or dependency unavailable, rate limited, network). Everything else needs a change. */
    public function isTransient(): bool
    {
        return $this->status >= 500 || $this->status === 429 || $this->status === 408 || $this->status === 0;
    }
}
