<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\TabsWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Lock\LockGate;

/**
 * The tabbed frame of a fullscreen screen: tab bar, the active tab and a status line. Ported from the old
 * ProjectViewer; its lock screen is optional, so any screen can use it.
 *
 * Tab and Shift+Tab switch tabs, Esc twice in a row quits and Ctrl+T switches the timing log on and off. With a lock
 * screen whose target is protected: Esc and Ctrl+L lock, the screen locks itself after the idle time, and while it
 * is locked there are no tabs at all; they are built again, from fresh data, at every unlock.
 */
final class TabbedViewer
{
    /**
     * How long a first Esc waits for a second one. Matches how long the hint stays on screen.
     */
    private const QUIT_WINDOW_SECONDS = 3.0;

    /**
     * @var list<Tab>
     */
    private array $tabs = [];

    private int $active = 0;

    private float $quitArmedUntil = 0.0;

    private bool $quitRequested = false;

    private float $lastInputAt;

    private bool $lockScreenShown = false;

    /**
     * @param  string|(Closure(): string)  $title  a closure when the title can change while it is open (a rename)
     * @param  Closure(): list<Tab>  $makeTabs  builds the tabs; called again by rebuildTabs() and at every unlock
     * @param  int  $idleLockSeconds  lock after this long without input (0: never)
     * @param  (Closure(): float)|null  $lastActivity  when something else last counted as activity (an AI call), as a timestamp
     * @param  string|(Closure(): string)  $rightTitle  drawn at the right of the tab bar (a closure when it can change);
     *                                                  nothing when empty, and never on the lock screen
     */
    public function __construct(
        private readonly string|Closure $title,
        private readonly Closure $makeTabs,
        private readonly StatusMessage $status = new StatusMessage,
        private readonly ?TimingLog $timing = null,
        private readonly ?LockGate $lockScreen = null,
        private readonly int $idleLockSeconds = 0,
        private readonly ?Closure $lastActivity = null,
        private readonly string|Closure $rightTitle = '',
    ) {
        $this->lastInputAt = microtime(true);
        $this->lockScreenShown = $this->showsLockScreen();

        if (! $this->lockScreenShown) {
            $this->rebuildTabs();
        }
    }

    /**
     * Run the viewer fullscreen until it quits.
     */
    public function run(TerminalRunner $runner): void
    {
        $runner->run(
            fn (): Widget => $this->build(),
            fn (object $event): TickResult => $this->handle($event),
            fn (): TickResult => $this->tick(),
            $this->timing,
        );
    }

    public function activeTab(): Tab
    {
        return $this->tabs[$this->active];
    }

    public function activeIndex(): int
    {
        return $this->active;
    }

    public function status(): StatusMessage
    {
        return $this->status;
    }

    public function lockScreen(): ?LockGate
    {
        return $this->lockScreen;
    }

    /**
     * True while the lock screen is up, which includes the short moment after an unlock has finished.
     */
    public function showsLockScreen(): bool
    {
        return $this->lockScreen !== null
            && ($this->lockScreen->isLocked() || $this->lockScreen->isBusy());
    }

    /**
     * Build the tabs again from fresh data, keeping the active position where possible.
     */
    public function rebuildTabs(): void
    {
        $this->tabs = ($this->makeTabs)();
        $this->active = min($this->active, max(0, count($this->tabs) - 1));
    }

    /**
     * Lock now: drop every tab (and whatever a form in it held) and show the lock screen.
     */
    public function lock(string $reason): void
    {
        if ($this->lockScreen === null || ! $this->lockScreen->isProtected()) {
            return;
        }

        $this->lockScreen->lock();
        $this->tabs = [];

        // The gate locked only part of what it protects: it stays open, so the tabs are built again at once, without
        // what was locked, and the gate says what that was.
        if (! $this->lockScreen->isLocked()) {
            $this->rebuildTabs();
            $this->status->set($reason.' '.$this->lockScreen->partlyLocked());

            return;
        }

        $this->lockScreen->setReason($reason);
        $this->lockScreenShown = true;
    }

    /**
     * For a tab that has nothing left to show: the viewer quits at the next tick.
     */
    public function requestQuit(): void
    {
        $this->quitRequested = true;
    }

