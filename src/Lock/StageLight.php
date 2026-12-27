<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

/**
 * The traffic light of one stage: red until it is done (and again when it failed), yellow while it works, green when
 * it is finished.
 */
enum StageLight
{
    case Red;
    case Yellow;
    case Green;
}
