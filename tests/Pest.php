<?php

declare(strict_types=1);

use PhpTui\Term\KeyCode;
use PhpTui\Tui\Display\Buffer;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

require_once __DIR__.'/Support/Wiped.php';

function renderBuffer(Widget $widget, int $width = 110, int $height = 30): Buffer
{
    return Render::buffer($widget, $width, $height);
}

function renderWidget(Widget $widget, int $width = 110, int $height = 30): string
{
    return Render::text($widget, $width, $height);
}

function pressKey(object $viewer, KeyCode $code, int $times = 1): void
{
    Keys::press($viewer, $code, $times);
}

function typeKeys(object $viewer, string $text): void
{
    Keys::type($viewer, $text);
}
