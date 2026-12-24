<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\ListTab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * @param  list<string>  $items
 */
function listTab(array $items, string $detail = ''): ListTab
{
    return new class($items, $detail) extends ListTab
    {
        /** @var list<string> */
        public array $log = [];

        public ?string $wrong = null;

        public bool $changed = false;

        public bool $fromEnd = false;

        public ?Widget $above = null;

        /** @param  list<string>  $items */
        public function __construct(public array $items, public string $detail) {}

        public function title(): string
        {
            return 'Things';
        }

        public function chosen(): int
        {
            return $this->selected;
        }

        protected function items(): array
        {
            return $this->items;
        }

        protected function detail(): string
        {
            return $this->detail !== '' ? $this->detail : "about {$this->items[$this->selected]}";
        }

        protected function listTitle(): string
        {
            return 'List';
        }

        protected function detailTitle(): string
        {
            return 'Detail';
        }

        protected function keys(): string
        {
            return 'a adds';
        }

        protected function refresh(): bool
        {
            return $this->changed;
        }

        protected function startsAtEnd(): bool
        {
            return $this->fromEnd;
        }

        protected function header(): ?Widget
        {
            return $this->above;
        }

        protected function marker(int $index): ?Span
        {
            return $index === 0 ? Span::fromString('●') : null;
        }

        protected function key(string $char): void
        {
            $this->log[] = $char;
            if ($char === 'a') {
                $this->openForm((new Form('Add'))->text('name', 'Name'), function (Form $form): ?string {
                    $this->log[] = 'add '.$form->value('name');

                    return $this->wrong;
                });
            }
            if ($char === 'd') {
                $this->ask('Remove', 'Sure?', 'Remove', function (): void {
                    $this->log[] = 'removed';
                });
            }
        }

        protected function codedKey(KeyCode $code): void
        {
            $this->log[] = $code->name;
        }
    };
}

it('shows the list and the chosen item', function () {
    $tab = listTab(['one', 'two']);
    pressKey($tab, KeyCode::Down, 5);
    $screen = renderWidget($tab->build(), 60, 10);

    expect($screen)->toContain('List')->toContain('● one')->toContain('> two')->toContain('Detail')->toContain('about two')
        ->and($tab->chosen())->toBe(1);

    pressKey($tab, KeyCode::Up, 9);
    expect($tab->chosen())->toBe(0);
});

it('keeps the chosen item in sight, and fills the pane', function () {
    $tab = listTab(array_map(fn (int $number): string => "item {$number}.", range(1, 30)));
    pressKey($tab, KeyCode::Down, 19);
    $screen = renderWidget($tab->build(), 60, 12);
    expect($screen)->toContain('> item 20.')->toContain('item 11.')->not->toContain('item 10.')->not->toContain('item 21.')->toContain('20/30');

    pressKey($tab, KeyCode::Up, 3);
    expect(renderWidget($tab->build(), 60, 12))->toContain('item 20.')->toContain('> item 17.');

    // Higher, and with fewer items: no empty lines while there are items above.
    expect(renderWidget($tab->build(), 60, 26))->toContain('  item 7.')->toContain('item 30.')->not->toContain('item 6.');
    $tab->items = array_slice($tab->items, 0, 12);
    expect(renderWidget($tab->build(), 60, 12))->toContain('item 3.')->toContain('> item 12.');
});

it('counts the lines of entries with more than one', function () {
    $tab = listTab(array_map(fn (int $number): string => "item {$number}.\nmore {$number}.", range(1, 10)));
    renderWidget($tab->build(), 60, 8);
    pressKey($tab, KeyCode::Down, 4);

    expect(renderWidget($tab->build(), 60, 8))->toContain('> item 5.')->toContain('more 5.')->toContain('item 3.')->not->toContain('item 2.');
});

it('says so when there is nothing', function () {
    expect(renderWidget(listTab([])->build(), 60, 10))->toContain('Nothing here yet.');
});

it('scrolls the detail, and goes along with its end', function () {
    $text = fn (int $lines): string => implode("\n", array_map(fn (int $number): string => "line {$number}.", range(1, $lines)));
    $tab = listTab(['one', 'two'], $text(50));
    $screen = fn (): string => renderWidget($tab->build(), 60, 12);
    expect($screen())->toContain('line 1.')->toContain('1-10/50');

    pressKey($tab, KeyCode::PageDown);
    expect($screen())->toContain('line 10.')->not->toContain('line 9.');

    pressKey($tab, KeyCode::End);
    expect($screen())->toContain('line 50.');
    $tab->detail = $text(60);
    expect($screen())->toContain('line 60.');

    pressKey($tab, KeyCode::PageUp);
    $tab->detail = $text(70);
    expect($screen())->not->toContain('line 70.');

    pressKey($tab, KeyCode::Down);
    expect($screen())->toContain('line 1.');
    $tab->fromEnd = true;
    pressKey($tab, KeyCode::Up);
    expect($screen())->toContain('line 70.');
});

