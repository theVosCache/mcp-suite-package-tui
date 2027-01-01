<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;

/**
 * A row of labels with one chosen, such as a filter with how many there are of each: ` All 10 │ One 3 │ Two 7 `. When they
 * do not all fit it shows the part around the chosen one, with ‹ and › where there is more. A tab draws its bars
 * above its own content with stack(); which keys choose is up to the tab.
 */
final readonly class Bar
{
    private const string SEPARATOR = ' │ ';

    /** @var list<string> */
    public array $labels;

    /**
     * @param  list<string>  $labels
     */
    public function __construct(public string $title, array $labels, public int $chosen = 0)
    {
        $this->labels = array_map(fn (string $label): string => TextFit::cut($label, PHP_INT_MAX), $labels); // on one line
    }

    /**
     * The bars above the body: in a frame (three lines each) when there is room for it, else one line each.
     *
     * @param  int  $framesFrom  the height from which the bars get their frame: of the area they are drawn in, which for a tab of
     *                           TabbedViewer is 6 lines less than the window
     */
    public static function stack(Widget $body, int $framesFrom, self ...$bars): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($body, $framesFrom, $bars): void {
            $area = $context->area;
            $framed = $area->height >= $framesFrom;
            $each = $framed ? 3 : 1;
            $bars = array_slice($bars, 0, max(0, intdiv($area->height - 1, $each)));
            $top = $area->top() + count($bars) * $each;
            // The body first: php-tui gives the style of a paragraph to everything that is already drawn.
            $context->draw($body, Area::fromScalars($area->left(), $top, $area->width, max(0, $area->bottom() - $top)));
            foreach ($bars as $index => $bar) {
                $context->draw($bar->widget($framed), Area::fromScalars($area->left(), $area->top() + $index * $each, $area->width, $each));
            }
        });
    }

    public function widget(bool $framed = true): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($framed): void {
            $width = $context->area->width;
            if ($width < 5) {
                return; // not even room for a frame with something in it
            }
            if ($framed) {
                $context->draw(Theme::pane(TextFit::cut($this->title, $width - 2), ParagraphWidget::fromLines(Line::fromSpans(...$this->spans($width - 4)))));

                return;
            }
            // Without its title when that leaves too little for the labels.
            $title = Span::styled($width - mb_strwidth($this->title) < 15 ? ' ' : " {$this->title}: ", Theme::muted());
            // In a block: that draws its content apart, so the colours of what is already on the screen do not show in it.
            $context->draw(BlockWidget::default()->widget(ParagraphWidget::fromLines(Line::fromSpans($title, ...$this->spans($width - mb_strwidth($title->content) - 1)))));
        });
    }

    /**
     * @return list<Span>
     */
    private function spans(int $width): array
    {
        if ($this->labels === []) {
            return [];
        }
        $chosen = max(0, min($this->chosen, count($this->labels) - 1));
        [$first, $last] = $this->shown($chosen, $width);
        // The signs for more take their place at both ends, so the labels do not move when one of them goes.
        $isPart = $last - $first + 1 < count($this->labels);

        $spans = $isPart ? [Span::styled($first > 0 ? '‹ ' : '  ', Theme::muted())] : [];
        for ($index = $first; $index <= $last; $index++) {
            if ($index > $first) {
                $spans[] = Span::styled(self::SEPARATOR, Theme::muted());
            }
            $label = $first === $last ? TextFit::cut($this->labels[$index], $width - ($isPart ? 4 : 0)) : $this->labels[$index];
            $spans[] = Span::styled($label, $index === $chosen ? Theme::highlight() : Style::default());
        }
        if ($isPart && $last < count($this->labels) - 1) {
            $spans[] = Span::styled(' ›', Theme::muted());
        }

        return $spans;
    }

    /**
     * The first and the last label to show: all of them, or as many around the chosen one as fit.
     *
     * @return array{int, int}
     */
    private function shown(int $chosen, int $width): array
    {
        $widths = array_map(mb_strwidth(...), $this->labels);
        $separator = mb_strwidth(self::SEPARATOR);
        $count = count($widths);
        if (array_sum($widths) + ($count - 1) * $separator <= $width) {
            return [0, $count - 1];
        }

        $room = $width - 4 - $widths[$chosen];
        $first = $last = $chosen;
        do {
            $grew = false;
            if ($last < $count - 1 && $room >= $widths[$last + 1] + $separator) {
                $room -= $widths[++$last] + $separator;
                $grew = true;
            }
            if ($first > 0 && $room >= $widths[$first - 1] + $separator) {
                $room -= $widths[--$first] + $separator;
                $grew = true;
            }
        } while ($grew);

        return [$first, $last];
    }
}
