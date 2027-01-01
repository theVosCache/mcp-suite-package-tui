<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Title;
use PhpTui\Tui\Widget\Widget;

/**
 * Cards under each other with one chosen, scrolled so far that it is on screen. Where two cards do not fit it shows a
 * line for each item instead (cards of different heights: two of the lowest). Keep the object for as long as the list is there: it remembers where it was scrolled to.
 */
final class CardList
{
    /** The first item on screen. */
    private int $first = 0;

    /**
     * @param  int  $minWidth  how wide a card must be; with less there is a line for each item
     */
    public function __construct(private readonly int $minWidth = 30) {}

    /**
     * @param  list<int>  $heights  of each card, with its frame
     * @param  Closure(int $index, int $width, int $height, bool $chosen): Widget  $card  see card()
     * @param  Closure(int $index, int $width, bool $chosen): Line  $row  the item on one line, which must fit (see TextFit)
     * @param  string  $empty  what it says without items
     * @param  bool  $focused  the keys go to this list; give it to card() as well
     */
    public function widget(string $title, array $heights, int $chosen, Closure $card, Closure $row, string $empty = 'Nothing here yet.', bool $focused = true): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($title, $heights, $chosen, $card, $row, $empty, $focused): void {
            $area = $context->area;
            if ($area->width < 5 || $area->height < 3) {
                return; // not even room for a frame with something in it
            }
            if ($heights === []) {
                $this->first = 0;
                $context->draw(Theme::pane(TextFit::cut($title, $area->width - 2), Theme::text($empty, Theme::muted())));

                return;
            }

            $count = count($heights);
            $chosen = max(0, min($chosen, $count - 1));
            // Above cards the title is a line of its own; lines have a frame around them.
            $asCards = $area->width >= $this->minWidth && $area->height - 1 >= 2 * min($heights);
            $room = max(1, $area->height - ($asCards ? 1 : 2));
            $heights = $asCards ? array_map(fn (int $height): int => min($height, $room), $heights) : array_fill(0, $count, 1);
            $this->scrollTo($chosen, $heights, $room);
            $position = array_sum($heights) > $room ? '  '.($chosen + 1).'/'.$count : '';
            $title = TextFit::cut(TextFit::cut($title, $area->width - 2 - mb_strwidth($position)).$position, $area->width - 2);

            if (! $asCards) {
                $lines = [];
                for ($index = $this->first; $index < min($count, $this->first + $room); $index++) {
                    $lines[] = $row($index, max(1, $area->width - 4), $index === $chosen);
                }
                $pane = Theme::pane($title, ParagraphWidget::fromLines(...$lines));
                $context->draw($focused ? $pane->borderStyle(Theme::focus()) : $pane);

                return;
            }

            $context->draw(
                ParagraphWidget::fromLines(Line::fromSpan(Span::styled($title, Theme::muted()))),
                Area::fromScalars($area->left() + 1, $area->top(), $area->width - 1, 1),
            );
            $top = $area->top() + 1;
            for ($index = $this->first; $index < $count && $top + $heights[$index] <= $area->bottom(); $index++) {
                $context->draw($card($index, $area->width, $heights[$index], $index === $chosen), Area::fromScalars($area->left(), $top, $area->width, $heights[$index]));
                $top += $heights[$index];
            }
        });
    }

    /**
     * A card with its title in the frame. The chosen one has a > there, and a coloured frame while the keys go to the list.
     *
     * @param  list<Line>  $lines  each at most $width - 4 columns (see TextFit)
     */
    public static function card(string $title, array $lines, int $width, bool $chosen, bool $focused = true): BlockWidget
    {
        $style = ($chosen && $focused ? Theme::focus() : Style::default())->addModifier(Modifier::BOLD);
        $pane = Theme::pane('', ParagraphWidget::fromLines(...$lines));
        $pane->titles = [Title::fromLine(Line::fromSpan(Span::styled(TextFit::cut(($chosen ? '> ' : '').$title, $width - 2), $style)))];

        return $chosen && $focused ? $pane->borderStyle(Theme::focus()) : $pane;
    }

    /**
     * @param  non-empty-list<int>  $heights
     */
    private function scrollTo(int $chosen, array $heights, int $room): void
    {
        $this->first = min($this->first, $chosen);
        while ($this->first < $chosen && array_sum(array_slice($heights, $this->first, $chosen - $this->first + 1)) > $room) {
            $this->first++;
        }
        // No empty lines at the end while there are items above.
        while ($this->first > 0 && array_sum(array_slice($heights, $this->first - 1)) <= $room) {
            $this->first--;
        }
    }
}
