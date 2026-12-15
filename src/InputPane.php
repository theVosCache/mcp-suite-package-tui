<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Widget\Widget;

/**
 * A pane around a long multi-line input. It draws itself, because it has to know how many rows fit to show the
 * part around the caret, and it says which rows are shown in its title.
 */
final class InputPane
{
    public static function multiline(string $title, TextInput $input, bool $focused): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($title, $input, $focused): void {
            $area = $context->area;
            $inner = Area::fromScalars($area->left() + 2, $area->top() + 1, max(1, $area->width - 4), max(1, $area->height - 2));
            $text = $input->styled($focused, $inner->width, $inner->height);
            [$first, $last, $total] = $input->window($inner->height);
            $range = $total > $inner->height ? ' · '.$first.'-'.$last.'/'.$total : '';

            $context->draw(Theme::pane($title.$range, Theme::text('')), $area);

            if ($area->width > 4 && $area->height > 2) {
                $context->draw(ParagraphWidget::fromText($text), $inner);
            }
        });
    }
}
