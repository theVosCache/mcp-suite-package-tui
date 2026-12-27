<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Widget\Widget;
use Tests\Support\Wiped;
use TheVosCache\McpSuite\Tui\Lock\Lockable;
use TheVosCache\McpSuite\Tui\Lock\LockScreen;
use TheVosCache\McpSuite\Tui\Lock\StageLight;
use TheVosCache\McpSuite\Tui\Lock\UnlockFailed;
use TheVosCache\McpSuite\Tui\Lock\UnlockPlan;
use TheVosCache\McpSuite\Tui\Lock\UnlockPolicy;
use TheVosCache\McpSuite\Tui\Lock\UnlockResult;
use TheVosCache\McpSuite\Tui\Lock\UnlockStep;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * Opens with "correct horse", or with a security key and its PIN "4711". Public properties change how it behaves and
 * say what happened.
 */
final class FakeLockable implements Lockable
{
    public bool $locked = true;

    public string $reason = 'Enter the password to open it.';

    public bool $wantsPin = false;

    public bool $changed = false;

    public int $finished = 0;

    public int $aborted = 0;

    public ?Closure $secondStage = null;

    public ?Closure $onFinish = null;

    public ?Closure $onAbort = null;

    public ?Closure $onPlan = null;

    public ?Closure $onAsksForPin = null;

    /** @var (Closure(): list<string>)|null */
    public ?Closure $labels = null;

    public ?Closure $onRefresh = null;

    /** @var array{hardware: bool, typed: bool, pin: bool}|null */
    public ?array $attempt = null;

    public function __construct(public UnlockPolicy $policy = UnlockPolicy::PasswordOnly) {}

