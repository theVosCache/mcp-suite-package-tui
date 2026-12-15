<?php

declare(strict_types=1);

use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;

function mdText(array $lines): array
{
    return array_map(fn (Line $line): string => implode('', array_map(fn ($span): string => $span->content, $line->spans)), $lines);
}

function mdSpan(array $lines, string $content)
{
    foreach ($lines as $line) {
        foreach ($line->spans as $span) {
            if ($span->content === $content) {
                return $span;
            }
        }
    }

    return null;
}

it('drops the markers of headings and styles them', function () {
    $lines = (new MarkdownRenderer)->render("# Title\n\n## Part two\n\nText", 40);

    expect(mdText($lines))->toBe(['Title', '', 'Part two', '', 'Text']);
    expect(mdSpan($lines, 'Title')->style->addModifiers & Modifier::BOLD)->toBe(Modifier::BOLD)
        ->and(mdSpan($lines, 'Text')->style->addModifiers)->toBe(0);
});

it('styles bold, italic, strikethrough and inline code', function () {
    $lines = (new MarkdownRenderer)->render('a **bold** and *italic* and ~~gone~~ and `code`', 60);

    expect(mdText($lines))->toBe(['a bold and italic and gone and code'])
        ->and(mdSpan($lines, 'bold')->style->addModifiers & Modifier::BOLD)->toBe(Modifier::BOLD)
        ->and(mdSpan($lines, 'italic')->style->addModifiers & Modifier::ITALIC)->toBe(Modifier::ITALIC)
        ->and(mdSpan($lines, 'gone')->style->addModifiers & Modifier::CROSSEDOUT)->toBe(Modifier::CROSSEDOUT)
        ->and(mdSpan($lines, 'code')->style->fg)->not->toBeNull();
});

it('combines nested styles', function () {
    $lines = (new MarkdownRenderer)->render('**bold and *both***', 60);

    expect(mdSpan($lines, 'both')->style->addModifiers)->toBe(Modifier::BOLD | Modifier::ITALIC);
});

it('shows bullet, numbered and nested lists with hanging indents', function () {
    $lines = (new MarkdownRenderer)->render("- one\n- two\n  - inner\n\n3. three\n4. four", 30);

    expect(mdText($lines))->toBe(['• one', '• two', '  • inner', '', '3. three', '4. four']);
});

it('indents wrapped list items under the text', function () {
    $lines = (new MarkdownRenderer)->render('- alpha beta gamma delta', 14);

    expect(mdText($lines))->toBe(['• alpha beta', '  gamma delta']);
});

it('marks task list items', function () {
    $lines = (new MarkdownRenderer)->render("- [ ] open\n- [x] done", 30);

    expect(mdText($lines))->toBe(['• ☐ open', '• ☑ done']);
});

it('prefixes quotes and keeps code unflowed', function () {
    $lines = (new MarkdownRenderer)->render("> quoted text\n\n```php\n\$a  =  1;\n```", 30);

    expect(mdText($lines))->toBe(['│ quoted text', '', '  $a  =  1;']);
});

it('cuts long code lines instead of flowing them', function () {
    $lines = (new MarkdownRenderer)->render("```\n".str_repeat('x', 25)."\n```", 12);

    expect(mdText($lines))->toBe(['  '.str_repeat('x', 10), '  '.str_repeat('x', 10), '  '.str_repeat('x', 5)]);
});

it('shows link targets after the label, except for plain urls', function () {
    $lines = (new MarkdownRenderer)->render('[docs](https://example.com/docs) and <https://example.com>', 80);

    expect(mdText($lines))->toBe(['docs (https://example.com/docs) and https://example.com']);
});

it('writes images and html out as text', function () {
    $lines = (new MarkdownRenderer)->render("![logo](a.png)\n\n<div>hi</div>", 40);

    expect(mdText($lines))->toBe(['[image: logo]', '', '<div>hi</div>']);
});

it('draws a rule and a table', function () {
    $lines = (new MarkdownRenderer)->render("---\n\n| Name | Qty |\n|------|----:|\n| Nut | 3 |\n| Bolt | 12 |", 20);

    expect(mdText($lines))->toBe([
        str_repeat('─', 20),
        '',
        'Name │ Qty',
        '─────┼────',
        'Nut  │ 3  ',
        'Bolt │ 12 ',
    ]);
});

it('shrinks wide tables to the width', function () {
    $lines = (new MarkdownRenderer)->render("| Column one | Column two |\n|---|---|\n| aaaaaaaaaaaaaaaa | bbbbbbbbbbbbbbbb |", 20);

    foreach ($lines as $line) {
        expect(mb_strwidth(implode('', array_map(fn ($span): string => $span->content, $line->spans))))->toBeLessThanOrEqual(20);
    }
});

it('wraps text at word boundaries and cuts words that are longer than a line', function () {
    $renderer = new MarkdownRenderer;

    expect(mdText($renderer->render('one two three four', 9)))->toBe(['one two', 'three', 'four'])
        ->and(mdText($renderer->render('abcdefghijkl', 5)))->toBe(['abcde', 'fghij', 'kl']);
});

it('never makes a line wider than the width, also with wide characters', function () {
    $lines = (new MarkdownRenderer)->render('日本語のテキスト **と太字** and some longer english words here', 11);

    foreach ($lines as $line) {
        expect(mb_strwidth(implode('', array_map(fn ($span): string => $span->content, $line->spans))))->toBeLessThanOrEqual(11);
    }
});

it('keeps hard line breaks and turns soft breaks into spaces', function () {
    $lines = (new MarkdownRenderer)->render("one  \ntwo\nthree", 40);

    expect(mdText($lines))->toBe(['one', 'two three']);
});

it('removes control characters so a note cannot send escape sequences', function () {
    $renderer = new MarkdownRenderer;

    expect(mdText($renderer->render("safe\x1b[31m red\x07 text", 40)))->toBe(['safe[31m red text'])
        ->and(mdText($renderer->plain("a\x1b]0;title\x07b\tc", 40)))->toBe(['a]0;titleb    c']);
});

it('wraps plain text per line and keeps blank lines', function () {
    $lines = (new MarkdownRenderer)->plain("# not parsed\n\nsecond line is longer than ten", 10);

    expect(mdText($lines))->toBe(['# not', 'parsed', '', 'second', 'line is', 'longer', 'than ten']);
});

it('returns one empty line for an empty note', function () {
    expect(mdText((new MarkdownRenderer)->plain('', 10)))->toBe(['']);
    expect((new MarkdownRenderer)->render('', 10))->toBe([]);
});
