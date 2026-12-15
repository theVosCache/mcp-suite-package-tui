<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use ReflectionClass;

/**
 * A log of how long the viewer takes to react, for finding out where a slow screen loses its time. It can be
 * switched on and off while the viewer runs, which matters because a slow viewer is often fine again after a restart:
 * press Ctrl+T in the viewer, or run `kill -USR1 <pid>` from another terminal. It is also on from the start when
 * <PREFIX>_TIMING_LOG names a file (or is 1, for the default file). The prefix and the default folder are the tool's:
 * TimingLog::defaults('MDVRC', $home) (before that: TUI and the temporary folder).
 *
 * While it is on, every key press is written with the time until the screen showed it, steps that take at least
 * <PREFIX>_TIMING_THRESHOLD_MS (default 30) are written, and a helper process pokes the viewer four times a second. If
 * the viewer is then in the middle of a step that has taken over 100 ms, the chain of PHP calls it is busy in is
 * written too. Only durations, function names and the kind of key are written, never what was typed or any note.
 */
final class TimingLog
{
    /** A step must have run this long before its call stack is written. */
    private const BUSY_MS = 100.0;

    private const SAMPLE_EVERY_SECONDS = 0.25;

    /** @var resource|null */
    private $sampler = null;

    private ?string $notice = null;

    /** @var (Closure(): string)|null */
    private ?Closure $context = null;

    private ?string $step = null;

    private int $stepStart = 0;

    private function __construct(
        private ?string $path,
        private readonly float $threshold,
        private readonly string $defaultPath,
    ) {}

    private static string $envPrefix = 'TUI';

    private static ?string $defaultFolder = null;

    /**
     * The tool's settings prefix (MDVRC reads MDVRC_TIMING_LOG) and the folder of the default file (its home).
     */
    public static function defaults(string $envPrefix, ?string $defaultFolder): void
    {
        self::$envPrefix = $envPrefix;
        self::$defaultFolder = $defaultFolder;
    }

    public static function fromEnvironment(): self
    {
        $threshold = getenv(self::$envPrefix.'_TIMING_THRESHOLD_MS');
        $threshold = $threshold === false || ! is_numeric($threshold) ? 30.0 : (float) $threshold;

        $folder = rtrim((string) self::$defaultFolder, DIRECTORY_SEPARATOR);
        $default = ($folder === '' ? sys_get_temp_dir() : $folder).DIRECTORY_SEPARATOR.'timing.log';

        $path = getenv(self::$envPrefix.'_TIMING_LOG');
        if ($path === false || $path === '' || $path === '0') {
            return new self(null, $threshold, $default);
        }

        $log = new self($path === '1' ? $default : $path, $threshold, $default);
        $log->startSampler();

        return $log;
    }

    public function enabled(): bool
    {
        return $this->path !== null;
    }

    public function path(): ?string
    {
        return $this->path;
    }

    /**
     * Where the log goes when it is switched on from the keyboard or with a signal.
     */
    public function defaultPath(): string
    {
        return $this->defaultPath;
    }

    /**
     * Switch it on or off. Returns whether it is on afterwards, and leaves a notice for the screen.
     */
    public function toggle(): bool
    {
        if ($this->path === null) {
            $this->path = $this->defaultPath;
            $this->startSampler();
            $this->write('timing log switched on');
            $this->writeContext();
            $this->notice = 'Timing log is on, writing to '.$this->path.'. Press Ctrl+T to switch it off.';

            return true;
        }

        $this->write('timing log switched off');
        $this->stopSampler();
        $this->notice = 'Timing log is off. It was written to '.$this->path.'.';
        $this->path = null;

        return false;
    }

    /**
     * Something worth knowing about the setting the viewer runs in (screen size, machine load), written when the log is
     * switched on and again whenever the viewer says it changed.
     *
     * @param  Closure(): string  $describe
     */
    public function describeContext(Closure $describe): void
    {
        $this->context = $describe;
    }

    public function writeContext(): void
    {
        if ($this->context !== null) {
            $this->write('context: '.($this->context)().', speed check '.$this->ms(self::spinMs()).' (about 3ms on a normal machine)');
        }
    }

    /**
     * Processor time (user plus system) this process has used, in milliseconds. Next to a step's wall time it tells a step
     * that computes all the time from one that waits or is starved of processor time.
     */
    public static function cpuMs(): float
    {
        $usage = getrusage();

        return $usage === false ? 0.0 : ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000.0 + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000.0;
    }

