<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Term\Actions;
use PhpTui\Term\ClearType;
use PhpTui\Term\InformationProvider\SizeFromSttyProvider;
use PhpTui\Term\Terminal;
use PhpTui\Term\TerminalInformation\Size;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend as Backend;
use PhpTui\Tui\Display\Display;
use PhpTui\Tui\DisplayBuilder;
use PhpTui\Tui\Widget\Widget;

/**
 * Owns the fullscreen terminal and the event loop, so screens only supply what to draw and
 * how to react to keys. Always restores the terminal: when an exception is thrown, when PHP stops on a
 * fatal error or exit(), and when the process is told to stop (a closed tab, kill, Ctrl+C from outside).
 */
final class TerminalRunner
{
    private const SIZE_CHECK_SECONDS = 0.25;

    /** Most keys handled before the screen is drawn again, so a very long paste cannot freeze the screen. */
    private const MAX_EVENTS_PER_FRAME = 500;

    /**
     * Mouse reporting for button presses and the wheel only (1000), in SGR form (1006). Actions::enableMouseCapture()
     * also turns on reporting of every movement (1003), which would send an event, and a redraw, for each cell the
     * pointer crosses, and would count as activity that keeps the idle lock away.
     */
    private const MOUSE_ON = "\e[?1000h\e[?1006h";

    private const MOUSE_OFF = "\e[?1006l\e[?1000l";

    private ?Terminal $terminal = null;

    private ?Display $display = null;

    private bool $needsRedraw = false;

    private static bool $shutdownRegistered = false;

    /**
     * A new fullscreen display. Always from a new builder: DisplayBuilder::build() adds its widget renderers to the
     * builder every time it is called, so building again from the same builder (as happens at every resize) made
     * each widget draw once more per resize, and every screen slower and slower.
     */
    public static function buildDisplay(Terminal $terminal): Display
    {
        return DisplayBuilder::default(Backend::new($terminal))->fullscreen()->build();
    }

    public static function isInteractive(): bool
    {
        return function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /**
     * @param  Closure(): Widget  $render
     * @param  Closure(object): TickResult  $onEvent
     * @param  Closure(): TickResult  $onTick  called about every 10ms
     * @param  TimingLog|null  $timing  shared with the viewer, so it can be switched on from the keyboard
     */
    public function run(Closure $render, Closure $onEvent, Closure $onTick, ?TimingLog $timing = null): void
    {
        $timing ??= TimingLog::fromEnvironment();

        // The default size provider prefers the LINES/COLUMNS env vars, which are fixed at launch
        // and never change when the window is resized. Ask stty instead.
        $terminal = Terminal::new(infoProvider: SizeFromSttyProvider::new());
        $this->terminal = $terminal;
        $this->display = self::buildDisplay($terminal);
        $terminal->enableRawMode();
        $terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide(), Actions::printString(self::MOUSE_ON));
        $this->guardAgainstAbruptEnd();

        try {
            if (function_exists('pcntl_signal')) {
                // USR1 switches the timing log on or off, so a viewer that has become slow can be looked into without
                // restarting it. USR2 is the helper process poking the viewer to see what it is busy with.
                pcntl_signal(SIGUSR1, fn () => $timing->toggle());
                pcntl_signal(SIGUSR2, fn () => $timing->sample());
            }

            $timing->describeContext(fn (): string => 'screen '.$terminal->info(Size::class)
                .', load '.implode('/', array_map(fn (float $load): string => (string) round($load, 1), sys_getloadavg() ?: []))
                .', xdebug '.(extension_loaded('xdebug') ? 'on' : 'off')
                .', opcache in cli '.(ini_get('opcache.enable_cli') ?: '0')
                .', memory '.round(memory_get_usage(true) / 1048576).' MB');
            $this->needsRedraw = true;
            $lastSize = $terminal->info(Size::class);
            $lastSizeCheck = microtime(true);
            $pendingKey = null;
            $loopStart = hrtime(true);
            $measured = 0.0;

            while (true) {
                // The loop sleeps 10 ms when idle. Time beyond that and beyond the steps measured below was
                // spent somewhere else, for instance waiting on the terminal or on reading input.
                $timing->slow('stall (outside tick, frame, input and handle)', TimingLog::since($loopStart) - $measured - 10);

                $loopStart = hrtime(true);
                $measured = 0.0;

                if (microtime(true) - $lastSizeCheck >= self::SIZE_CHECK_SECONDS) {
                    $timing->beginStep('size check');
                    $size = $terminal->info(Size::class);
                    $lastSizeCheck = microtime(true);

                    if ($size != $lastSize) {
                        $lastSize = $size;
                        $timing->writeContext();
                        $this->resetScreen();
                    }
                    $timing->endStep();
                }

                $step = hrtime(true);
                $timing->beginStep('tick');
                $tick = $onTick();
                $timing->endStep();
                $measured += $tickMs = TimingLog::since($step);
                $timing->slow('tick', $tickMs);
                if ($tick === TickResult::Quit) {
                    return;
                }

                $this->needsRedraw = $this->needsRedraw || $tick === TickResult::Redraw;

                if ($this->needsRedraw) {
                    $cpuStart = TimingLog::cpuMs();
                    $step = hrtime(true);
                    $timing->beginStep('render');
                    $widget = $render();
                    $timing->endStep();
                    $renderMs = TimingLog::since($step);

                    $step = hrtime(true);
                    $timing->beginStep('draw');
                    $this->display->draw($widget);
                    $timing->endStep();
                    $drawMs = TimingLog::since($step);
                    $measured += $renderMs + $drawMs;
                    $this->needsRedraw = false;

                    $frameCpu = TimingLog::cpuMs() - $cpuStart;
                    $timing->slow('frame', $renderMs + $drawMs, ['render' => $renderMs, 'draw' => $drawMs, 'cpu' => $frameCpu] + ($timing->wouldLog($renderMs + $drawMs) ? ['spin' => TimingLog::spinMs()] : []));

                    if ($pendingKey !== null) {
                        $timing->key($pendingKey['what'], TimingLog::since($pendingKey['start']), $pendingKey['parts'] + ['render' => $renderMs, 'draw' => $drawMs]);
                        $pendingKey = null;
                    }
                }

                $timing->beginStep('read input');
                $event = $terminal->events()->next();
                $timing->endStep();
                if ($event === null) {
                    usleep(10_000);

                    continue;
                }

                // Keys that are already waiting (a paste, a held arrow key) are all handled before the screen is drawn
                // once, otherwise every one of them costs a full redraw and the screen falls behind the keyboard.
                $handledEvents = 0;
                while ($event !== null) {
                    $step = hrtime(true);
                    $what = $timing->describe($event);
                    $timing->beginStep('handle '.$what);
                    $result = $onEvent($event);
                    $timing->endStep();
                    $handled = TimingLog::since($step);
                    $measured += $handled;
                    $timing->slow('handle '.$what, $handled);
                    $pendingKey = ['what' => $what, 'start' => $step, 'parts' => ['handle' => $handled]];

                    if ($result === TickResult::Quit) {
                        return;
                    }

                    $this->needsRedraw = true;

                    if (++$handledEvents >= self::MAX_EVENTS_PER_FRAME) {
                        break;
                    }

                    $timing->beginStep('read input');
                    $event = $terminal->events()->next();
                    $timing->endStep();
                }
            }
        } finally {
            $timing->stop();
            $this->display?->clear();
            $this->restoreTerminal();
            $this->releaseSignals();
        }
    }

