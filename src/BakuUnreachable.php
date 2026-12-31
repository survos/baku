<?php

declare(strict_types=1);

namespace Survos\Baku;

/** The session has no socket to talk to (parked, stopped or never started). Nothing was sent, so `ba` can take over. */
final class BakuUnreachable extends \RuntimeException
{
    public function __construct(public readonly string $session, string $why)
    {
        parent::__construct("Baku session $session: $why");
    }
}
