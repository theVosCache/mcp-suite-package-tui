<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;

/**
 * Turns markdown into styled, already wrapped terminal lines, so a pane can scroll through them and know
 * exactly how many there are. Raw HTML, images and anything else a terminal cannot show is written out as
 * text. Control characters are removed first, so a note cannot send escape sequences to the terminal.
 */
final class MarkdownRenderer
{
    private ?MarkdownParser $parser = null;

    /**
     * @return list<Line>
     */
    public function render(string $markdown, int $width): array
    {
        $width = max(1, $width);
        $document = $this->parser()->parse($this->clean($markdown));

        return $this->blocks($document, $width);
    }

    /**
     * Plain text, wrapped at word boundaries, the way raw markdown is shown.
     *
     * @return list<Line>
     */
    public function plain(string $text, int $width, ?Style $style = null): array
    {
        $width = max(1, $width);
        $lines = [];

        foreach (explode("\n", $this->clean($text)) as $line) {
            $lines = [...$lines, ...$this->wrap([[$line, $style ?? Style::default()]], $width)];
        }

        return $lines;
    }

    private function parser(): MarkdownParser
    {
        if ($this->parser === null) {
            $environment = new Environment([]);
            $environment->addExtension(new CommonMarkCoreExtension);
            $environment->addExtension(new GithubFlavoredMarkdownExtension);
            $this->parser = new MarkdownParser($environment);
        }

        return $this->parser;
    }