    /**
     * How long a fixed piece of PHP work takes right now, in milliseconds (about 3 on a normal machine). If this is much
     * higher while a frame is slow, the processor is giving this process little speed; if it stays low, the frame
     * really has that much to do.
     */
    public static function spinMs(): float
    {
        $probe = new \stdClass;
        $probe->total = 0;
        $start = hrtime(true);

        for ($i = 0; $i < 300_000; $i++) {
            $probe->total = $probe->total + $i;
        }

        return (hrtime(true) - $start) / 1e6;
    }

    /**
     * Whether a step of this many milliseconds would be written, so extra measuring can wait until it is needed.
     */
    public function wouldLog(float $total): bool
    {
        return $this->path !== null && $total >= $this->threshold;
    }

    /**
     * What the screen should say about a switch, once.
     */
    public function takeNotice(): ?string
    {
        $notice = $this->notice;
        $this->notice = null;

        return $notice;
    }

    /**
     * Note that a step (a tick, a frame, handling a key) starts or ends. The sampler only writes a call stack for a step that
     * is running.
     */
    public function beginStep(string $name): void
    {
        $this->step = $name;
        $this->stepStart = hrtime(true);
    }

    public function endStep(): void
    {
        $this->step = null;
    }

    /**
     * Called when the helper process pokes the viewer. Writes the chain of PHP calls if the viewer has been busy with one
     * step for a while. Meant to run inside a signal handler, in the middle of whatever the viewer is doing.
     */
    public function sample(): void
    {
        if ($this->path === null || $this->step === null) {
            return;
        }

        $busy = self::since($this->stepStart);
        if ($busy < self::BUSY_MS) {
            return;
        }

        $frames = [];
        foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1, 25) as $frame) {
            $frames[] = (isset($frame['class']) ? $frame['class'].'::' : '').($frame['function'] ?? '?').(isset($frame['line']) ? ':'.$frame['line'] : '');
        }

        $this->write(sprintf('busy %s for %.0fms in: %s', $this->step, $busy, implode(' < ', $frames)));
    }

    /**
     * Milliseconds since $start, a value from hrtime(true).
     */
    public static function since(int $start): float
    {
        return (hrtime(true) - $start) / 1_000_000;
    }

    public function describe(object $event): string
    {
        return match (true) {
            $event instanceof CodedKeyEvent => 'key:'.$event->code->name,
            $event instanceof CharKeyEvent => 'char',
            default => (new ReflectionClass($event))->getShortName(),
        };
    }

    /**
     * Always written: a key press and how long until the screen showed its result.
     *
     * @param  array<string, float>  $parts  milliseconds per step
     */
    public function key(string $what, float $total, array $parts): void
    {
        $this->write('key '.$what.' total='.$this->ms($total).$this->parts($parts));
    }

    /**
     * Written only when slow.
     *
     * @param  array<string, float>  $parts
     */
    public function slow(string $what, float $total, array $parts = []): void
    {
        if ($total >= $this->threshold) {
            $this->write('slow '.$what.' total='.$this->ms($total).$this->parts($parts));
        }
    }

    public function stop(): void
    {
        $this->stopSampler();
    }

    public function isSampling(): bool
    {
        return $this->sampler !== null && (proc_get_status($this->sampler)['running'] ?? false);
    }

    /**
     * A small shell loop that pokes this process with SIGUSR2 four times a second, for as long as this process lives.
     * Signals are the only way to look inside PHP while it is stuck in the middle of a step.
     */
    private function startSampler(): void
    {
        if ($this->sampler !== null || ! function_exists('proc_open') || ! function_exists('posix_getpid')) {
            return;
        }

        $script = 'while kill -0 '.posix_getpid().' 2>/dev/null; do sleep '.self::SAMPLE_EVERY_SECONDS.'; kill -USR2 '.posix_getpid().' 2>/dev/null; done';
        $process = @proc_open(['sh', '-c', $script], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        $this->sampler = is_resource($process) ? $process : null;
    }

    private function stopSampler(): void
    {
        if ($this->sampler !== null) {
            // SIGKILL, not the polite signal: the helper shell can sit out a polite one while it waits for its sleep, and
            // waiting for it here would freeze the viewer.
            @proc_terminate($this->sampler, 9);
            @proc_close($this->sampler);
            $this->sampler = null;
        }
    }

    private function write(string $line): void
    {
        if ($this->path === null) {
            return;
        }

        @file_put_contents($this->path, date('H:i:s').'.'.substr(sprintf('%.3f', microtime(true)), -3).' '.$line."\n", FILE_APPEND);
    }

    /**
     * @param  array<string, float>  $parts
     */
    private function parts(array $parts): string
    {
        $text = '';
        foreach ($parts as $name => $ms) {
            $text .= ' '.$name.'='.$this->ms($ms);
        }

        return $text;
    }

    private function ms(float $ms): string
    {
        return sprintf('%.0fms', $ms);
    }
}
