<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Lock\LockGate;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * A gate that unlocks when "open" is typed and Enter pressed. With $partial, locking it locks only part of what it
 * protects and the gate stays open.
 */
function fakeGate(bool $protected = true, bool $partial = false): LockGate
{
    return new class($protected, $partial) implements LockGate
    {
        public bool $locked = false;

        public string $reason = '';

        public string $typed = '';

        public function __construct(private bool $protected, private bool $partial) {}

        public function isProtected(): bool
        {
            return $this->protected;
        }

        public function isLocked(): bool
        {
            return $this->locked;
        }

        public function lock(): void
        {
            $this->locked = ! $this->partial;
        }

        public function partlyLocked(): string
        {
            return 'The secret part was locked.';
        }

        public function isBusy(): bool
        {
            return false;
        }

        public function hasInput(): bool
        {
            return $this->typed !== '';
        }

        public function setReason(string $reason): void
        {
            $this->reason = $reason;
        }

        public function build(): Widget
        {
            return ParagraphWidget::fromString('LOCKED: '.$this->reason);
        }

        public function handle(object $event): TickResult
        {
            if ($event instanceof CharKeyEvent) {
                $this->typed .= $event->char;
            } elseif ($this->typed === 'open') {
                $this->locked = false;
                $this->typed = '';
            }

            return TickResult::Redraw;
        }

        public function tick(): TickResult
        {
            return TickResult::Idle;
        }

        public function hint(): string
        {
            return 'Type to unlock.';
        }
    };
}

function countingTab(int &$built, bool $editing = false): Tab
{
    return new class($built, $editing) implements Tab
    {
        public function __construct(int &$built, private bool $editing)
        {
            $built++;
        }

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
            return $this->editing;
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
}

it('locks with Ctrl+L, shows only the gate, and builds the tabs anew after the unlock', function () {
    $built = 0;
    $gate = fakeGate();
    $viewer = new TabbedViewer('Demo', function () use (&$built) {
        return [countingTab($built)];
    }, lockScreen: $gate);

    $viewer->handle(CharKeyEvent::new('l', KeyModifiers::CONTROL));

    expect($gate->isLocked())->toBeTrue()
        ->and(renderWidget($viewer->build()))->toContain('LOCKED: Locked by you.')
        ->and(renderWidget($viewer->build()))->not->toContain('the notes');

    typeKeys($viewer, 'open');
    pressKey($viewer, KeyCode::Enter);

    expect($gate->isLocked())->toBeFalse()
        ->and(renderWidget($viewer->build()))->toContain('the notes')
        ->and($built)->toBe(2);
});

it('locks itself after the idle time', function () {
    $built = 0;
    $gate = fakeGate();
    $viewer = new TabbedViewer('Demo', function () use (&$built) {
        return [countingTab($built)];
    }, lockScreen: $gate, idleLockSeconds: 1, lastActivity: fn (): float => microtime(true) - 5);

    $reflection = new ReflectionProperty($viewer, 'lastInputAt');
    $reflection->setValue($viewer, microtime(true) - 5);
    $viewer->tick();

    expect($gate->isLocked())->toBeTrue()
        ->and(renderWidget($viewer->build()))->toContain('LOCKED');
});

it('does not lock while something is being edited', function () {
    $built = 0;
    $gate = fakeGate();
    $status = new StatusMessage;
    $viewer = new TabbedViewer('Demo', function () use (&$built) {
        return [countingTab($built, editing: true)];
    }, status: $status, lockScreen: $gate);

    $viewer->handle(CharKeyEvent::new('l', KeyModifiers::CONTROL));

    expect($gate->isLocked())->toBeFalse()
        ->and($status->text())->toContain('Finish or cancel');
});

it('has nothing to lock without protection, and says so', function () {
    $built = 0;
    $status = new StatusMessage;
    $viewer = new TabbedViewer('Demo', function () use (&$built) {
        return [countingTab($built)];
    }, status: $status, lockScreen: fakeGate(protected: false));

    $viewer->handle(CharKeyEvent::new('l', KeyModifiers::CONTROL));

    expect($status->text())->toContain('nothing to lock');
});

it('stays open when the gate locks only part, and says what the gate locked', function () {
    $built = 0;
    $status = new StatusMessage;
    $viewer = new TabbedViewer('Demo', function () use (&$built) {
        return [countingTab($built)];
    }, status: $status, lockScreen: fakeGate(partial: true));

    $viewer->handle(CharKeyEvent::new('l', KeyModifiers::CONTROL));

    expect(renderWidget($viewer->build()))->toContain('the notes')
        ->and($built)->toBe(2)
        ->and($status->text())->toBe('Locked by you. The secret part was locked.');
});
