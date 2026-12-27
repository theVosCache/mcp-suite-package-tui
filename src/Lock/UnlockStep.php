<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use Closure;

/**
 * One visible stage of an unlock, such as checking the password or loading what was locked.
 */
final readonly class UnlockStep
{
    /**
     * @param  string  $label  what the stage is called, the same as in Lockable::labels()
     * @param  Closure(): (string|UnlockResult)  $run  does the work and returns a short result for the stage ("3 items"); throws UnlockFailed when it fails
     */
    public function __construct(
        public string $label,
        public Closure $run,
    ) {}
}
