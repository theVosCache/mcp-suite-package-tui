<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Tui\Widget\Widget;

/**
 * One tab of a TabbedViewer. Tabs keep their own state and render it as a pure widget tree.
 */
interface Tab
{
    public function title(): string;

    public function build(): Widget;

    /**
     * Handle a key. Tab and Shift+Tab switch tabs and are not passed here, unless isEditing().
     */
    public function handle(object $event): void;

    /**
     * True while a form or dialog is open. Then Esc and Tab belong to the tab, and the viewer
     * does not quit or switch tabs.
     */
    public function isEditing(): bool;

    /**
     * Keys that work right now, shown in the status line.
     */
    public function hint(): string;

    /**
     * Called about every 10ms, to pick up data that changed behind the tab's back.
     */
    public function tick(): TickResult;
}
