<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\Event\FocusEvent;
use PhpTui\Term\InformationProvider\ClosureInformationProvider;
use PhpTui\Term\KeyCode;
use PhpTui\Term\Painter\ArrayPainter;
use PhpTui\Term\Terminal;
use PhpTui\Term\TerminalInformation\Size;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use TheVosCache\McpSuite\Tui\TerminalRunner;
use TheVosCache\McpSuite\Tui\TimingLog;

beforeEach(function () {
    $this->home = sys_get_temp_dir().'/tui-timing-'.bin2hex(random_bytes(3));
    mkdir($this->home, 0700, true);
    TimingLog::defaults('MDVRC', $this->home);
});

afterEach(function () {
    putenv('MDVRC_TIMING_LOG');
    putenv('MDVRC_TIMING_THRESHOLD_MS');
    exec('rm -rf '.escapeshellarg($this->home));
});

it('is off unless MDVRC_TIMING_LOG is set, and then writes nothing', function () {
    putenv('MDVRC_TIMING_LOG');

    $log = TimingLog::fromEnvironment();
    $log->key('key:Tab', 500, ['render' => 400]);
    $log->slow('frame', 900);

    expect($log->enabled())->toBeFalse()->and($log->path())->toBeNull();
});

it('writes every key press and only the slow frames', function () {
    $file = sys_get_temp_dir().'/mdvrc-timing-test-'.uniqid().'.log';
    putenv('MDVRC_TIMING_LOG='.$file);
    putenv('MDVRC_TIMING_THRESHOLD_MS=50');

    $log = TimingLog::fromEnvironment();
    $log->key('key:Tab', 12.4, ['handle' => 1.0, 'render' => 8.2, 'draw' => 3.1]);
    $log->slow('frame', 20);
    $log->slow('frame', 75.6, ['render' => 70.0, 'draw' => 5.6]);

    $log->stop();
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    unlink($file);

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toMatch('/^\d\d:\d\d:\d\d\.\d{3} key key:Tab total=12ms handle=1ms render=8ms draw=3ms$/')
        ->and($lines[1])->toEndWith('slow frame total=76ms render=70ms draw=6ms');
});

it('uses the default file when set to 1', function () {
    putenv('MDVRC_TIMING_LOG=1');

    $log = TimingLog::fromEnvironment();
    $log->stop();

    expect($log->path())->toBe($log->defaultPath());
});

it('describes keys without revealing what was typed', function () {
    $log = TimingLog::fromEnvironment();

    expect($log->describe(CodedKeyEvent::new(KeyCode::PageDown)))->toBe('key:PageDown')
        ->and($log->describe(CharKeyEvent::new('s')))->toBe('char')
        ->and($log->describe(FocusEvent::gained()))->toBe('FocusEvent');
});

it('measures milliseconds since a start time', function () {
    $start = hrtime(true);
    usleep(20_000);

    expect(TimingLog::since($start))->toBeGreaterThanOrEqual(19.0)->toBeLessThan(500.0);
});

it('is switched on and off while the viewer runs, and says so', function () {
    putenv('MDVRC_TIMING_LOG');
    $log = TimingLog::fromEnvironment();
    $path = $log->defaultPath();

    expect($log->enabled())->toBeFalse()->and($log->takeNotice())->toBeNull()
        ->and($path)->toBe(rtrim($this->home, '/').'/timing.log');

    expect($log->toggle())->toBeTrue()->and($log->enabled())->toBeTrue()->and($log->path())->toBe($path)
        ->and($log->takeNotice())->toContain('Timing log is on')->toContain($path)->toContain('Ctrl+T')
        ->and($log->takeNotice())->toBeNull();

    $log->key('key:Down', 20, ['handle' => 1]);

    expect($log->toggle())->toBeFalse()->and($log->enabled())->toBeFalse()->and($log->takeNotice())->toContain('Timing log is off');

    $log->key('key:Down', 20, []);
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    unlink($path);

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toEndWith('timing log switched on')
        ->and($lines[1])->toContain('key key:Down total=20ms')
        ->and($lines[2])->toEndWith('timing log switched off');
});

