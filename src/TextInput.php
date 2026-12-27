<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Text;

/**
 * An editable text buffer with a cursor, for single-line fields and multi-line bodies.
 * Laravel Prompts cannot run inside a fullscreen TUI, so inputs are handled here, one key at a time.
 */
final class TextInput
{
    private string $value = '';

    private int $cursor = 0;

    /** The first visual row shown by viewport(). It follows the caret and is kept between draws. */
    private int $top = 0;

    private int $total = 1;

    /** Where a selection started; the selection runs between this and the cursor. Null when nothing is selected. */
    private ?int $anchor = null;

    private const SEL_ON = "\u{E001}";

    private const SEL_OFF = "\u{E002}";

    private int $pageSize = 10;

    public function __construct(
        string $value = '',
        private readonly bool $multiline = false,
        private readonly bool $masked = false,
        private readonly ?int $maxLength = null,
    ) {
        $this->setValue($value);
    }

    public function value(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = $this->maxLength === null ? $value : mb_substr($value, 0, $this->maxLength);
        $this->cursor = mb_strlen($this->value);
        $this->anchor = null;
        $this->top = 0;
    }

    public function moveToStart(): void
    {
        $this->cursor = 0;
        $this->anchor = null;
        $this->top = 0;
    }

    public function selectAll(): void
    {
        $this->anchor = 0;
        $this->cursor = mb_strlen($this->value);
    }

    /** Remove all the text. */
    public function clear(): void
    {
        $this->value = '';
        $this->cursor = 0;
        $this->anchor = null;
        $this->top = 0;
    }

    /**
     * Remove all the text and overwrite it in memory, for a password or PIN. The best PHP can do: text that something
     * else still holds is not overwritten.
     */
    public function wipe(): void
    {
        $value = $this->value;
        $this->clear();
        if ($value !== '') {
            sodium_memzero($value);
        }
    }

    public function hasSelection(): bool
    {
        return $this->anchor !== null && $this->anchor !== $this->cursor;
    }

    public function selectedText(): string
    {
        [$from, $to] = $this->selection();

        return mb_substr($this->value, $from, $to - $from);
    }

    public function cursor(): int
    {
        return $this->cursor;
    }

    /**
     * @return bool whether the event was used by the input
     */
    public function handle(object $event): bool
    {
        if ($event instanceof CharKeyEvent) {
            if (($event->modifiers & KeyModifiers::ALT) !== 0) {
                return false;
            }

            if (($event->modifiers & KeyModifiers::CONTROL) !== 0) {
                // Ctrl+A selects everything, Ctrl+U clears the whole text.
                return match (strtolower($event->char)) {
                    'a' => $this->selectAllKey(),
                    'u' => $this->clearKey(),
                    default => false,
                };
            }

            $this->insert($event->char);

            return true;
        }

        if (! $event instanceof CodedKeyEvent) {
            return false;
        }

        $extend = ($event->modifiers & KeyModifiers::SHIFT) !== 0;

        return match ($event->code) {
            KeyCode::Backspace => $this->backspace(),
            KeyCode::Delete => $this->deleteForward(),
            KeyCode::Left => $this->hasSelection() && ! $extend ? $this->collapse(false) : $this->moveTo($this->cursor - 1, $extend),
            KeyCode::Right => $this->hasSelection() && ! $extend ? $this->collapse(true) : $this->moveTo($this->cursor + 1, $extend),
            KeyCode::Home => $this->moveTo($this->lineStart($this->cursor), $extend),
            KeyCode::End => $this->moveTo($this->lineEnd($this->cursor), $extend),
            KeyCode::Up => $this->multiline && $this->moveVertically(-1, $extend),
            KeyCode::Down => $this->multiline && $this->moveVertically(1, $extend),
            KeyCode::PageUp => $this->multiline && $this->moveVertically(-$this->pageSize, $extend),
            KeyCode::PageDown => $this->multiline && $this->moveVertically($this->pageSize, $extend),
            KeyCode::Enter => $this->multiline && $this->insertNewline(),
            default => false,
        };
    }

