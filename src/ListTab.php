<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;

/**
 * A tab with a list on the left and the chosen item on the right, plus what most of these tabs need: a form (its error is
 * shown under it and the form stays open) and a question before anything that cannot be undone. The list scrolls with the
 * chosen item, the text of the item with PgUp, PgDn, Home, End and the mouse wheel; after End it goes along with text that
 * grows. Meant to be extended.
 */
abstract class ListTab implements Tab
{
    protected int $selected = 0;

    /** The first item that is drawn. */
    private int $first = 0;

    private ?ScrollablePreview $preview = null;

    /** The detail stays at its end while it grows. */
    private bool $atEnd = false;

    private ?string $shown = null;

    private ?Form $form = null;

    /** @var (Closure(Form): (string|null))|null */
    private ?Closure $onSubmit = null;

    private string $formError = '';

    /** @var array{title: string, text: string, label: string, action: Closure(): void}|null */
    private ?array $question = null;

    private int $answer = 0;

    /**
     * @return list<string> one entry per item; an entry may hold more lines ("\n")
     */
    abstract protected function items(): array;

    /** The chosen item, as text. Only asked when there is one. */
    abstract protected function detail(): string;

    abstract protected function listTitle(): string;

    abstract protected function detailTitle(): string;

    /** The keys of this tab, for the status line. */
    abstract protected function keys(): string;

    /** Picks up what changed; true when the screen must be drawn again. Called about every 10 ms. */
    abstract protected function refresh(): bool;

    /** What the list says when it is empty. */
    protected function empty(): string
    {
        return 'Nothing here yet.';
    }

    /** A sign in front of an entry that keeps its own colour, also when the entry is chosen. */
    protected function marker(int $index): ?Span
    {
        return null;
    }

    /** How much of the width the list takes, in percent; the chosen item gets the rest. */
    protected function listWidth(): int
    {
        return 45;
    }

    /**
     * What the detail is about: the scroll position goes back when it changes. A tool whose list changes while it is open
     * gives something of the item itself, such as its id. Also asked, as detailTitle() is, when the list is empty.
     */
    protected function detailKey(): string
    {
        return (string) $this->selected;
    }

    /** Whether the text of a newly chosen item is shown from its end, and goes along when it grows (as End does). */
    protected function startsAtEnd(): bool
    {
        return false;
    }

    /** A pane above the list, and how many lines it takes with its border. */
    protected function header(): ?Widget
    {
        return null;
    }

    protected function headerHeight(): int
    {
        return 3;
    }

    /** A key that is not for the list itself. */
    protected function key(string $char): void {}

    /** A coded key (such as Enter, Left and Right) that is not for the list itself. */
    protected function codedKey(KeyCode $code): void {}

    /**
     * @param  Closure(Form): (string|null)  $onSubmit  gives what is wrong; null closes the form
     */
    protected function openForm(Form $form, Closure $onSubmit): void
    {
        $this->form = $form;
        $this->onSubmit = $onSubmit;
        $this->formError = '';
    }

    /**
     * @param  Closure(): void  $action
     */
    protected function ask(string $title, string $text, string $label, Closure $action): void
    {
        $this->question = ['title' => $title, 'text' => $text, 'label' => $label, 'action' => $action];
        $this->answer = 0;
    }

