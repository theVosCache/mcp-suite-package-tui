<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

/**
 * The outcome of a stage that did not fail but may not have gone all the way, such as a part that stays locked because
 * it asks for its own password: its light stays red, and the unlock goes on.
 */
final readonly class UnlockResult
{
    public function __construct(
        public string $detail,
        public StageLight $light = StageLight::Green,
    ) {}
}