    private function selectAllKey(): bool
    {
        $this->selectAll();

        return true;
    }

    private function clearKey(): bool
    {
        $this->clear();

        return true;
    }

    /**
     * @return array{0: int, 1: int} the selected range, from and to
     */
    private function selection(): array
    {
        if ($this->anchor === null) {
            return [$this->cursor, $this->cursor];
        }

        return [min($this->anchor, $this->cursor), max($this->anchor, $this->cursor)];
    }

    /** Remove the selected text, if any, and put the cursor where it was. */
    private function deleteSelection(): bool
    {
        if (! $this->hasSelection()) {
            $this->anchor = null;

            return false;
        }

        [$from, $to] = $this->selection();
        $this->value = mb_substr($this->value, 0, $from).mb_substr($this->value, $to);
        $this->cursor = $from;
        $this->anchor = null;

        return true;
    }

    private function collapse(bool $toEnd): bool
    {
        [$from, $to] = $this->selection();
        $this->cursor = $toEnd ? $to : $from;
        $this->anchor = null;

        return true;
    }

    /**
     * The text to show, with a caret at the cursor when focused.
     */
    public function render(bool $focused): string
    {
        $shown = $this->masked ? (string) preg_replace('/[^\n]/u', '•', $this->value) : $this->value;

        return $focused
            ? mb_substr($shown, 0, $this->cursor).'|'.mb_substr($shown, $this->cursor)
            : $shown;
    }

    /**
     * The part of a long multi-line text that fits in $width columns and $height rows, already wrapped. Lines
     * are cut at the width, like the caret sees them. The part follows the caret when focused, and stays
     * where it was when not focused, so a long note is shown from its top.
     */
    public function viewport(bool $focused, int $width, int $height): string
    {
        return $this->plain(implode("\n", $this->layout($focused, $width, $height)));
    }

