<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Block\Padding;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\CompositeWidget;
use PhpTui\Tui\Extension\Core\Widget\Paragraph\Wrap;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Title;
use PhpTui\Tui\Widget\Borders;
use PhpTui\Tui\Widget\BorderType;
use PhpTui\Tui\Widget\HorizontalAlignment;
use PhpTui\Tui\Widget\Widget;

/**
 * The look of every screen. Only the 16 ANSI colours are used, so it follows the terminal theme.
 */
final class Theme
{
    public static function pane(string $title, Widget $widget): BlockWidget
    {
        return BlockWidget::default()
            ->borders(Borders::ALL)
            ->borderType(BorderType::Rounded)
            ->titles(Title::fromString($title))
            ->borderStyle(Style::default()->fg(AnsiColor::DarkGray))
            ->padding(Padding::horizontal(1))
            ->widget($widget);
    }

    /**
     * Draws $title at the right of $pane's top border, over its own title when the width is short, so a short status
     * (a code, a count) stays whole. Nothing is added when $title is empty.
     */
    public static function withRightTitle(Widget $pane, string $title): Widget
    {
        if ($title === '') {
            return $pane;
        }

        return CompositeWidget::fromWidgets($pane, BlockWidget::default()
            ->titles(Title::fromString(" {$title} ")->horizontalAlignment(HorizontalAlignment::Right))
            ->borderStyle(Style::default()->fg(AnsiColor::DarkGray)));
    }

    public static function highlight(): Style
    {
        return Style::default()->fg(AnsiColor::Black)->bg(AnsiColor::LightCyan)->addModifier(Modifier::BOLD);
    }

    /** The frame of what has the keys: the chosen card, or the side of the screen the user is in. */
    public static function focus(): Style
    {
        return Style::default()->fg(AnsiColor::LightCyan);
    }

    public static function muted(): Style
    {
        return Style::default()->fg(AnsiColor::DarkGray)->addModifier(Modifier::DIM);
    }

    public static function notice(): Style
    {
        return Style::default()->fg(AnsiColor::LightYellow)->addModifier(Modifier::BOLD);
    }

    public static function danger(): Style
    {
        return Style::default()->fg(AnsiColor::LightRed)->addModifier(Modifier::BOLD);
    }

    public static function accent(): Style
    {
        return Style::default()->fg(AnsiColor::Cyan);
    }

    public static function text(string $text, ?Style $style = null, Wrap $wrap = Wrap::Word): ParagraphWidget
    {
        $paragraph = ParagraphWidget::fromString($text)->wrap($wrap);

        return $style === null ? $paragraph : $paragraph->style($style);
    }

    /**
     * Draw a centered dialog over $main. The dialog fills its rectangle first, because the
     * screen underneath would otherwise show through.
     */
    public static function overlay(Widget $main, string $title, string $text): Widget
    {
        $dialog = BufferWidget::new(function (BufferContext $context) use ($title, $text): void {
            $width = min(76, max(34, $context->area->width - 4));
            $height = min(max(7, $context->area->height - 2), max(7, self::wrappedLines($text, $width - 4) + 4));
            $left = $context->area->left() + max(0, intdiv($context->area->width - $width, 2));
            $top = $context->area->top() + max(0, intdiv($context->area->height - $height, 2));
            $background = Style::default()->fg(AnsiColor::Gray)->bg(AnsiColor::Black);

            for ($row = 0; $row < $height; $row++) {
                $context->buffer->putString(Position::at($left, $top + $row), str_repeat(' ', $width), $background, $width);
            }

            $context->draw(self::pane($title, self::text($text, $background, Wrap::Character)), Area::fromScalars($left, $top, $width, $height));
        });

        return CompositeWidget::fromWidgets($main, $dialog);
    }

    public static function confirmButtons(int $selected, string $confirmLabel): string
    {
        return ($selected === 0 ? '[ Cancel ]' : '  Cancel  ').'   '.($selected === 1 ? "[ {$confirmLabel} ]" : "  {$confirmLabel}  ");
    }

    private static function wrappedLines(string $text, int $width): int
    {
        $lines = 0;
        foreach (explode("\n", $text) as $line) {
            $lines += max(1, (int) ceil(mb_strlen($line) / max(1, $width)));
        }

        return $lines;
    }
}