    public function name(): string
    {
        return 'Project Demo';
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function isProtected(): bool
    {
        return true;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function lock(): void
    {
        $this->locked = true;
    }

    public function partlyLocked(): string
    {
        return '';
    }

    public function refresh(): bool
    {
        ($this->onRefresh ?? fn () => null)();

        return $this->changed;
    }

    public function policy(): UnlockPolicy
    {
        return $this->policy;
    }

    public function asksForPin(?string $typed, bool $hardware): bool
    {
        ($this->onAsksForPin ?? fn () => null)();

        return $this->wantsPin && ($hardware || $this->policy === UnlockPolicy::PasswordAndKey);
    }

    public function labels(): array
    {
        return $this->labels === null ? ['Keyring', 'Notes'] : ($this->labels)();
    }

    public function plan(?string $typed, bool $hardware, Closure $suspend, ?string $pin = null): UnlockPlan
    {
        ($this->onPlan ?? fn () => null)();
        $this->attempt = ['hardware' => $hardware, 'typed' => $typed !== null, 'pin' => $pin !== null];

        return new UnlockPlan([
            new UnlockStep('Keyring', function () use ($typed, $hardware, $pin): string {
                if (! $hardware && $typed !== 'correct horse') {
                    throw new UnlockFailed('Wrong password or recovery key.');
                }
                if ($pin !== null && $pin !== '4711') {
                    throw new UnlockFailed('Wrong PIN.');
                }

                return $hardware ? 'security key accepted' : 'password accepted';
            }),
            new UnlockStep('Notes', $this->secondStage ?? fn (): string => '12 notes'),
        ], function (): void {
            ($this->onFinish ?? fn () => null)();
            $this->finished++;
            $this->locked = false;
        }, function (): void {
            $this->aborted++;
            ($this->onAbort ?? fn () => null)();
        }, $hardware || $pin !== null);
    }
}

function lockScreen(FakeLockable $target, ?StatusMessage $status = null, float $pause = 0.0): LockScreen
{
    return new LockScreen($target, $status ?? new StatusMessage, fn (Closure $work): mixed => $work(), $pause);
}

/** @return list<StageLight> */
function lights(LockScreen $screen): array
{
    return array_column($screen->stages(), 'light');
}

/** @return list<string> */
function details(LockScreen $screen): array
{
    return array_column($screen->stages(), 'detail');
}

function ctrlK(): CharKeyEvent
{
    return CharKeyEvent::new('k', KeyModifiers::CONTROL);
}

/** Types the password (or nothing), presses Enter and lets every stage run. */
function tryToUnlock(LockScreen $screen, string $typed): void
{
    typeKeys($screen, $typed);
    pressKey($screen, KeyCode::Enter);
    for ($i = 0; $i < 10 && $screen->isBusy(); $i++) {
        $screen->tick();
    }
}

/** The colour of the light on the line with this label. */
function lightColour(LockScreen $screen, string $label): mixed
{
    $buffer = renderBuffer($screen->build());
    foreach (explode("\n", $buffer->toString()) as $y => $line) {
        $x = mb_strpos($line, "● {$label}");
        if ($x !== false) {
            return $buffer->get(Position::at($x, $y))->fg;
        }
    }

    return null;
}

/** Everything the screen still holds in memory, as text. */
function held(LockScreen $screen): string
{
    return print_r($screen, true);
}

it('draws a centred box (15/70/15) with the name, the reason, the red stages and the field', function () {
    $lines = explode("\n", renderWidget(lockScreen(new FakeLockable)->build(), 100, 31));
    $filled = array_keys(array_filter($lines, fn (string $line): bool => trim($line) !== ''));
    $top = $lines[$filled[0]];

    expect(mb_strpos($top, '╭Locked'))->toBe(15)
        ->and(mb_strlen(rtrim($top)))->toBe(85)
        ->and(count($filled))->toBe(11)
        ->and($filled[0])->toBe(1)
        ->and(array_map(fn (int $row): string => trim(str_replace('│', '', $lines[$row])), array_slice($filled, 1, 9)))->toBe([
            'Project Demo is locked', '', 'Enter the password to open it.', '', '● Keyring', '● Notes', '', 'Password or recovery key:', '|',
        ]);
});

it('shows what is typed as dots only', function () {
    $screen = lockScreen(new FakeLockable);
    typeKeys($screen, 'correct horse');

    expect(renderWidget($screen->build()))->toContain('•••••••••••••|')->not->toContain('correct');
});

it('keeps the caret of a long recovery key in sight', function () {
    $screen = lockScreen(new FakeLockable);
    typeKeys($screen, str_repeat('a', 200));

    expect(renderWidget($screen->build(), 80, 30))->toContain('•|');
});

it('runs one stage per tick, and draws each light before its work', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target, pause: 60.0);
    typeKeys($screen, 'correct horse');
    expect([lightColour($screen, 'Keyring'), lightColour($screen, 'Notes')])->toBe([AnsiColor::LightRed, AnsiColor::LightRed]);

    pressKey($screen, KeyCode::Enter);
    expect(renderWidget($screen->build()))->toContain('Unlocking...')->not->toContain('Password or recovery key:');

    $screen->tick();
    expect([lightColour($screen, 'Keyring'), lightColour($screen, 'Notes')])->toBe([AnsiColor::LightYellow, AnsiColor::LightRed]);

    $screen->tick();
    expect([lightColour($screen, 'Keyring'), lightColour($screen, 'Notes')])->toBe([AnsiColor::LightGreen, AnsiColor::LightRed])
        ->and(details($screen))->toBe(['password accepted', '']);

    $screen->tick();
    expect(lightColour($screen, 'Notes'))->toBe(AnsiColor::LightYellow);

    $screen->tick();
    expect(lightColour($screen, 'Notes'))->toBe(AnsiColor::LightGreen)
        ->and(renderWidget($screen->build()))->toContain('12 notes')
        ->and($target->finished)->toBe(1)
        ->and($screen->isBusy())->toBeTrue('the finished stages stay on screen for a moment');
});

it('stays half a second on the finished stages', function () {
    $screen = new LockScreen(new FakeLockable, new StatusMessage, fn (Closure $work): mixed => $work());
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    for ($i = 0; $i < 6; $i++) {
        $screen->tick();
    }
    expect($screen->isBusy())->toBeTrue();

    (new ReflectionProperty($screen, 'finishAt'))->setValue($screen, microtime(true) - 0.01);
    $screen->tick();
    expect($screen->isBusy())->toBeFalse();
});

it('shows a failure on its stage and in the status line, and starts again from red', function () {
    $target = new FakeLockable;
    $status = new StatusMessage;
    $screen = lockScreen($target, $status);
    tryToUnlock($screen, 'wrong');

    expect($target->locked)->toBeTrue()
        ->and($target->aborted)->toBe(1)
        ->and($target->finished)->toBe(0)
        ->and(lights($screen))->toBe([StageLight::Red, StageLight::Red])
        ->and(details($screen))->toBe(['Wrong password or recovery key.', ''])
        ->and($status->text())->toBe('Wrong password or recovery key.')
        ->and($status->isError())->toBeTrue()
        ->and(renderWidget($screen->build()))->toContain('● Keyring     Wrong password or recovery key.')->toContain('Password or recovery key:');

    typeKeys($screen, 'c');
    expect(details($screen))->toBe(['', '']);
    pressKey($screen, KeyCode::Esc);

    tryToUnlock($screen, 'correct horse');
    expect($target->locked)->toBeFalse();
});