    /**
     * The same part as viewport(), with the selected text highlighted.
     */
    public function styled(bool $focused, int $width, int $height): Text
    {
        $on = false;
        $lines = [];

        foreach ($this->layout($focused, $width, $height) as $row) {
            $spans = [];

            foreach (preg_split('/('.self::SEL_ON.'|'.self::SEL_OFF.')/u', $row, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
                if ($part === self::SEL_ON) {
                    $on = true;
                } elseif ($part === self::SEL_OFF) {
                    $on = false;
                } elseif ($part !== '') {
                    $spans[] = $on ? Span::styled($part, Theme::highlight()) : Span::fromString($part);
                }
            }

            $lines[] = Line::fromSpans(...$spans);
        }

        return Text::fromLines(...$lines);
    }

    private function plain(string $text): string
    {
        return str_replace([self::SEL_ON, self::SEL_OFF], '', $text);
    }

    /**
     * @return list<string> the visible rows, still holding the markers of the selection
     */
    private function layout(bool $focused, int $width, int $height): array
    {
        $width = max(1, $width);
        $height = max(1, $height);
        $this->pageSize = max(1, $height - 1);

        $marker = "\u{E000}";
        $shown = $this->masked ? (string) preg_replace('/[^\n]/u', '•', $this->value) : $this->value;

        $inserts = $focused ? [[$this->cursor, $marker]] : [];
        if ($focused && $this->hasSelection()) {
            [$from, $to] = $this->selection();
            $inserts[] = [$to, self::SEL_OFF];
            $inserts[] = [$from, self::SEL_ON];
        }

        // Insert from the back, so the earlier positions stay right.
        $text = $shown;
        foreach (array_reverse($inserts) as [$position, $mark]) {
            $text = mb_substr($text, 0, $position).$mark.mb_substr($text, $position);
        }

        $rows = [];
        $caretRow = 0;

        foreach (explode("\n", $text) as $line) {
            foreach ($this->wrap($line, $width) as $row) {
                if (str_contains($row, $marker)) {
                    $caretRow = count($rows);
                    $row = str_replace($marker, '|', $row);
                }

                $rows[] = $row;
            }
        }

        $this->total = count($rows);

        if ($focused) {
            $this->top = max(min($this->top, $caretRow), $caretRow - $height + 1);
        }

        $this->top = max(0, min($this->top, $this->total - $height));

        return array_slice($rows, $this->top, $height);
    }

    /**
     * @return array{0: int, 1: int, 2: int} the first row shown (from 1), the last, and the number of rows
     */
    public function window(int $height): array
    {
        return [$this->top + 1, min($this->total, $this->top + $height), $this->total];
    }

    /**
     * @return list<string>
     */
    private function wrap(string $line, int $width): array
    {
        $rows = [];
        $current = '';

        foreach (mb_str_split($line) as $char) {
            if ($current !== '' && mb_strwidth($this->plain($current.$char)) > $width) {
                // Break after the last space, so a word moves down whole. A word longer than a row is cut.
                $space = mb_strrpos($current, ' ');

                if ($char !== ' ' && $space !== false && $space < mb_strlen($current) - 1) {
                    $rows[] = mb_substr($current, 0, $space + 1);
                    $current = mb_substr($current, $space + 1);
                } else {
                    $rows[] = $current;
                    $current = '';
                }
            }

            $current .= $char;
        }

        $rows[] = $current;

        return $rows;
    }

    private function insert(string $text): void
    {
        $text = $this->multiline ? $text : str_replace(["\n", "\r"], '', $text);
        $this->deleteSelection();
        if ($this->maxLength !== null) {
            $text = mb_substr($text, 0, max(0, $this->maxLength - mb_strlen($this->value)));
        }

        $this->value = mb_substr($this->value, 0, $this->cursor).$text.mb_substr($this->value, $this->cursor);
        $this->cursor += mb_strlen($text);
    }

    private function insertNewline(): bool
    {
        $this->insert("\n");

        return true;
    }

    private function backspace(): bool
    {
        if ($this->deleteSelection()) {
            return true;
        }

        if ($this->cursor > 0) {
            $this->value = mb_substr($this->value, 0, $this->cursor - 1).mb_substr($this->value, $this->cursor);
            $this->cursor--;
        }

        return true;
    }

    private function deleteForward(): bool
    {
        if ($this->deleteSelection()) {
            return true;
        }

        $this->value = mb_substr($this->value, 0, $this->cursor).mb_substr($this->value, $this->cursor + 1);

        return true;
    }

    private function moveTo(int $position, bool $extend = false): bool
    {
        $this->anchor = $extend ? ($this->anchor ?? $this->cursor) : null;
        $this->cursor = max(0, min(mb_strlen($this->value), $position));

        return true;
    }

    private function moveVertically(int $direction, bool $extend = false): bool
    {
        $this->anchor = $extend ? ($this->anchor ?? $this->cursor) : null;
        $lines = explode("\n", $this->value);
        $before = mb_substr($this->value, 0, $this->cursor);
        $line = substr_count($before, "\n");
        $column = $this->cursor - $this->lineStart($this->cursor);
        $target = $line + $direction;

        if ($target < 0 || $target >= count($lines)) {
            return true;
        }

        $offset = 0;
        foreach (array_slice($lines, 0, $target) as $previous) {
            $offset += mb_strlen($previous) + 1;
        }

        $this->cursor = $offset + min($column, mb_strlen($lines[$target]));

        return true;
    }

    private function lineStart(int $position): int
    {
        if (! $this->multiline) {
            return 0;
        }

        $newline = mb_strrpos(mb_substr($this->value, 0, $position), "\n");

        return $newline === false ? 0 : $newline + 1;
    }

    private function lineEnd(int $position): int
    {
        if (! $this->multiline) {
            return mb_strlen($this->value);
        }

        $newline = mb_strpos($this->value, "\n", $position);

        return $newline === false ? mb_strlen($this->value) : $newline;
    }
}
