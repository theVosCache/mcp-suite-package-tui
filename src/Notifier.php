<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;

/**
 * Gets the user's attention when something waits for them while they are in another window:
 * the terminal bell, plus a macOS notification through iTerm2's escape sequence when running in
 * iTerm2 (it has to be allowed in iTerm2's profile settings and in macOS).
 */
final class Notifier
{
    private const MAX_LENGTH = 120;

    /**
     * @param  (Closure(string): void)|null  $write  where the escape sequences go; the terminal by default
     */
    public function __construct(private readonly ?Closure $write = null) {}

    public function notify(string $message): void
    {
        $output = "\x07";

        if (getenv('TERM_PROGRAM') === 'iTerm.app') {
            $output = "\x1b]9;".$this->clean($message)."\x07".$output;
        }

        $this->write === null ? fwrite(STDOUT, $output) : ($this->write)($output);
    }

    /**
     * Control characters would end the escape sequence early, so only plain text goes in.
     */
    private function clean(string $message): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $message), 0, self::MAX_LENGTH);
    }
}