it('shows a failure of a later stage or of the hand-over, and leaves it locked', function (string $where) {
    $target = new FakeLockable;
    $break = function (): never {
        throw new RuntimeException('the disk is full');
    };
    $where === 'stage' ? $target->secondStage = $break : $target->onFinish = $break;
    $screen = lockScreen($target);
    tryToUnlock($screen, 'correct horse');

    expect($target->aborted)->toBe(1)
        ->and($target->locked)->toBeTrue()
        ->and(details($screen))->toBe(['password accepted', 'Could not unlock: the disk is full'])
        ->and(lights($screen))->toBe([StageLight::Green, StageLight::Red]);
})->with(['stage', 'hand-over']);

it('shows a failure before the first stage, and one while giving up', function () {
    $target = new FakeLockable;
    $target->onPlan = fn () => throw new UnlockFailed('No service.');
    $screen = lockScreen($target);
    tryToUnlock($screen, 'correct horse');
    expect(details($screen))->toBe(['No service.', ''])->and($screen->isBusy())->toBeFalse();

    $target->onPlan = null;
    $target->onAbort = fn () => throw new RuntimeException('Could not wipe.');
    tryToUnlock($screen, 'wrong');
    expect(details($screen)[0])->toBe('Wrong password or recovery key. Could not wipe.');
});

it('wraps a long failure under its own column, and the box grows with it', function () {
    $target = new FakeLockable;
    $target->secondStage = fn () => throw new UnlockFailed(trim(str_repeat('words that go on ', 5)).' END');
    $screen = lockScreen($target);
    tryToUnlock($screen, 'correct horse');

    expect(renderWidget($screen->build(), 80, 30))->toContain('END')->toContain('Password or recovery key:');
});

it('goes on when a stage reports that it did not open everything', function () {
    $target = new FakeLockable;
    $target->secondStage = fn (): UnlockResult => new UnlockResult('one space has its own password', StageLight::Red);
    $screen = lockScreen($target, pause: 60.0);
    tryToUnlock($screen, 'correct horse');

    expect($target->locked)->toBeFalse()
        ->and(lights($screen))->toBe([StageLight::Green, StageLight::Red]);
});

it('uses the security key with Enter on an empty field and with Ctrl+K, and says to touch it', function (Closure $press) {
    $target = new FakeLockable(UnlockPolicy::PasswordOrKey);
    $screen = lockScreen($target);
    $press($screen);
    expect($target->attempt)->toBe(['hardware' => true, 'typed' => false, 'pin' => false]);

    $screen->tick();
    expect(renderWidget($screen->build()))->toContain('touch your security key now');

    for ($i = 0; $i < 10 && $screen->isBusy(); $i++) {
        $screen->tick();
    }
    expect($target->locked)->toBeFalse();
})->with([
    'Enter' => [fn (LockScreen $screen) => pressKey($screen, KeyCode::Enter)],
    'Ctrl+K' => [fn (LockScreen $screen) => $screen->handle(ctrlK())],
    'Ctrl+K with something typed' => [function (LockScreen $screen) {
        typeKeys($screen, 'half a pass');
        $screen->handle(ctrlK());
    }],
]);

it('does not use the security key on its own when the policy does not allow it', function (UnlockPolicy $policy) {
    $target = new FakeLockable($policy);
    $status = new StatusMessage;
    $screen = lockScreen($target, $status);

    $screen->handle(ctrlK());
    expect($status->text())->toBe('A security key cannot open it on its own.');
    pressKey($screen, KeyCode::Enter);
    expect($status->text())->toBe('Enter your password or recovery key.')
        ->and($target->attempt)->toBeNull();
})->with([UnlockPolicy::PasswordOnly, UnlockPolicy::PasswordAndKey]);

it('asks for the PIN on the screen, after the password when both are needed', function () {
    $target = new FakeLockable(UnlockPolicy::PasswordAndKey);
    $target->wantsPin = true;
    $status = new StatusMessage;
    $screen = lockScreen($target, $status);
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);

    expect($screen->isBusy())->toBeFalse()
        ->and($screen->hasInput())->toBeTrue('Esc belongs to the PIN step')
        ->and($screen->hint())->toBe('Type the PIN of your security key and press Enter, then touch the key. Esc goes back.')
        ->and(renderWidget($screen->build()))->toContain('PIN of your security key:')->not->toContain('Password or recovery key:');

    pressKey($screen, KeyCode::Enter);
    expect($status->text())->toBe('Type the PIN of your security key.')->and($target->attempt)->toBeNull();

    typeKeys($screen, '4711');
    expect(renderWidget($screen->build()))->toContain('••••|')->not->toContain('4711');

    pressKey($screen, KeyCode::Enter);
    expect($target->attempt)->toBe(['hardware' => false, 'typed' => true, 'pin' => true]);
    for ($i = 0; $i < 10 && $screen->isBusy(); $i++) {
        $screen->tick();
    }
    expect($target->locked)->toBeFalse();
});