    /**
     * Give the terminal back to the shell: cursor, normal screen, colours and line mode. It is safe to call
     * more than once.
     */
    public function restoreTerminal(): void
    {
        $terminal = $this->terminal;
        if ($terminal === null) {
            return;
        }

        $this->terminal = $this->display = null;

        $terminal->execute(Actions::printString(self::MOUSE_OFF), Actions::cursorShow(), Actions::alternateScreenDisable(), Actions::reset());
        $terminal->disableRawMode();
    }

    /**
     * A finally block does not run when PHP is stopped by a signal or by exit(), which left the shell without
     * a cursor and on the wrong screen. A shutdown function covers exit() and fatal errors, and signal
     * handlers cover the process being told to stop.
     */
    private function guardAgainstAbruptEnd(): void
    {
        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(fn () => $this->restoreTerminal());
        }

        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGHUP, SIGINT] as $signal) {
            pcntl_signal($signal, function () use ($signal): void {
                $this->restoreTerminal();

                exit(128 + $signal);
            });
        }
    }

    private function releaseSignals(): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }

        foreach ([SIGTERM, SIGHUP, SIGINT, SIGUSR1, SIGUSR2] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
    }

    /**
     * Hand the terminal back for a moment, for things that need the normal screen: a tool that asks
     * for a PIN, a prompt. The fullscreen view comes back afterwards and is redrawn.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  string|null  $notice  printed on the normal screen before the callback runs
     * @return T
     */
    public function suspend(Closure $callback, ?string $notice = null): mixed
    {
        $terminal = $this->terminal;
        if ($terminal === null) {
            return $callback();
        }

        $terminal->execute(Actions::printString(self::MOUSE_OFF), Actions::cursorShow(), Actions::alternateScreenDisable(), Actions::reset());
        $terminal->disableRawMode();

        try {
            if ($notice !== null) {
                fwrite(STDOUT, "\n".$notice."\n");
            }

            return $callback();
        } finally {
            $terminal->enableRawMode();
            $terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide(), Actions::printString(self::MOUSE_ON));
            $this->resetScreen();
        }
    }

    private function resetScreen(): void
    {
        $this->terminal?->execute(Actions::clear(ClearType::All));
        $this->display = $this->terminal === null ? null : self::buildDisplay($this->terminal);
        $this->needsRedraw = true;
    }
}