it('wraps long lines of the detail', function () {
    expect(renderWidget(listTab(['one'], str_repeat('x', 40).'END')->build(), 60, 12))->toContain('END');
});

it('keeps a form open with what is wrong, until it is right or cancelled', function () {
    $tab = listTab(['one']);
    typeKeys($tab, 'a');
    $tab->wrong = 'That name is taken.';
    typeKeys($tab, 'x');
    pressKey($tab, KeyCode::Enter);
    expect($tab->isEditing())->toBeTrue()
        ->and(renderWidget($tab->build(), 80, 14))->toContain('That name is taken.');

    $tab->wrong = null;
    pressKey($tab, KeyCode::Enter);
    expect($tab->isEditing())->toBeFalse()
        ->and($tab->log)->toBe(['a', 'add x', 'add x']);

    typeKeys($tab, 'a');
    pressKey($tab, KeyCode::Esc);
    expect($tab->isEditing())->toBeFalse();
});

it('asks before it does something, and cancels unless the user chooses it', function () {
    $tab = listTab(['one']);
    typeKeys($tab, 'd');
    expect(renderWidget($tab->build(), 80, 20))->toContain('Sure?')->toContain('[ Cancel ]')
        ->and($tab->hint())->toContain('Enter confirms');
    pressKey($tab, KeyCode::Enter);
    typeKeys($tab, 'd');
    pressKey($tab, KeyCode::Right);
    pressKey($tab, KeyCode::Esc);
    expect($tab->log)->toBe(['d', 'd']);

    typeKeys($tab, 'd');
    pressKey($tab, KeyCode::Right);
    pressKey($tab, KeyCode::Enter);
    expect($tab->log)->toBe(['d', 'd', 'd', 'removed']);
});

it('passes other keys on, but no control characters', function () {
    $tab = listTab(['one']);
    pressKey($tab, KeyCode::Left);
    pressKey($tab, KeyCode::Enter);
    $tab->handle(CharKeyEvent::new('x', KeyModifiers::CONTROL));

    expect($tab->log)->toBe(['Left', 'Enter']);
});

it('draws a pane above it, and only when something changed', function () {
    $tab = listTab(['one']);
    $tab->above = Theme::pane('Top', Theme::text('above'));

    expect(renderWidget($tab->build(), 60, 12))->toContain('Top')->toContain('above')->toContain('> ● one')
        ->and($tab->tick())->toBe(TickResult::Idle);
    $tab->changed = true;
    expect($tab->tick())->toBe(TickResult::Redraw);
});

it('keeps the chosen item in sight when entries are wider than the pane', function (string $entry) {
    $tab = listTab(array_map(fn (int $number): string => "{$number}. {$entry}", range(1, 28)));
    foreach ([9, 10, 8] as $down) {
        pressKey($tab, KeyCode::Down, $down);
        $chosen = $tab->chosen() + 1;
        $screen = renderWidget($tab->build(), 80, 12);
        expect($screen)->toContain("> {$chosen}. ")->toContain("{$chosen}/28")->toContain('…');
    }
})->with(['long' => [str_repeat('long ', 20)], 'wide' => [str_repeat('漢字', 30)]]);

it('wraps whole words, by their width on the screen', function () {
    $text = "the quick brown fox jumps over the lazy dog and runs away\r\n".str_repeat('漢字', 100).'END';
    $tab = listTab(['one'], $text);
    $screen = renderWidget($tab->build(), 60, 12);
    expect($screen)->toContain('the quick brown fox jumps')->not->toContain("\r");
    preg_match_all('/│ ([a-z ]+?) +│$/m', $screen, $lines);
    expect(implode(' ', $lines[1]))->toBe('the quick brown fox jumps over the lazy dog and runs away');

    pressKey($tab, KeyCode::End);
    expect(renderWidget($tab->build(), 60, 8))->toContain('END');
});

it('takes keys that come in together, before a draw', function () {
    $tab = listTab(['one'], implode("\n", array_map(fn (int $number): string => "line {$number}.", range(1, 50))));
    renderWidget($tab->build(), 60, 12);
    pressKey($tab, KeyCode::End);
    pressKey($tab, KeyCode::PageUp);
    expect(renderWidget($tab->build(), 60, 12))->toContain('line 40.')->not->toContain('line 50.');

    pressKey($tab, KeyCode::End);
    pressKey($tab, KeyCode::PageDown);
    expect(renderWidget($tab->build(), 60, 12))->toContain('line 50.');
});

it('shows a long error of a form whole', function () {
    $tab = listTab(['one']);
    typeKeys($tab, 'a');
    $tab->wrong = str_repeat('It is not possible. ', 12).'THE END';
    pressKey($tab, KeyCode::Enter);

    expect(renderWidget($tab->build(), 80, 20))->toContain('THE END');
});
