<?php

declare(strict_types=1);

namespace Tests\Support {
    /**
     * Hears every sodium_memzero() of the package, by hash: PHP looks for a function in the caller's namespace first.
     */
    final class Wiped
    {
        /** @var list<string> */
        public static array $hashes = [];

        /** @param  string  $where  which copy: `field` (TextInput) or `attempt` (LockScreen, while the stages run) */
        public static function has(string $text, string $where): bool
        {
            return in_array($where.':'.md5($text), self::$hashes, true);
        }
    }
}

namespace TheVosCache\McpSuite\Tui {
    use Tests\Support\Wiped;

    function sodium_memzero(?string &$text): void
    {
        Wiped::$hashes[] = 'field:'.md5((string) $text);
        \sodium_memzero($text);
    }
}

namespace TheVosCache\McpSuite\Tui\Lock {
    use Tests\Support\Wiped;

    function sodium_memzero(?string &$text): void
    {
        Wiped::$hashes[] = 'attempt:'.md5((string) $text);
        \sodium_memzero($text);
    }
}