it('goes back from the PIN with Esc and forgets the password', function () {
    $target = new FakeLockable(UnlockPolicy::PasswordOrKey);
    $target->wantsPin = true;
    $screen = lockScreen($target);
    $screen->setReason('Locked by you.');
    $screen->handle(ctrlK());
    typeKeys($screen, '47');
    pressKey($screen, KeyCode::Esc);

    expect($screen->hasInput())->toBeFalse()
        ->and($target->attempt)->toBeNull()
        ->and(renderWidget($screen->build()))->toContain('Password or recovery key:')->toContain('Locked by you.');

    $target->policy = UnlockPolicy::PasswordAndKey;
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    pressKey($screen, KeyCode::Esc);
    expect(held($screen))->not->toContain('correct horse');
});

it('gives the hint of the policy, and another while it works', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);

    expect($screen->hint())->toBe('Enter unlocks. Esc twice quits.');
    $target->policy = UnlockPolicy::PasswordOrKey;
    expect($screen->hint())->toBe('Enter unlocks with the password or recovery key. Enter on an empty field (or Ctrl+K) uses your security key. Esc twice quits.');
    $target->policy = UnlockPolicy::PasswordAndKey;
    expect($screen->hint())->toBe('Enter the password (or recovery key). Your security key is asked for next. Esc twice quits.');

    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    expect($screen->hint())->toBe('Unlocking. If your security key blinks, touch it.');
});

it('ignores keys while it works', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    typeKeys($screen, 'more');
    pressKey($screen, KeyCode::Esc);

    expect($screen->isBusy())->toBeTrue()->and($screen->hasInput())->toBeFalse();
});

it('holds nothing that was typed once an attempt ends, and overwrites it', function (string $password, string $pin) {
    Wiped::$hashes = [];
    $target = new FakeLockable(UnlockPolicy::PasswordAndKey);
    $target->wantsPin = true;
    $screen = lockScreen($target);
    typeKeys($screen, $password);
    pressKey($screen, KeyCode::Enter);
    typeKeys($screen, $pin);
    expect(held($screen))->toContain($password)->toContain($pin);
    pressKey($screen, KeyCode::Enter);
    for ($i = 0; $i < 10 && $screen->isBusy(); $i++) {
        $screen->tick();
    }

    expect(held($screen))->not->toContain($password)->not->toContain($pin)
        ->and(Wiped::has($password, 'field'))->toBeTrue()
        ->and(Wiped::has($password, 'attempt'))->toBeTrue()
        ->and(Wiped::has($pin, 'field'))->toBeTrue()
        ->and(Wiped::has($pin, 'attempt'))->toBeTrue();
})->with([
    'opened' => ['correct horse', '4711'],
    'a wrong password' => ['wrong battery', '4711'],
    'a wrong PIN' => ['correct horse', '9988'],
]);

it('gives up a running attempt when it is locked', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    $screen->tick();
    $screen->lock();

    expect($target->aborted)->toBe(1)
        ->and($screen->isBusy())->toBeFalse()
        ->and(lights($screen))->toBe([StageLight::Red, StageLight::Red])
        ->and(held($screen))->not->toContain('correct horse');
});

it('forgets a half typed password when something else opens it', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    typeKeys($screen, 'correct');
    $target->locked = false;
    $screen->tick();

    expect($screen->hasInput())->toBeFalse();
});

it('shows the given reason until the unlock, and the lockable its own after that', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    $screen->setReason('Locked after 30 minutes without activity.');
    expect(renderWidget($screen->build()))->toContain('Locked after 30 minutes without activity.')->not->toContain('Enter the password to open it.');

    tryToUnlock($screen, 'correct horse');
    $target->locked = true;
    $target->reason = 'Locked by the service.';
    expect(renderWidget($screen->build()))->toContain('Locked by the service.')
        ->and(lights($screen))->toBe([StageLight::Red, StageLight::Red]);
});

it('overwrites a field that Esc clears', function () {
    Wiped::$hashes = [];
    $screen = lockScreen(new FakeLockable);
    typeKeys($screen, 'half a password');
    pressKey($screen, KeyCode::Esc);

    expect(Wiped::has('half a password', 'field'))->toBeTrue();
});