    public function handle(object $event): void
    {
        if ($this->form !== null) {
            $this->handleForm($this->form, $event);
        } elseif ($this->question !== null) {
            $this->handleQuestion($this->question, $event);
        } elseif ($event instanceof MouseEvent) {
            $this->atEnd = ! $this->preview()->wheel($event) && $this->atEnd;
        } elseif ($event instanceof CodedKeyEvent) {
            match ($event->code) {
                KeyCode::Up => $this->selected = max(0, $this->selected - 1),
                KeyCode::Down => $this->selected = min(max(0, count($this->items()) - 1), $this->selected + 1),
                KeyCode::PageUp => $this->scrollDetail(fn (ScrollablePreview $preview) => $preview->page(-1)),
                KeyCode::PageDown => $this->scrollDetail(fn (ScrollablePreview $preview) => $preview->page(1)),
                KeyCode::Home => $this->scrollDetail(fn (ScrollablePreview $preview) => $preview->top()),
                KeyCode::End => $this->atEnd = true,
                default => $this->codedKey($event->code),
            };
        } elseif ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) === 0) {
            $this->key($event->char);
        }
    }

    public function build(): Widget
    {
        if ($this->form !== null) {
            return $this->formError === '' ? $this->form->build() : GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::min(6), Constraint::length(6))
                ->widgets($this->form->build(), Theme::pane('Not done', Theme::text($this->formError, Theme::danger())));
        }

        $items = $this->items();
        $this->selected = min($this->selected, max(0, count($items) - 1));
        $detail = $items === [] ? '' : $this->detail();
        if ($this->detailKey() !== $this->shown) {
            $this->shown = $this->detailKey();
            $this->atEnd = $this->startsAtEnd();
        }
        if ($this->atEnd) {
            $this->preview()->bottom();
        }

        $main = GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage($this->listWidth()), Constraint::percentage(100 - $this->listWidth()))
            ->widgets(
                $this->list($items),
                $this->preview()->widget(
                    fn (int $total, int $height, int $scroll): string => trim($this->detailTitle().'  '.ScrollablePreview::position($total, $height, $scroll)),
                    $this->detailKey(),
                    $detail,
                    fn (int $width): array => self::wrap($detail, $width),
                ),
            );
        $header = $this->header();
        if ($header !== null) {
            $main = GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::length($this->headerHeight()), Constraint::min(3))
                ->widgets($header, $main);
        }

        return $this->question === null
            ? $main
            : Theme::overlay($main, $this->question['title'], $this->question['text']."\n\n".Theme::confirmButtons($this->answer, $this->question['label']));
    }

    public function isEditing(): bool
    {
        return $this->form !== null || $this->question !== null;
    }

    public function hint(): string
    {
        return match (true) {
            $this->form !== null => $this->form->hint(),
            $this->question !== null => 'Left/Right choose, Enter confirms, Esc cancels.',
            default => $this->keys(),
        };
    }

    public function tick(): TickResult
    {
        return $this->refresh() ? TickResult::Redraw : TickResult::Idle;
    }

    /**
     * @param  Closure(ScrollablePreview): void  $scroll
     */
    private function scrollDetail(Closure $scroll): void
    {
        if ($this->atEnd) {
            $this->preview()->bottom();
        }
        $this->atEnd = false;
        $scroll($this->preview());
    }

    private function handleForm(Form $form, object $event): void
    {
        $result = $form->handle($event);
        if ($result === Form::CANCEL) {
            $this->form = null;
        } elseif ($result === Form::SUBMIT && $this->onSubmit !== null) {
            $wrong = ($this->onSubmit)($form);
            $this->formError = (string) $wrong;
            // The action may have opened another form.
            if ($wrong === null && $this->form === $form) {
                $this->form = null;
            }
        }
    }

    /**
     * @param  array{title: string, text: string, label: string, action: Closure(): void}  $question
     */
    private function handleQuestion(array $question, object $event): void
    {
        if (! $event instanceof CodedKeyEvent) {
            return;
        }
        if (in_array($event->code, [KeyCode::Left, KeyCode::Right], true)) {
            $this->answer = 1 - $this->answer;
        } elseif ($event->code === KeyCode::Esc) {
            $this->question = null;
        } elseif ($event->code === KeyCode::Enter) {
            $this->question = null;
            if ($this->answer === 1) {
                $question['action']();
            }
        }
    }

    /**
     * Draws itself: only then it knows how many lines fit, to keep the chosen item in sight.
     *
     * @param  list<string>  $items
     */
    private function list(array $items): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($items): void {
            $area = $context->area;
            $inner = Area::fromScalars($area->left() + 2, $area->top() + 1, max(1, $area->width - 4), max(1, $area->height - 2));
            // php-tui goes on with a line that is too long on the next row, so every line is cut to fit first.
            $heights = array_map(fn (string $item): int => substr_count($item, "\n") + 1, $items);

            $this->first = min($this->first, $this->selected);
            while ($this->first < $this->selected && array_sum(array_slice($heights, $this->first, $this->selected - $this->first + 1)) > $inner->height) {
                $this->first++;
            }
            // No empty lines at the end while there are items above.
            while ($this->first > 0 && array_sum(array_slice($heights, $this->first - 1)) <= $inner->height) {
                $this->first--;
            }

            $lines = [];
            for ($index = $this->first; $index < count($items) && count($lines) < $inner->height; $index++) {
                foreach (explode("\n", $items[$index]) as $row => $line) {
                    $lines[] = $this->line($line, $index, $row, $inner->width);
                }
            }
            $fits = array_sum($heights) <= $inner->height;
            $title = $this->listTitle().($fits ? '' : '  '.($this->selected + 1).'/'.count($items));

            $context->draw(Theme::pane($title, Theme::text('')), $area);
            if ($area->width > 4 && $area->height > 2) {
                $context->draw($items === [] ? Theme::text($this->empty(), Theme::muted()) : ParagraphWidget::fromLines(...array_slice($lines, 0, $inner->height)), $inner);
            }
        });
    }

    private function line(string $line, int $index, int $row, int $width): Line
    {
        $chosen = $index === $this->selected;
        $start = $chosen && $row === 0 ? '> ' : '  ';
        $marker = $this->marker($index);
        $style = $chosen ? Theme::highlight() : Style::default();
        $line = self::cut($line, $width - 2 - ($marker === null ? 0 : 2));
        if ($marker === null) {
            return Line::fromSpan(Span::styled($start.$line, $style));
        }

        return Line::fromSpans(Span::styled($start, $style), $row === 0 ? $marker : Span::fromString(' '), Span::fromString(' '), Span::styled($line, $style));
    }

    private static function cut(string $line, int $width): string
    {
        $line = str_replace("\r", '', $line);

        return $width < 2 || mb_strwidth($line) <= $width ? $line : rtrim(mb_strimwidth($line, 0, $width - 1)).'…';
    }

    /**
     * Whole words where that is possible, in columns: some characters take two.
     *
     * @return list<Line>
     */
    private static function wrap(string $text, int $width): array
    {
        $width = max(2, $width);
        $lines = [];
        foreach (explode("\n", str_replace("\r", '', $text)) as $line) {
            while (mb_strwidth($line) > $width) {
                $part = mb_strimwidth($line, 0, $width);
                $next = mb_substr($line, mb_strlen($part), 1);
                $space = mb_strrpos($part, ' ');
                // Not when that leaves only the indent.
                if ($next !== ' ' && $space !== false && trim(mb_substr($part, 0, $space)) !== '') {
                    $part = mb_substr($part, 0, $space);
                }
                $lines[] = Line::fromString(rtrim($part));
                $line = ltrim(mb_substr($line, mb_strlen($part)), ' ');
            }
            $lines[] = Line::fromString($line);
        }

        return $lines;
    }

    private function preview(): ScrollablePreview
    {
        return $this->preview ??= new ScrollablePreview;
    }
}
