<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * A lock in front of a TabbedViewer: while it is locked the viewer shows the gate instead of its tabs, and the tabs
 * are built anew after every unlock, so nothing typed in a form survives a lock. A tool brings its own gate (mdvrc's
 * lock screen with a password or a security key).
 */
interface LockGate
{
    /** Whether there is anything to lock (no password set: nothing to lock). */
    public function isProtected(): bool;

    public function isLocked(): bool;

    /**
     * Lock now (wipe keys, forget what was unlocked). A gate may lock only part of what it protects and stay open
     * (isLocked() false afterwards); the viewer then keeps its tabs, built again without what was locked.
     */
    public function lock(): void;

    /** After a lock() that left the gate open: what was locked, shown after the reason ("The private notes were locked."). */
    public function partlyLocked(): string;

    /** Working on an unlock (a stage of a slow check); the viewer keeps showing the gate. */
    public function isBusy(): bool;

    /** Whether something is typed on the gate (then Esc clears it instead of quitting). */
    public function hasInput(): bool;

    /** Why it locked, shown on the gate ("Locked after 30 minutes without use."). */
    public function setReason(string $reason): void;

    public function build(): Widget;

    public function handle(object $event): TickResult;

    public function tick(): TickResult;

    public function hint(): string;
}
