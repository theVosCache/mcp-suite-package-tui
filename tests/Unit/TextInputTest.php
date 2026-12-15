<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use TheVosCache\McpSuite\Tui\TextInput;

function typeInto(TextInput $input, string $text): void
{
    foreach (mb_str_split($text) as $char) {
        $input->handle(CharKeyEvent::new($char));
    }
}

function pressOn(TextInput $input, KeyCode $code, int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        $input->handle(CodedKeyEvent::new($code));
    }
}

it('types, moves the cursor and edits in the middle of the text', function () {
    $input = new TextInput;
    typeInto($input, 'helo');
    pressOn($input, KeyCode::Left);
    typeInto($input, 'l');

    expect($input->value())->toBe('hello')->and($input->cursor())->toBe(4);

    pressOn($input, KeyCode::Backspace);
    pressOn($input, KeyCode::Delete);
    pressOn($input, KeyCode::Home);
    typeInto($input, '>');
    pressOn($input, KeyCode::End);
    typeInto($input, '<');

    expect($input->value())->toBe('>hel<');
});

it('handles multi-byte characters', function () {
    $input = new TextInput;
    typeInto($input, 'café ☕');
    pressOn($input, KeyCode::Backspace);

    expect($input->value())->toBe('café ')->and($input->cursor())->toBe(5);
});

it('shows a caret only while focused and masks secrets', function () {
    $plain = new TextInput('abc');
    $secret = new TextInput('hunter2', masked: true);

    expect($plain->render(true))->toBe('abc|')
        ->and($plain->render(false))->toBe('abc')
        ->and($secret->render(true))->toBe('•••••••|')
        ->and($secret->render(false))->not->toContain('hunter')
        ->and($secret->value())->toBe('hunter2');
});

it('respects the maximum length', function () {
    $input = new TextInput(maxLength: 5);
    typeInto($input, 'abcdefgh');

    expect($input->value())->toBe('abcde');
});

it('does not take control or alt key combinations as text', function () {
    $input = new TextInput;

    expect($input->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL)))->toBeFalse()
        ->and($input->handle(CharKeyEvent::new('x', KeyModifiers::ALT)))->toBeFalse()
        ->and($input->value())->toBe('');
});

it('keeps a single-line input on one line and passes Enter on', function () {
    $input = new TextInput;

    expect($input->handle(CodedKeyEvent::new(KeyCode::Enter)))->toBeFalse()
        ->and($input->handle(CodedKeyEvent::new(KeyCode::Up)))->toBeFalse();

    typeInto($input, "a\nb");

    expect($input->value())->toBe('ab');
});

it('supports newlines and vertical movement in a multi-line input', function () {
    $input = new TextInput(multiline: true);
    typeInto($input, 'first');
    pressOn($input, KeyCode::Enter);
    typeInto($input, 'second line');
    pressOn($input, KeyCode::Up);

    // The cursor was at column 11 of line two; line one only has 5 characters.
    typeInto($input, '!');

    expect($input->value())->toBe("first!\nsecond line");

    pressOn($input, KeyCode::Down);
    pressOn($input, KeyCode::Home);
    typeInto($input, '>');
    pressOn($input, KeyCode::Down, 5);
    pressOn($input, KeyCode::End);
    typeInto($input, '<');

    expect($input->value())->toBe("first!\n>second line<");
});

it('shows only the rows around the caret in a long multi-line input', function () {
    $input = new TextInput(implode("\n", range(1, 30)), multiline: true);

    $rendered = $input->viewport(true, 20, 5);

    expect(explode("\n", $rendered))->toHaveCount(5)
        ->and($rendered)->toContain('30|')
        ->and($rendered)->not->toContain("\n1\n")
        ->and($input->window(5))->toBe([26, 30, 30]);
});

it('shows a long text from its top when it is not focused or the cursor is at the start', function () {
    $input = new TextInput(implode("\n", range(1, 30)), multiline: true);

    expect($input->viewport(false, 20, 5))->toBe("1\n2\n3\n4\n5");

    $input->moveToStart();
    expect($input->viewport(true, 20, 5))->toBe("|1\n2\n3\n4\n5");
});

