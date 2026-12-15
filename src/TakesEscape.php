<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

/**
 * A tab that uses Esc for its own "back" while it is not editing (Tab and Shift+Tab still switch tabs then).
 */
interface TakesEscape
{
    /**
     * True while Esc belongs to the tab instead of locking or quitting the viewer.
     */
    public function takesEscape(): bool;
}
