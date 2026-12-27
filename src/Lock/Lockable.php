<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use Closure;

/**
 * Something a LockScreen guards. The app brings it, with its own way to check a password or a security key; the lock
 * screen only draws, asks and runs the stages.
 */
interface Lockable
{
    /** What is locked, as the lock screen says it ("Project Demo" is shown as "Project Demo is locked"). */
    public function name(): string;

    /**
     * The line under the name while there is no other reason (LockGate::setReason()): how to open it, or why something
     * outside this screen locked it.
     */
    public function reason(): string;

    /** Whether there is anything to lock: a password exists. Without one the screen never locks. */
    public function isProtected(): bool;

    public function isLocked(): bool;

    /** Wipe whatever the unlock gave and refuse until unlocked again. */
    public function lock(): void;

    /** After a lock() that left it open: what was locked. Empty when it always locks as a whole. */
    public function partlyLocked(): string;

    /** Called on every tick while the lock screen is up and no stage runs. True when the screen has to be drawn again. */
    public function refresh(): bool;

    public function policy(): UnlockPolicy;

    /**
     * Whether the lock screen asks for the security key's PIN before this attempt: the attempt uses a key that wants
     * its PIN, and the app can hand the PIN to the key. Otherwise the app has it asked on the normal terminal.
     */
    public function asksForPin(#[\SensitiveParameter] ?string $typed, bool $hardware): bool;

    /**
     * The names of the stages, known before anything is typed.
     *
     * @return list<string>
     */
    public function labels(): array;

    /**
     * The stages of one unlock attempt. Keep $typed and $pin only inside the plan, so they are gone with it.
     *
     * @param  string|null  $typed  the password or recovery key; null when only the security key is used
     * @param  bool  $hardware  the user chose the security key on its own
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal, after printing a notice
     * @param  string|null  $pin  the security key's PIN, when asksForPin() said to ask for it here
     */
    public function plan(#[\SensitiveParameter] ?string $typed, bool $hardware, Closure $suspend, #[\SensitiveParameter] ?string $pin = null): UnlockPlan;
}
