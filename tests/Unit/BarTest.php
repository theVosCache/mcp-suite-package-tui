<?php

declare(strict_types=1);

use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use TheVosCache\McpSuite\Tui\Bar;
use TheVosCache\McpSuite\Tui\Theme;

it('shows all labels with the chosen one highlighted', function () {
    $bar = new Bar('Kind', ['All 10', 'One 3', 'Two 7'], 1);
    $buffer = renderBuffer($bar->widget(), 40, 3);

    expect($buffer->toString())->toContain('╭Kind')->toContain('│ All 10 │ One 3 │ Two 7 ')
        ->and($buffer->get(Position::at(11, 1))->bg)->toBe(AnsiColor::LightCyan)
        ->and($buffer->get(Position::at(2, 1))->bg)->not->toBe(AnsiColor::LightCyan);
});

it('takes one line without its frame', function () {
    expect(renderWidget((new Bar('Kind', ['All', 'One'], 0))->widget(framed: false), 30, 1))->toStartWith(' Kind: All │ One ');
});

it('scrolls along with the chosen label when they do not all fit', function (int $chosen, string $shown) {
    $labels = array_map(fn (int $number): string => "label {$number}", range(1, 9));

    $line = explode("\n", renderWidget((new Bar('Kind', $labels, $chosen))->widget(), 40, 3))[1];

    expect(preg_replace('/^│\s*|\s*│$/u', '', $line))->toBe($shown);
})->with([
    'the first' => [0, 'label 1 │ label 2 │ label 3 ›'],
    'in the middle' => [4, '‹ label 4 │ label 5 │ label 6 ›'],
    'the last' => [8, '‹ label 7 │ label 8 │ label 9'],
]);

it('never draws outside its width, whatever is chosen', function (int $width) {
    $labels = ['All items (1000)', 'a', 'a rather long label (12)', '日本語 (3)', 'b (1)'];
    foreach (array_keys($labels) as $chosen) {
        foreach ([true, false] as $framed) {
            $lines = explode("\n", renderWidget((new Bar('Kind', $labels, $chosen))->widget($framed), $width, 3));
            expect($lines[$framed ? 1 : 0])->toContain(mb_substr($labels[$chosen], 0, 1))
                // A label that is too long would go on at the next line.
                ->and($framed ? $lines[2] : trim($lines[1]))->toBe($framed ? '╰'.str_repeat('─', $width - 2).'╯' : '');
        }
    }
})->with([12, 20, 30, 45, 60]);

it('keeps the chosen label in a narrow window without a frame', function (int $width) {
    expect(renderWidget((new Bar('Types', ['All 10', 'PR 3', 'TASK 4'], 1))->widget(framed: false), $width, 2))->toContain('PR 3');
})->with([10, 11, 16]);

it('cuts a title that is too long, also in wide characters', function () {
    $lines = explode("\n", renderWidget((new Bar('日本語の長いタイトルです', ['All']))->widget(), 12, 3));

    expect($lines[0])->toEndWith('╮')->toContain('…');
});

it('keeps its own colours above a coloured body', function () {
    $buffer = renderBuffer(Bar::stack(Theme::text('x', Theme::danger()), 5, new Bar('Kind', ['All'])), 20, 6);

    expect($buffer->get(Position::at(0, 0))->fg)->toBe(AnsiColor::DarkGray)->and($buffer->get(Position::at(2, 1))->bg)->toBe(AnsiColor::LightCyan);

    $line = renderBuffer(Bar::stack(Theme::text('x', Theme::danger()), 50, new Bar('Kind', ['All', 'One'])), 20, 6);
    expect(substr_count(explode("\n", $line->toString())[0], 'One'))->toBe(1)->and($line->get(Position::at(13, 0))->fg)->not->toBe(AnsiColor::LightRed);
});

it('keeps a label on one line', function () {
    expect(renderWidget((new Bar('Kind', ["a\nb", 'two']))->widget(), 20, 3))->toContain('│ a b │ two');
});

it('is empty without labels and survives a choice that is gone', function () {
    expect(renderWidget((new Bar('Kind', []))->widget(), 20, 3))->toContain('╭Kind')
        ->and(renderWidget((new Bar('Kind', ['One'], 7))->widget(), 20, 3))->toContain('One');
});

it('draws in the smallest window without an error', function (int $width, int $height) {
    renderWidget(Bar::stack(Theme::text('x'), 6, new Bar('Kind', ['One', 'Two'], 1)), $width, $height);
})->with([[1, 1], [2, 10], [4, 3], [8, 7]])->throwsNoExceptions();

it('stacks bars above the body, with a frame only when there is room', function () {
    $stack = Bar::stack(Theme::pane('Body', Theme::text('Text')), 20, new Bar('First', ['A']), new Bar('Second', ['B']));
    $high = explode("\n", renderWidget($stack, 40, 20));
    $low = explode("\n", renderWidget($stack, 40, 19));

    expect($high[0])->toContain('╭First')->and($high[3])->toContain('╭Second')->and($high[6])->toContain('╭Body')->and($high[19])->toContain('╰')
        ->and($low[0])->toContain('First: A')->and($low[1])->toContain('Second: B')->and($low[2])->toContain('╭Body')->and($low[18])->toContain('╰');
});

it('leaves room for the body in a very low window', function () {
    $stack = Bar::stack(Theme::text('Text'), 20, new Bar('First', ['A']), new Bar('Second', ['B']));

    expect(renderWidget($stack, 40, 2))->toContain('First: A')->toContain('Text')->not->toContain('Second');
});