    private function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);

        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $text);
    }

    /**
     * @return list<Line>
     */
    private function blocks(Node $parent, int $width, bool $tight = false): array
    {
        $lines = [];

        foreach ($parent->children() as $block) {
            $rendered = $this->block($block, $width);
            if ($rendered === []) {
                continue;
            }

            if ($lines !== [] && ! $tight) {
                $lines[] = Line::fromString('');
            }

            $lines = [...$lines, ...$rendered];
        }

        return $lines;
    }

    /**
     * @return list<Line>
     */
    private function block(Node $block, int $width): array
    {
        if ($block instanceof Heading) {
            return $this->wrap($this->inlines($block, $this->headingStyle($block->getLevel())), $width);
        }

        if ($block instanceof Paragraph) {
            return $this->wrap($this->inlines($block, Style::default()), $width);
        }

        if ($block instanceof BlockQuote) {
            return $this->indented($this->blocks($block, max(1, $width - 2)), '│ ', '│ ', Theme::muted());
        }

        if ($block instanceof ListBlock) {
            return $this->list($block, $width);
        }

        if ($block instanceof FencedCode || $block instanceof IndentedCode) {
            return $this->code(rtrim($block->getLiteral(), "\n"), $width);
        }

        if ($block instanceof ThematicBreak) {
            return [Line::fromSpan(Span::styled(str_repeat('─', $width), Theme::muted()))];
        }

        if ($block instanceof HtmlBlock) {
            return $this->plain(rtrim($block->getLiteral(), "\n"), $width, Theme::muted());
        }

        if ($block instanceof Table) {
            return $this->table($block, $width);
        }

        return $this->blocks($block, $width);
    }

    /**
     * @return list<Line>
     */
    private function list(ListBlock $list, int $width): array
    {
        $data = $list->getListData();
        $number = $data->start ?? 1;
        $lines = [];

        foreach ($list->children() as $item) {
            if (! $item instanceof ListItem) {
                continue;
            }

            $marker = $data->type === ListBlock::TYPE_ORDERED ? $number.'. ' : '• ';
            $number++;
            $indent = str_repeat(' ', mb_strlen($marker));
            $inner = $this->blocks($item, max(1, $width - mb_strlen($marker)), $list->isTight());

            $lines = [...$lines, ...$this->indented($inner, $marker, $indent, Style::default())];
        }

        return $lines;
    }

    /**
     * @return list<Line>
     */
    private function code(string $code, int $width): array
    {
        $style = Style::default()->fg(AnsiColor::Yellow);
        $lines = [];

        foreach (explode("\n", $code) as $line) {
            // Code is never re-flowed: long lines are cut into pieces of the pane's width.
            foreach ($this->chunks($line === '' ? ' ' : $line, max(1, $width - 2)) as $piece) {
                $lines[] = Line::fromSpans(Span::styled('  ', $style), Span::styled($piece, $style));
            }
        }

        return $lines;
    }

    /**
     * @return list<Line>
     */
    private function table(Table $table, int $width): array
    {
        $head = [];
        $body = [];

        foreach ($table->children() as $section) {
            if (! $section instanceof TableSection) {
                continue;
            }

            foreach ($section->children() as $row) {
                if (! $row instanceof TableRow) {
                    continue;
                }

                $cells = [];
                foreach ($row->children() as $cell) {
                    if ($cell instanceof TableCell) {
                        $cells[] = trim($this->text($cell));
                    }
                }

                if ($section->isHead()) {
                    $head[] = $cells;
                } else {
                    $body[] = $cells;
                }
            }
        }

        $rows = [...$head, ...$body];
        $columns = $rows === [] ? 0 : max(array_map('count', $rows));
        if ($columns === 0) {
            return [];
        }

        $widths = array_fill(0, $columns, 1);
        foreach ($rows as $cells) {
            foreach ($cells as $index => $cell) {
                $widths[$index] = max($widths[$index], mb_strwidth($cell));
            }
        }

        $available = max($columns, $width - ($columns - 1) * 3);
        while (array_sum($widths) > $available) {
            $widest = array_search(max($widths), $widths, true);
            if ($widths[$widest] <= 3) {
                break;
            }
            $widths[$widest]--;
        }

        $lines = [];
        $format = function (array $cells, Style $style) use ($widths, $columns): Line {
            $spans = [];
            for ($index = 0; $index < $columns; $index++) {
                $cell = $cells[$index] ?? '';
                $cell = mb_strimwidth($cell, 0, $widths[$index], '…');
                $cell .= str_repeat(' ', max(0, $widths[$index] - mb_strwidth($cell)));
                if ($index > 0) {
                    $spans[] = Span::styled(' │ ', Theme::muted());
                }
                $spans[] = Span::styled($cell, $style);
            }

            return Line::fromSpans(...$spans);
        };

        foreach ($head as $cells) {
            $lines[] = $format($cells, Style::default()->addModifier(Modifier::BOLD));
        }

        if ($head !== []) {
            $lines[] = Line::fromSpan(Span::styled(implode('─┼─', array_map(fn (int $size): string => str_repeat('─', $size), $widths)), Theme::muted()));
        }

        foreach ($body as $cells) {
            $lines[] = $format($cells, Style::default());
        }

        return $lines;
    }

    /**
     * The text of a node and everything inside it, without any styling.
     */
    private function text(Node $node): string
    {
        if ($node instanceof Text || $node instanceof Code || $node instanceof HtmlInline) {
            return $node->getLiteral();
        }

        if ($node instanceof Newline) {
            return ' ';
        }

        $text = '';
        foreach ($node->children() as $child) {
            $text .= $this->text($child);
        }

        return $text;
    }

    /**
     * The runs of styled text inside a block. A run that is only "\n" is a hard line break.
     *
     * @return list<array{0: string, 1: Style}>
     */
    private function inlines(Node $parent, Style $style): array
    {
        $runs = [];

        foreach ($parent->children() as $node) {
            if ($node instanceof Text) {
                $runs[] = [$node->getLiteral(), $style];
            } elseif ($node instanceof Newline) {
                $runs[] = $node->getType() === Newline::HARDBREAK ? ["\n", $style] : [' ', $style];
            } elseif ($node instanceof Code) {
                $runs[] = [$node->getLiteral(), $style->patchStyle(Style::default()->fg(AnsiColor::Yellow))];
            } elseif ($node instanceof Strong) {
                $runs = [...$runs, ...$this->inlines($node, $style->patchStyle(Style::default()->addModifier(Modifier::BOLD)))];
            } elseif ($node instanceof Emphasis) {
                $runs = [...$runs, ...$this->inlines($node, $style->patchStyle(Style::default()->addModifier(Modifier::ITALIC)))];
            } elseif ($node instanceof Strikethrough) {
                $runs = [...$runs, ...$this->inlines($node, $style->patchStyle(Style::default()->addModifier(Modifier::CROSSEDOUT)))];
            } elseif ($node instanceof Link) {
                $runs = [...$runs, ...$this->inlines($node, $style->patchStyle(Style::default()->fg(AnsiColor::Cyan)->addModifier(Modifier::UNDERLINED)))];
                $label = $this->text($node);
                if ($node->getUrl() !== '' && $node->getUrl() !== $label && ! str_starts_with($node->getUrl(), 'mailto:')) {
                    $runs[] = [' ('.$node->getUrl().')', Theme::muted()];
                }
            } elseif ($node instanceof Image) {
                $runs[] = ['[image: '.($this->text($node) ?: $node->getUrl()).']', Theme::muted()];
            } elseif ($node instanceof HtmlInline) {
                $runs[] = [$node->getLiteral(), Theme::muted()];
            } elseif ($node instanceof TaskListItemMarker) {
                $runs[] = [$node->isChecked() ? '☑ ' : '☐ ', $style];
            } else {
                $runs = [...$runs, ...$this->inlines($node, $style)];
            }
        }

        return $runs;
    }

    private function headingStyle(int $level): Style
    {
        $style = Style::default()->addModifier(Modifier::BOLD);

        return match ($level) {
            1 => $style->fg(AnsiColor::LightCyan)->addModifier(Modifier::UNDERLINED),
            2 => $style->fg(AnsiColor::LightCyan),
            3 => $style->fg(AnsiColor::Cyan),
            default => $style,
        };
    }

    /**
     * Put a marker in front of the first line and another one in front of the rest.
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private function indented(array $lines, string $first, string $rest, Style $style): array
    {
        $result = [];

        foreach ($lines as $index => $line) {
            if ($index > 0 && trim($rest) === '' && (string) $line === '') {
                $result[] = $line;

                continue;
            }

            $prefix = Span::styled($index === 0 ? $first : $rest, $style);
            $result[] = Line::fromSpans($prefix, ...$line->spans);
        }

        return $result;
    }

    /**
     * Fill lines of at most $width columns with styled words. Words longer than a line are cut.
     *
     * @param  list<array{0: string, 1: Style}>  $runs
     * @return list<Line>
     */
    private function wrap(array $runs, int $width): array
    {
        $lines = [];
        $spans = [];
        $used = 0;
        $space = null;

        $flush = function () use (&$lines, &$spans, &$used, &$space): void {
            $lines[] = Line::fromSpans(...$spans);
            $spans = [];
            $used = 0;
            $space = null;
        };

        foreach ($runs as [$text, $style]) {
            if ($text === "\n") {
                $flush();

                continue;
            }

            foreach (preg_split('/( +)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (trim($token) === '') {
                    if ($used > 0) {
                        $space = [$token, $style];
                    }

                    continue;
                }

                $size = mb_strwidth($token);
                $gap = $space === null ? 0 : mb_strwidth($space[0]);

                if ($used > 0 && ($size > $width || $used + $gap + $size > $width)) {
                    $flush();
                    $gap = 0;
                }

                if ($space !== null && $used > 0) {
                    $spans[] = Span::styled($space[0], $space[1]);
                    $used += $gap;
                }
                $space = null;

                $pieces = $this->chunks($token, $width);
                foreach ($pieces as $index => $piece) {
                    $spans[] = Span::styled($piece, $style);
                    $used += mb_strwidth($piece);

                    if ($index < count($pieces) - 1) {
                        $flush();
                    }
                }
            }
        }

        if ($spans !== [] || $lines === []) {
            $lines[] = Line::fromSpans(...$spans);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function chunks(string $text, int $width): array
    {
        $width = max(1, $width);
        if (mb_strwidth($text) <= $width) {
            return [$text];
        }

        $chunks = [];
        $current = '';

        foreach (mb_str_split($text) as $char) {
            if ($current !== '' && mb_strwidth($current.$char) > $width) {
                $chunks[] = $current;
                $current = '';
            }

            $current .= $char;
        }

        $chunks[] = $current;

        return $chunks;
    }
}
