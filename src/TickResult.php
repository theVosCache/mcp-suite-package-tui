<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

enum TickResult
{
    case Idle;
    case Redraw;
    case Quit;
}