    public function build(): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::min(8), Constraint::length(3))
            ->widgets($this->showsLockScreen() ? $this->lockScreen->build() : $this->tabbedFrame(), Theme::pane('Status', $this->statusLine()));
    }

    public function handle(object $event): TickResult
    {
        $this->lastInputAt = microtime(true);
        $isEscape = $event instanceof CodedKeyEvent && $event->code === KeyCode::Esc;

        // Ctrl+T switches the timing log on and off, wherever the user is, to look into a viewer that has become slow.
        if ($event instanceof CharKeyEvent && $event->char === 't' && ($event->modifiers & KeyModifiers::CONTROL) !== 0 && $this->timing !== null) {
            $this->timing->toggle();
            $this->showTimingNotice();

            return TickResult::Redraw;
        }

        if ($this->showsLockScreen()) {
            if ($isEscape && ! $this->lockScreen->hasInput() && ! $this->lockScreen->isBusy()) {
                $result = $this->escape();
            } else {
                $this->quitArmedUntil = $isEscape ? $this->quitArmedUntil : 0.0;
                $result = $this->lockScreen->handle($event);
            }

            $this->syncLockScreen();

            return $result;
        }

        $tab = $this->activeTab();

        if ($isEscape && ! $tab->isEditing() && ! ($tab instanceof TakesEscape && $tab->takesEscape())) {
            return $this->escape();
        }

        $this->quitArmedUntil = 0.0;

        if ($event instanceof CharKeyEvent && $event->char === 'l' && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            $this->lockByRequest($tab);

            return TickResult::Redraw;
        }

        if ($event instanceof CodedKeyEvent && ! $tab->isEditing() && in_array($event->code, [KeyCode::Tab, KeyCode::BackTab], true)) {
            $this->active = ($this->active + ($event->code === KeyCode::Tab ? 1 : -1) + count($this->tabs)) % count($this->tabs);

            return TickResult::Redraw;
        }

        $tab->handle($event);

        return $this->quitRequested ? TickResult::Quit : TickResult::Redraw;
    }

    public function tick(): TickResult
    {
        if ($this->quitRequested) {
            return TickResult::Quit;
        }

        $result = $this->status->clearExpired() ? TickResult::Redraw : TickResult::Idle;

        // A signal from another terminal can switch the timing log too, so the screen has to say so.
        if ($this->showTimingNotice()) {
            $result = TickResult::Redraw;
        }

        if ($this->showsLockScreen()) {
            if ($this->lockScreen->tick() === TickResult::Redraw) {
                $result = TickResult::Redraw;
            }

            $this->syncLockScreen();

            return $result;
        }

        foreach ($this->tabs as $tab) {
            if ($tab->tick() === TickResult::Redraw) {
                $result = TickResult::Redraw;
            }
        }

        if ($this->isIdle()) {
            $minutes = max(1, intdiv($this->idleLockSeconds, 60));
            $this->lock('Locked after '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').' without activity.');

            return TickResult::Redraw;
        }

        return $result;
    }

    /**
     * Esc locks what can be locked and asks to be pressed again to quit; with nothing to lock the first Esc only
     * asks. Pressing Esc twice within a moment quits.
     */
    private function escape(): TickResult
    {
        if (microtime(true) < $this->quitArmedUntil) {
            return TickResult::Quit;
        }

        $this->quitArmedUntil = microtime(true) + self::QUIT_WINDOW_SECONDS;

        if ($this->showsLockScreen() || ! $this->canLock()) {
            $this->status->set('Press Esc again to quit.');

            return TickResult::Redraw;
        }

        $this->lock('Locked by you.');
        $this->status->set(($this->lockScreen->isLocked() ? 'Locked.' : 'What was open is locked.').' Press Esc again to quit.');

        return TickResult::Redraw;
    }

    private function lockByRequest(Tab $tab): void
    {
        if (! $this->canLock()) {
            $this->status->set('There is no password, so there is nothing to lock.', true);

            return;
        }

        if ($tab->isEditing()) {
            $this->status->set('Finish or cancel what you are editing before locking.', true);

            return;
        }

        $this->lock('Locked by you.');
    }

    private function canLock(): bool
    {
        return $this->lockScreen !== null && $this->lockScreen->isProtected();
    }

    /**
     * When the lock screen goes away, it was unlocked: build the tabs now, from fresh data.
     */
    private function syncLockScreen(): void
    {
        $shown = $this->showsLockScreen();

        if ($this->lockScreenShown && ! $shown) {
            $this->rebuildTabs();
            $this->lastInputAt = microtime(true);
        }

        $this->lockScreenShown = $shown;
    }

    /**
     * Whether nothing has happened for the idle time. Other activity (an AI call) counts like a key press.
     */
    private function isIdle(): bool
    {
        if ($this->idleLockSeconds <= 0 || ! $this->canLock()) {
            return false;
        }

        $last = max($this->lastInputAt, $this->lastActivity === null ? 0.0 : ($this->lastActivity)());

        return microtime(true) - $last > $this->idleLockSeconds;
    }

    private function showTimingNotice(): bool
    {
        $notice = $this->timing?->takeNotice();
        if ($notice === null) {
            return false;
        }

        $this->status->set($notice);

        return true;
    }

    private function tabbedFrame(): Widget
    {
        $tabBar = Theme::pane(is_string($this->title) ? $this->title : ($this->title)(), TabsWidget::fromTitles(...array_map(
            fn (Tab $tab): Line => Line::fromString($tab->title()),
            $this->tabs,
        ))->select($this->active)->highlightStyle(Theme::highlight()));
        $tabBar = Theme::withRightTitle($tabBar, is_string($this->rightTitle) ? $this->rightTitle : ($this->rightTitle)());

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(3), Constraint::min(5))
            ->widgets($tabBar, $this->activeTab()->build());
    }

    private function statusLine(): Widget
    {
        $message = $this->status->text();
        if ($message !== null) {
            return Theme::text($message, $this->status->isError() ? Theme::danger() : Theme::notice());
        }

        if ($this->showsLockScreen()) {
            return Theme::text($this->lockScreen->hint(), Theme::muted());
        }

        $tab = $this->activeTab();
        $exit = match (true) {
            $tab instanceof TakesEscape && $tab->takesEscape() => $this->canLock() ? 'Ctrl+L locks.' : '',
            $this->canLock() => 'Esc or Ctrl+L locks. Esc twice quits.',
            default => 'Esc twice quits.',
        };

        return Theme::text($tab->isEditing() || $exit === '' ? $tab->hint() : $tab->hint().' '.$exit, Theme::muted());
    }
}
