<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\MouseEventKind;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;

/**
 * A pane that shows already wrapped lines and scrolls through them. It draws itself, because only then it
 * knows how many lines fit, which it needs to keep the scroll position inside the text and to say how far
 * the text goes. The lines are made once per signature, so a redraw does not parse the text again.
 */
final class ScrollablePreview
{
    /** Lines moved per step of the mouse wheel. */
    private const WHEEL_LINES = 3;

    private int $scroll = 0;

    private int $height = 10;

    private int $total = 0;

    /** Where the pane was last drawn on the screen, so the mouse wheel only scrolls it when the pointer is over it. */
    private ?Area $area = null;

    private string $key = '';

    /** @var array{0: string, 1: list<Line>}|null */
    private ?array $cache = null;

    /**
     * @param  Closure(int $total, int $height, int $scroll): string  $title  the pane title, given how the text sits in the pane
     * @param  string  $key  what is shown; the scroll goes back to the top when it changes
     * @param  string  $signature  changes whenever the lines would
     * @param  Closure(int $width): list<Line>  $lines  makes the lines for a pane of that many columns
     * @param  bool  $focused  the keys go to this pane, and its frame shows it
     */
    public function widget(Closure $title, string $key, string $signature, Closure $lines, bool $focused = false): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($title, $key, $signature, $lines, $focused): void {
            $area = $context->area;
            $inner = Area::fromScalars($area->left() + 2, $area->top() + 1, max(1, $area->width - 4), max(1, $area->height - 2));

            if ($key !== $this->key) {
                $this->key = $key;
                // Unless it was just sent to the end.
                $this->scroll = $this->scroll === PHP_INT_MAX ? PHP_INT_MAX : 0;
            }

            $made = $this->lines($signature.'|'.$inner->width, fn (): array => $lines($inner->width));
            $this->area = $area;
            $this->height = $inner->height;
            $this->total = count($made);
            $this->scroll = max(0, min($this->scroll, count($made) - $inner->height));

            $pane = Theme::pane($title(count($made), $inner->height, $this->scroll), Theme::text(''));
            $context->draw($focused ? $pane->borderStyle(Theme::focus()) : $pane, $area);

            if ($area->width > 4 && $area->height > 2) {
                $context->draw(ParagraphWidget::fromLines(...array_slice($made, $this->scroll, $inner->height)), $inner);
            }
        });
    }

    /**
     * "1-20/58 ▼" when the text does not fit, nothing when it does.
     */
    public static function position(int $total, int $height, int $scroll): string
    {
        if ($total <= $height) {
            return '';
        }

        return ($scroll + 1).'-'.min($total, $scroll + $height).'/'.$total.($scroll + $height < $total ? ' ▼' : '');
    }

    public function scroll(int $lines): void
    {
        $this->scroll = max(0, min(min($this->scroll, $this->total) + $lines, $this->total - $this->height));
    }

    public function page(int $direction): void
    {
        // Right after bottom() the position is not known until the next draw: count from the last page.
        $from = min($this->scroll, max(0, $this->total - $this->height));
        $this->scroll = max(0, $from + $direction * max(1, $this->height - 1));
    }

    /**
     * Scrolls a few lines when the event is a mouse wheel step over the pane. Says whether it was one, so the
     * tab can leave other events to its own keys.
     */
    public function wheel(object $event): bool
    {
        if (! $event instanceof MouseEvent || $this->area === null) {
            return false;
        }

        $direction = match ($event->kind) {
            MouseEventKind::ScrollUp => -1,
            MouseEventKind::ScrollDown => 1,
            default => 0,
        };

        $area = $this->area;
        $over = $event->column >= $area->left() && $event->column < $area->right()
            && $event->row >= $area->top() && $event->row < $area->bottom();

        if ($direction === 0 || ! $over) {
            return false;
        }

        // Kept inside the text here as well: many wheel steps can arrive before the next draw clamps the position.
        $this->scroll = max(0, min(min($this->scroll, $this->total) + $direction * self::WHEEL_LINES, $this->total - $this->height));

        return true;
    }

    public function top(): void
    {
        $this->scroll = 0;
    }

    public function bottom(): void
    {
        $this->scroll = PHP_INT_MAX;
    }

    /**
     * @param  Closure(): list<Line>  $make
     * @return list<Line>
     */
    private function lines(string $signature, Closure $make): array
    {
        if ($this->cache === null || $this->cache[0] !== $signature) {
            $this->cache = [$signature, $make()];
        }

        return $this->cache[1];
    }
}
