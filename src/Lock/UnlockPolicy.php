<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

/**
 * What opens a locked screen: it decides what Enter on an empty field means and what the hint says. A recovery key
 * works in every policy.
 */
enum UnlockPolicy
{
    case PasswordOnly;

    /** The password, or a security key on its own. */
    case PasswordOrKey;

    /** The password together with a security key. */
    case PasswordAndKey;
}