it('locks the target also when the screen cannot be drawn again', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    $target->locked = false;
    $target->labels = static fn () => throw new RuntimeException('no labels');

    expect(fn () => $screen->lock())->toThrow(RuntimeException::class, 'no labels')
        ->and($target->locked)->toBeTrue();

    $target->labels = null;
    typeKeys($screen, 'correct horse');
    pressKey($screen, KeyCode::Enter);
    $screen->tick();
    $target->labels = static fn () => throw new RuntimeException('no labels');
    expect(fn () => $screen->lock())->toThrow(RuntimeException::class, 'no labels')
        ->and($target->aborted)->toBe(1)
        ->and(held($screen))->not->toContain('correct horse');
});

it('shows a failure while it asks whether a PIN is needed, and forgets the password', function () {
    $target = new FakeLockable;
    $target->onAsksForPin = static fn () => throw new RuntimeException('the records are gone');
    $screen = lockScreen($target);
    tryToUnlock($screen, 'correct horse');

    expect(details($screen)[0])->toBe('Could not unlock: the records are gone')
        ->and($screen->isBusy())->toBeFalse()
        ->and(held($screen))->not->toContain('correct horse');
});

it('cuts a very long failure, so the field stays in sight', function () {
    $target = new FakeLockable;
    $target->secondStage = fn () => throw new UnlockFailed(str_repeat('a very long story ', 45));
    $target->reason = str_repeat('a very long reason ', 40);
    $screen = lockScreen($target);
    tryToUnlock($screen, 'correct horse');

    expect(renderWidget($screen->build(), 80, 18))->toContain('a very long story')->toContain('…')->toContain('Password or recovery key:')->toContain('╯');
});

it('is never higher than 22 rows, and draws without any stage', function () {
    $target = new FakeLockable;
    $target->labels = fn (): array => array_map(fn (int $number): string => "Stage {$number}", range(1, 40));
    $rows = array_filter(explode("\n", renderWidget(lockScreen($target)->build(), 100, 60)), fn (string $line): bool => trim($line) !== '');
    expect($rows)->toHaveCount(22);

    $target->labels = fn (): array => [];
    expect(renderWidget(lockScreen($target)->build()))->toContain('Password or recovery key:');
});

it('keeps a failure on its stage when something else than a key arrives', function () {
    $screen = lockScreen(new FakeLockable);
    tryToUnlock($screen, 'wrong');
    $screen->handle(new stdClass);

    expect(details($screen)[0])->toBe('Wrong password or recovery key.');
});

it('draws again when the lockable opened without saying so', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    $target->onRefresh = function () use ($target): void {
        $target->locked = false;
    };

    expect($screen->tick())->toBe(TickResult::Redraw);
});

it('draws again when the lockable changed', function () {
    $target = new FakeLockable;
    $screen = lockScreen($target);
    expect($screen->tick())->toBe(TickResult::Idle);
    $target->changed = true;
    expect($screen->tick())->toBe(TickResult::Redraw);
});

it('guards a TabbedViewer: no tabs until the finished stages were shown, and Esc twice quits', function () {
    $target = new FakeLockable;
    $status = new StatusMessage;
    $tab = new class implements Tab
    {
        public function title(): string
        {
            return 'Notes';
        }

        public function build(): Widget
        {
            return ParagraphWidget::fromString('the notes');
        }

        public function handle(object $event): void {}

        public function isEditing(): bool
        {
            return false;
        }

        public function hint(): string
        {
            return '';
        }

        public function tick(): TickResult
        {
            return TickResult::Idle;
        }
    };
    $viewer = new TabbedViewer('Demo', fn (): array => [$tab], $status, lockScreen: lockScreen($target, $status));
    expect(renderWidget($viewer->build()))->toContain('Project Demo is locked')->toContain('Enter unlocks.')->not->toContain('the notes');

    typeKeys($viewer, 'x');
    pressKey($viewer, KeyCode::Esc);
    expect($status->text())->toBeNull();

    typeKeys($viewer, 'correct horse');
    pressKey($viewer, KeyCode::Enter);
    for ($i = 0; $i < 4; $i++) {
        $viewer->tick();
        expect($viewer->showsLockScreen())->toBeTrue();
    }
    $viewer->tick();
    expect(renderWidget($viewer->build()))->toContain('the notes');

    $viewer->handle(CharKeyEvent::new('l', KeyModifiers::CONTROL));
    expect(renderWidget($viewer->build()))->toContain('Locked by you.');

    pressKey($viewer, KeyCode::Esc);
    expect($status->text())->toBe('Press Esc again to quit.');
});
