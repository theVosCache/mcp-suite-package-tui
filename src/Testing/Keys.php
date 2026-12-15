<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Testing;

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;

/**
 * Key events for tests: drive a screen, tab or input without a terminal (anything with handle(object $event)).
 */
final class Keys
{
    public static function press(object $target, KeyCode $code, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $target->handle(CodedKeyEvent::new($code));
        }
    }

    public static function type(object $target, string $text): void
    {
        foreach (mb_str_split($text) as $char) {
            $target->handle(CharKeyEvent::new($char));
        }
    }
}
