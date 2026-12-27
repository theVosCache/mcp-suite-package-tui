<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use RuntimeException;

/**
 * A stage did not open it (a wrong password, no security key found). The message is shown to the user as it is, so it
 * never holds what was typed.
 */
final class UnlockFailed extends RuntimeException {}
