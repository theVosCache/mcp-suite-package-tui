<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Testing;

use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Display\Buffer;
use PhpTui\Tui\Extension\Core\CoreExtension;
use PhpTui\Tui\Widget\Widget;
use PhpTui\Tui\Widget\WidgetRenderer\AggregateWidgetRenderer;
use PhpTui\Tui\Widget\WidgetRenderer\NullWidgetRenderer;

/**
 * Renders a widget into a buffer of a fixed size, for tests to assert on what the screen shows.
 */
final class Render
{
    public static function buffer(Widget $widget, int $width = 110, int $height = 30): Buffer
    {
        $area = Area::fromScalars(0, 0, $width, $height);
        $buffer = Buffer::empty($area);
        (new AggregateWidgetRenderer((new CoreExtension)->widgetRenderers()))->render(new NullWidgetRenderer, $widget, $buffer, $area);

        return $buffer;
    }

    public static function text(Widget $widget, int $width = 110, int $height = 30): string
    {
        return self::buffer($widget, $width, $height)->toString();
    }
}
