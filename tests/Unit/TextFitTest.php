<?php

declare(strict_types=1);

use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use TheVosCache\McpSuite\Tui\TextFit;

it('cuts text that is too long, counted in columns', function (string $text, int $width, string $shown) {
    expect(TextFit::cut($text, $width))->toBe($shown);
})->with([
    ['short', 5, 'short'],
    ['a longer text', 9, 'a longer…'],
    ['日本語テスト', 7, '日本語…'],
    ["with\r", 4, 'with'],
    ["two\nlines", 20, 'two lines'],
    ['abc', 1, '…'],
    ['abc', 0, ''],
]);

it('wraps on words, and only inside a word when it has to', function () {
    expect(TextFit::wrap('one two three', 8))->toBe(['one two', 'three'])
        ->and(TextFit::wrap('abcdefghij', 4))->toBe(['abcd', 'efgh', 'ij'])
        ->and(TextFit::wrap("a\n\nb", 10))->toBe(['a', '', 'b'])
        ->and(TextFit::wrap('', 10))->toBe(['']);
});

it('says with … that there is more than the number of lines', function () {
    expect(TextFit::wrap('one two three four', 8, 2))->toBe(['one two', 'three…'])
        ->and(TextFit::wrap('one two three', 8, 2))->toBe(['one two', 'three'])
        ->and(TextFit::wrap('abcdefghij', 4, 1))->toBe(['abc…']);
});

it('is never wider than the width', function () {
    $left = [Span::fromString('CHECK IN REQUEST'), Span::fromString(' · 日本語'), Span::fromString(' · project')];
    $right = [Span::fromString('in review, 0/1 approved'), Span::fromString(' 3h')];
    foreach (range(0, 70) as $width) {
        $line = TextFit::sides($left, $right, $width);
        expect(array_sum(array_map(fn (Span $span): int => mb_strwidth($span->content), $line->spans)))->toBeLessThanOrEqual($width);
    }
});

it('keeps the right side whole and cuts the last text at the left', function (int $width, string $shown) {
    $line = TextFit::sides([Span::fromString('> '), Span::fromString('a long name')], [Span::fromString('open')], $width);
    $text = implode('', array_map(fn (Span $span): string => $span->content, $line->spans));

    expect($line)->toBeInstanceOf(Line::class)->and($text)->toBe($shown)->and(mb_strwidth($text))->toBeLessThanOrEqual($width);
})->with([
    'room' => [20, '> a long name   open'],
    'just fits' => [18, '> a long name open'],
    'cut' => [12, '> a lo… open'],
    'hardly any room' => [7, '>  open'],
    'only the right side' => [4, 'open'],
    'not even that' => [3, 'op…'],
]);
