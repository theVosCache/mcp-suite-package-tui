<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;

/**
 * Text that has to fit in a number of columns: php-tui goes on with a line that is too long on the next row. Counts in
 * columns, as some characters take two.
 */
final class TextFit
{
    /**
     * The text on one line, with … at its end when it does not fit.
     */
    public static function cut(string $text, int $width): string
    {
        $text = str_replace(["\r", "\n"], ['', ' '], $text);

        return match (true) {
            mb_strwidth($text) <= $width => $text,
            $width < 1 => '',
            default => rtrim(mb_strimwidth($text, 0, $width - 1)).'…',
        };
    }

    /**
     * Wrapped on whole words where that is possible.
     *
     * @param  ?int  $most  at most this many lines; the last one then ends in … when there is more
     * @return non-empty-list<string>
     */
    public static function wrap(string $text, int $width, ?int $most = null): array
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
                $lines[] = rtrim($part);
                $line = ltrim(mb_substr($line, mb_strlen($part)), ' ');
            }
            $lines[] = $line;
        }

        if ($most === null || count($lines) <= max(1, $most)) {
            return $lines;
        }
        $kept = array_slice($lines, 0, max(1, $most));
        $last = count($kept) - 1;
        $kept[$last] = rtrim(mb_strimwidth($kept[$last], 0, $width - 1)).'…';

        return $kept;
    }

    /**
     * One line with something at its right end. That stays whole when it can: the texts at the left are cut, the last one
     * first. Never wider than the width.
     *
     * @param  list<Span>  $left
     * @param  list<Span>  $right
     */
    public static function sides(array $left, array $right, int $width): Line
    {
        [$right, $rest] = self::within($right, $width);
        [$left, $gap] = self::within($left, $right === [] ? $rest : $rest - 1);

        return Line::fromSpans(...($right === [] ? $left : [...$left, Span::fromString(str_repeat(' ', min($rest, $gap + 1))), ...$right]));
    }

    /**
     * The spans that fit, the one that does not cut.
     *
     * @param  list<Span>  $spans
     * @return array{list<Span>, int} with the columns that are left
     */
    private static function within(array $spans, int $width): array
    {
        $width = max(0, $width);
        $fit = [];
        foreach ($spans as $span) {
            $text = self::cut($span->content, $width);
            if ($text !== '') {
                $fit[] = Span::styled($text, $span->style);
                $width -= mb_strwidth($text);
            }
            if ($text !== $span->content && $text !== self::cut($span->content, PHP_INT_MAX)) {
                break; // one … says it
            }
        }

        return [$fit, $width];
    }
}
