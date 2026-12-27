<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use Closure;

/**
 * The stages of one unlock attempt. After the last one the lock screen calls finish(). When a stage
 * or finish() itself fails, or the attempt is given up, it calls abort().
 */
final readonly class UnlockPlan
{
    /**
     * @param  list<UnlockStep>  $steps
     * @param  Closure(): void  $finish  hands over what was opened
     * @param  Closure(): void  $abort  wipes what an earlier stage opened
     * @param  bool  $needsTouch  a security key has to be touched during the first stage
     */
    public function __construct(
        public array $steps,
        private Closure $finish,
        private Closure $abort,
        public bool $needsTouch = false,
    ) {}

    public function finish(): void
    {
        ($this->finish)();
    }

    public function abort(): void
    {
        ($this->abort)();
    }
}
