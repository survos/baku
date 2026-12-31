<?php

declare(strict_types=1);

namespace Survos\Baku;

/** A failed Baku call, with Baku's error code (VALIDATION_ERROR, NO_REPLY, TIMEOUT …) and its fix hint. */
final class BakuError extends \RuntimeException
{
    public function __construct(
        public readonly string $command,
        public readonly string $bakuCode,
        string $message,
        public readonly ?string $fixHint = null,
        int $exit = 1,
    ) {
        parent::__construct("ba $command: $bakuCode: $message".($fixHint ? " ($fixHint)" : ''), $exit);
    }
}