it('keeps a helper running that pokes the viewer, only while the log is on', function () {
    putenv('MDVRC_TIMING_LOG');
    $log = TimingLog::fromEnvironment();

    expect($log->isSampling())->toBeFalse();

    $log->toggle();
    expect($log->isSampling())->toBeTrue();

    $log->toggle();
    expect($log->isSampling())->toBeFalse();
});

it('starts with the helper when MDVRC_TIMING_LOG is set', function () {
    $file = sys_get_temp_dir().'/mdvrc-timing-env-'.uniqid().'.log';
    putenv('MDVRC_TIMING_LOG='.$file);

    $log = TimingLog::fromEnvironment();

    expect($log->enabled())->toBeTrue()->and($log->isSampling())->toBeTrue();

    $log->stop();
    expect($log->isSampling())->toBeFalse();
});

it('writes the chain of calls only for a step that has been busy for a while', function () {
    $file = sys_get_temp_dir().'/mdvrc-timing-stack-'.uniqid().'.log';
    putenv('MDVRC_TIMING_LOG='.$file);
    $log = TimingLog::fromEnvironment();
    $log->stop();

    $sample = function () use ($log) {
        (function () use ($log) {
            $log->sample();
        })();
    };

    // Nothing is running: nothing is written. A step that has only just begun is not interesting yet.
    $sample();
    $log->beginStep('tick');
    $sample();
    expect(file_exists($file))->toBeFalse();

    usleep(150_000);
    $sample();
    $log->endStep();
    $sample();

    $lines = file($file, FILE_IGNORE_NEW_LINES);
    unlink($file);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toMatch('/^\d\d:\d\d:\d\d\.\d{3} busy tick for \d+ms in: .+ < .+/');
});

it('writes nothing when the timing log is off', function () {
    putenv('MDVRC_TIMING_LOG');
    $log = TimingLog::fromEnvironment();
    $log->beginStep('tick');
    usleep(120_000);
    $log->sample();
    $log->key('key:Tab', 500, []);
    $log->slow('frame', 900);

    expect(file_exists($log->defaultPath()))->toBeFalse();
});

it('switches off at once, without waiting for the helper process to finish its sleep', function () {
    putenv('MDVRC_TIMING_LOG');
    $log = TimingLog::fromEnvironment();

    foreach ([1, 2, 3] as $ignored) {
        $log->toggle();
        usleep(60_000);

        $start = microtime(true);
        $log->toggle();

        expect(microtime(true) - $start)->toBeLessThan(0.2)->and($log->isSampling())->toBeFalse();
    }

});

it('writes the setting the viewer runs in when switched on, and measures processor time', function () {
    putenv('MDVRC_TIMING_LOG');
    $log = TimingLog::fromEnvironment();
    $log->describeContext(fn (): string => 'screen 170x48, load 1.0');

    $log->toggle();
    $log->writeContext();
    $log->toggle();
    $lines = file($log->defaultPath(), FILE_IGNORE_NEW_LINES);
    unlink($log->defaultPath());

    expect($lines[1])->toContain('context: screen 170x48, load 1.0, speed check ')->and($lines[2])->toContain('context: screen 170x48, load 1.0, speed check ');
    expect(TimingLog::spinMs())->toBeGreaterThan(0.0)->toBeLessThan(2000.0);
    expect($log->wouldLog(1000.0))->toBeFalse(); // off now

    $before = TimingLog::cpuMs();
    $until = microtime(true) + 0.05;
    while (microtime(true) < $until) {
        // busy on purpose
    }

    expect(TimingLog::cpuMs() - $before)->toBeGreaterThan(20.0)->toBeLessThan(500.0);
});

it('draws a widget once however often the screen was reset by a resize', function () {
    $draws = 0;
    $widget = BufferWidget::new(function () use (&$draws): void {
        $draws++;
    });
    $terminal = Terminal::new(
        painter: ArrayPainter::new(),
        infoProvider: ClosureInformationProvider::new(fn (string $class): ?object => $class === Size::class ? new Size(24, 80) : null),
    );

    // A resize builds a new display; this is what the viewer does each time the window changes size.
    for ($resizes = 0; $resizes < 6; $resizes++) {
        $draws = 0;
        TerminalRunner::buildDisplay($terminal)->draw($widget);

        expect($draws)->toBe(1);
    }
});