it('scrolls the viewport only as far as the caret needs', function () {
    $input = new TextInput(implode("\n", range(1, 30)), multiline: true);
    $input->moveToStart();
    $input->viewport(true, 20, 5);

    foreach (range(1, 6) as $ignored) {
        $input->handle(CodedKeyEvent::new(KeyCode::Down));
    }

    expect($input->viewport(true, 20, 5))->toBe("3\n4\n5\n6\n|7");

    $input->handle(CodedKeyEvent::new(KeyCode::Up));
    expect($input->viewport(true, 20, 5))->toBe("3\n4\n5\n|6\n7");
});

it('wraps long lines for the viewport and keeps the caret on screen', function () {
    $input = new TextInput(str_repeat('abcdefghij', 3)."\nsecond", multiline: true);

    $rendered = $input->viewport(true, 10, 3);

    expect($rendered)->toBe("abcdefghij\nabcdefghij\nsecond|")
        ->and($input->window(3))->toBe([2, 4, 4]);
});

it('moves a page at a time with PageUp and PageDown', function () {
    $input = new TextInput(implode("\n", range(1, 30)), multiline: true);
    $input->moveToStart();
    $input->viewport(true, 20, 6);

    $input->handle(CodedKeyEvent::new(KeyCode::PageDown));

    expect($input->viewport(true, 20, 6))->toContain('|6')
        ->and($input->handle(CodedKeyEvent::new(KeyCode::PageUp)))->toBeTrue()
        ->and($input->viewport(true, 20, 6))->toContain('|1');
});

it('wraps long lines at spaces instead of in the middle of a word', function () {
    $input = new TextInput('Keep decisions and conventions that contradict nothing', multiline: true);

    $rows = explode("\n", $input->viewport(false, 20, 10));

    expect($rows)->toBe(['Keep decisions and ', 'conventions that ', 'contradict nothing'])
        ->and(implode('', $rows))->toBe('Keep decisions and conventions that contradict nothing');

    // A word longer than the width is still cut.
    $long = new TextInput('abcdefghijklmnopqrstuvwxyz', multiline: true);
    expect(explode("\n", $long->viewport(false, 10, 10)))->toBe(['abcdefghij', 'klmnopqrst', 'uvwxyz']);
});

it('selects with shift and arrows and deletes or replaces the selection', function () {
    $input = new TextInput('hello world');
    pressOn($input, KeyCode::Home);
    $input->handle(CodedKeyEvent::new(KeyCode::Right, KeyModifiers::SHIFT));
    $input->handle(CodedKeyEvent::new(KeyCode::Right, KeyModifiers::SHIFT));

    expect($input->hasSelection())->toBeTrue()->and($input->selectedText())->toBe('he');

    pressOn($input, KeyCode::Backspace);
    expect($input->value())->toBe('llo world')->and($input->hasSelection())->toBeFalse();

    $input->selectAll();
    typeInto($input, 'x');
    expect($input->value())->toBe('x');
});

it('selects everything with Ctrl+A and clears with Ctrl+U', function () {
    $input = new TextInput('one', multiline: true);
    typeInto($input, "\ntwo");
    $input->handle(CharKeyEvent::new('a', KeyModifiers::CONTROL));
    expect($input->selectedText())->toBe("one\ntwo");

    pressOn($input, KeyCode::Delete);
    expect($input->value())->toBe('');

    typeInto($input, 'again');
    $input->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    expect($input->value())->toBe('')->and($input->cursor())->toBe(0);
});

it('selects across lines with shift and down, and collapses with a plain arrow', function () {
    $input = new TextInput("ab\ncd\nef", multiline: true);
    $input->moveToStart();
    $input->handle(CodedKeyEvent::new(KeyCode::Down, KeyModifiers::SHIFT));
    expect($input->selectedText())->toBe("ab\n");

    pressOn($input, KeyCode::Right);
    expect($input->hasSelection())->toBeFalse()->and($input->cursor())->toBe(3);
});

it('keeps the viewport text the same and highlights the selection', function () {
    $input = new TextInput('hello world');
    $input->handle(CodedKeyEvent::new(KeyCode::Left, KeyModifiers::SHIFT));
    $input->handle(CodedKeyEvent::new(KeyCode::Left, KeyModifiers::SHIFT));

    expect($input->viewport(true, 40, 3))->toBe('hello wor|ld');
    expect($input->styled(true, 40, 3)->height())->toBe(1);
});
