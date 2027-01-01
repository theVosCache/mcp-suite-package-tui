<?php

declare(strict_types=1);

use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\CardList;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\TextFit;

function cards(CardList $list, int $count, int $chosen, int $height = 4): Widget
{
    return $list->widget(
        'Things',
        $count === 0 ? [] : array_fill(0, $count, $height),
        $chosen,
        fn (int $index, int $width, int $height, bool $chosen): Widget => CardList::card("card {$index}", [Line::fromString("text {$index}")], $width, $chosen),
        fn (int $index, int $width, bool $chosen): Line => TextFit::sides([Span::fromString(($chosen ? '> ' : '  ')."row {$index}")], [], $width),
    );
}

it('draws cards under each other and marks the chosen one', function () {
    $buffer = renderBuffer(cards(new CardList, 2, 1), 40, 12);
    $lines = explode("\n", $buffer->toString());

    expect($lines[0])->toStartWith(' Things ')
        ->and($lines[1])->toStartWith('╭card 0')
        ->and($lines[5])->toStartWith('╭> card 1')
        ->and($lines[6])->toContain('text 1')
        ->and($buffer->get(Position::at(0, 5))->fg)->toBe(AnsiColor::LightCyan)
        ->and($buffer->get(Position::at(0, 1))->fg)->toBe(AnsiColor::DarkGray);
});

it('scrolls so that the chosen card is on screen, and says where it is', function () {
    $list = new CardList;
    $show = fn (int $chosen): string => renderWidget(cards($list, 10, $chosen), 40, 13);

    expect($show(0))->toContain('Things  1/10')->toContain('card 2')->not->toContain('card 3');
    expect($show(4))->toContain('5/10')->toContain('card 2')->toContain('> card 4')->not->toContain('card 1');
    // Back up: it only scrolls when it has to.
    expect($show(3))->toContain('card 2')->toContain('> card 3')->toContain('card 4');
    expect($show(9))->toContain('card 7')->toContain('> card 9');
});

it('fills the screen again when there are fewer cards', function () {
    $list = new CardList;
    renderWidget(cards($list, 10, 9), 40, 13);

    expect(renderWidget(cards($list, 3, 2), 40, 13))->toContain('card 0')->toContain('> card 2')->not->toContain('/3');
});

it('takes cards of different heights', function () {
    $list = new CardList;
    $widget = fn (int $chosen): Widget => $list->widget('Things', [3, 6, 3, 3], $chosen,
        fn (int $index, int $width, int $height, bool $chosen): Widget => CardList::card("card {$index}", [Line::fromString("high {$height}")], $width, $chosen),
        fn (int $index, int $width, bool $chosen): Line => Line::fromString("row {$index}"));

    expect(renderWidget($widget(0), 40, 10))->toContain('card 1')->toContain('high 6')->not->toContain('card 2')
        ->and(renderWidget($widget(2), 40, 10))->toContain('card 1')->toContain('> card 2')->not->toContain('card 0');
});

it('shows a line for each item when two cards do not fit, and scrolls those too', function () {
    $list = new CardList;

    expect(renderWidget(cards($list, 10, 0), 40, 8))->toContain('╭Things  1/10')->toContain('> row 0')->toContain('row 5')->not->toContain('row 6')->not->toContain('card')
        ->and(renderWidget(cards($list, 10, 8), 40, 8))->toContain('> row 8')->not->toContain('row 2')
        ->and(renderWidget(cards(new CardList(50), 2, 0), 40, 20))->toContain('> row 0')->not->toContain('card');
});

it('shows that the keys go somewhere else, and still which one is chosen', function () {
    $widget = fn (bool $focused, int $height): Widget => (new CardList)->widget('Things', [4, 4], 0,
        fn (int $index, int $width, int $height, bool $chosen): Widget => CardList::card("card {$index}", [], $width, $chosen, $focused),
        fn (int $index, int $width, bool $chosen): Line => Line::fromString("row {$index}"), focused: $focused);

    foreach ([12, 6] as $height) {
        $frame = Position::at(0, $height === 12 ? 1 : 0);
        expect(renderBuffer($widget(true, $height), 40, $height)->get($frame)->fg)->toBe(AnsiColor::LightCyan)
            ->and(renderBuffer($widget(false, $height), 40, $height)->get($frame)->fg)->toBe(AnsiColor::DarkGray);
    }
    expect(renderWidget($widget(false, 12), 40, 12))->toContain('> card 0');
});

it('keeps the position when the title is too long', function (int $height) {
    $list = (new CardList)->widget('A rather long title for a small pane', array_fill(0, 40, 4), 11,
        fn (int $index, int $width, int $height, bool $chosen): Widget => CardList::card("card {$index}", [], $width, $chosen),
        fn (int $index, int $width, bool $chosen): Line => Line::fromString("row {$index}"));

    expect(explode("\n", renderWidget($list, 30, $height))[0])->toContain('…  12/40');
})->with(['cards' => 12, 'lines' => 6]);

it('says so when there is nothing', function () {
    expect(renderWidget(cards(new CardList, 0, 0), 40, 10))->toContain('Things')->toContain('Nothing here yet.');
});

it('draws in the smallest window without an error', function (int $width, int $height) {
    renderWidget(cards(new CardList, 5, 3), $width, $height);
})->with([[1, 1], [5, 2], [30, 3], [2, 30]])->throwsNoExceptions();

it('shows with its frame that a preview has the keys', function () {
    $widget = fn (bool $focused): Widget => (new ScrollablePreview)->widget(fn (): string => 'Text', 'a', 'a', fn (): array => [Line::fromString('x')], $focused);

    expect(renderBuffer($widget(true), 20, 5)->get(Position::at(0, 0))->fg)->toBe(AnsiColor::LightCyan)
        ->and(renderBuffer($widget(false), 20, 5)->get(Position::at(0, 0))->fg)->toBe(AnsiColor::DarkGray);
});
