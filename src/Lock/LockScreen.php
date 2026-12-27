<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui\Lock;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TextInput;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;
use Throwable;

/**
 * The lock screen of a TabbedViewer, for anything that opens with a password, a recovery key or a security key: a
 * centred box with one field and the stages of an unlock as traffic lights. The stages run one per tick, so each
 * colour is drawn before the next piece of work starts. What was typed is wiped when an attempt ends.
 */
final class LockScreen implements LockGate
{
    private const MODE_INPUT = 'input';

    private const MODE_PIN = 'pin';

    private const MODE_RUNNING = 'running';

    private const MODE_FINISHING = 'finishing';

    private const MAX_HEIGHT = 22;

    /** Rows the reason or one stage's result may take, so the field stays in sight. The status line has the start too. */
    private const MAX_ROWS = 3;

    private TextInput $input;

    private TextInput $pinInput;

    /** What was typed, from Enter until the attempt ends. */
    private ?string $typed = null;

    private ?string $pin = null;

    private bool $hardware = false;

    private string $mode = self::MODE_INPUT;

    /**
     * @var list<array{label: string, light: StageLight, detail: string}>
     */
    private array $stages = [];

    private ?UnlockPlan $plan = null;

    private int $current = 0;

    private float $finishAt = 0.0;

    private bool $showsFailure = false;

    private ?string $reason = null;

    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (TerminalRunner::suspend())
     * @param  float  $finishPauseSeconds  how long the finished stages stay on screen before it opens
     */
    public function __construct(
        private readonly Lockable $target,
        private readonly StatusMessage $status,
        private readonly Closure $suspend,
        private readonly float $finishPauseSeconds = 0.5,
    ) {
        $this->input = new TextInput(masked: true);
        $this->pinInput = new TextInput(masked: true);
        $this->resetStages();
    }

    public function isProtected(): bool
    {
        return $this->target->isProtected();
    }

    public function isLocked(): bool
    {
        return $this->target->isLocked();
    }

    public function lock(): void
    {
        // Whatever goes wrong with the screen itself, the target locks.
        try {
            $this->startOver();
        } finally {
            $this->target->lock();
        }
    }

    public function partlyLocked(): string
    {
        return $this->target->partlyLocked();
    }

    /**
     * True from the moment an unlock starts until the screen has shown its finished stages.
     */
    public function isBusy(): bool
    {
        return $this->mode === self::MODE_RUNNING || $this->mode === self::MODE_FINISHING;
    }

    public function hasInput(): bool
    {
        return $this->input->value() !== '' || $this->mode === self::MODE_PIN;
    }

    public function setReason(string $reason): void
    {
        $this->startOver();
        $this->reason = $reason;
    }

    /**
     * The stages as they are drawn.
     *
     * @return list<array{label: string, light: StageLight, detail: string}>
     */
    public function stages(): array
    {
        return $this->stages;
    }

    public function hint(): string
    {
        if ($this->isBusy()) {
            return 'Unlocking. If your security key blinks, touch it.';
        }

        if ($this->mode === self::MODE_PIN) {
            return 'Type the PIN of your security key and press Enter, then touch the key. Esc goes back.';
        }

        return match ($this->target->policy()) {
            UnlockPolicy::PasswordOrKey => 'Enter unlocks with the password or recovery key. Enter on an empty field (or Ctrl+K) uses your security key. Esc twice quits.',
            UnlockPolicy::PasswordAndKey => 'Enter the password (or recovery key). Your security key is asked for next. Esc twice quits.',
            UnlockPolicy::PasswordOnly => 'Enter unlocks. Esc twice quits.',
        };
    }

    public function build(): Widget
    {
        // Drawn when the width is known: long reasons and errors wrap, and the box grows with them.
        return BufferWidget::new(function (BufferContext $context): void {
            // The box's borders and padding take 4 columns.
            $lines = $this->lines(max(1, intdiv($context->area->width * 70, 100) - 4));

            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::min(1), Constraint::length(min(count($lines) + 2, self::MAX_HEIGHT)), Constraint::min(1))
                ->widgets(
                    Theme::text(''),
                    GridWidget::default()
                        ->direction(Direction::Horizontal)
                        ->constraints(Constraint::percentage(15), Constraint::percentage(70), Constraint::percentage(15))
                        ->widgets(Theme::text(''), Theme::pane('Locked', ParagraphWidget::fromLines(...$lines)), Theme::text('')),
                    Theme::text(''),
                ));
        });
    }

    public function handle(object $event): TickResult
    {
        if ($this->isBusy()) {
            return TickResult::Redraw;
        }

        if ($this->mode === self::MODE_PIN) {
            $this->handlePin($event);

            return TickResult::Redraw;
        }

        if ($event instanceof CharKeyEvent && $event->char === 'k' && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            $this->useSecurityKey();

            return TickResult::Redraw;
        }

        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
            // A first Esc only clears what was typed. Quitting is up to the viewer (Esc twice).
            $this->input->wipe();

            return TickResult::Redraw;
        }

        if ($this->showsFailure && ($event instanceof CharKeyEvent || $event instanceof CodedKeyEvent)) {
            $this->resetStages();
        }

        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Enter) {
            $this->submit();

            return TickResult::Redraw;
        }

        $this->input->handle($event);

        return TickResult::Redraw;
    }

    /**
     * Does one piece of an unlock that is under way: first show the stage as working, then do its work.
     */
    public function tick(): TickResult
    {
        if ($this->mode === self::MODE_RUNNING) {
            $this->advance();
            if ($this->mode !== self::MODE_RUNNING) {
                // Here, and not where the stage failed: by now the exception, which can hold what was typed, is gone.
                $this->forgetTyped();
            }

            return TickResult::Redraw;
        }

        $result = $this->target->refresh() ? TickResult::Redraw : TickResult::Idle;

        if ($this->mode === self::MODE_FINISHING) {
            if (microtime(true) < $this->finishAt) {
                return $result;
            }
            // From here a lock that comes from outside this screen starts from red, with the lockable's own reason.
            $this->startOver();

            return TickResult::Redraw;
        }

        if (! $this->target->isLocked()) {
            // Something else opened it: nothing typed here may wait for the next lock.
            $this->startOver();

            return TickResult::Redraw;
        }

        return $result;
    }

    private function advance(): void
    {
        $plan = $this->plan;
        if ($plan === null) {
            $this->mode = self::MODE_INPUT;

            return;
        }

        $index = $this->current;

        try {
            if (isset($plan->steps[$index])) {
                if ($this->stages[$index]['light'] === StageLight::Red) {
                    $this->stages[$index]['light'] = StageLight::Yellow;
                    if ($index === 0 && $plan->needsTouch) {
                        // Drawn before the key is asked, because waiting for the touch holds the screen.
                        $this->stages[$index]['detail'] = 'touch your security key now';
                    }

                    return;
                }

                $outcome = ($plan->steps[$index]->run)();
                $outcome = is_string($outcome) ? new UnlockResult($outcome) : $outcome;
                $this->stages[$index]['light'] = $outcome->light;
                $this->stages[$index]['detail'] = $outcome->detail;
                $this->current++;
            }

            if ($this->current < count($plan->steps)) {
                return;
            }

            $plan->finish();
        } catch (Throwable $problem) {
            $this->fail($index, $problem);

            return;
        }

        $this->plan = null;
        $this->mode = self::MODE_FINISHING;
        $this->finishAt = microtime(true) + $this->finishPauseSeconds;
    }

    private function submit(): void
    {
        if ($this->input->value() !== '') {
            $this->begin(false);

            return;
        }

        // Nothing typed: where a security key can open it on its own, that is what Enter means.
        if ($this->target->policy() === UnlockPolicy::PasswordOrKey) {
            $this->begin(true);

            return;
        }

        $this->status->set('Enter your password or recovery key.', true);
    }

    private function useSecurityKey(): void
    {
        if ($this->target->policy() !== UnlockPolicy::PasswordOrKey) {
            $this->status->set('A security key cannot open it on its own.', true);

            return;
        }

        $this->begin(true);
    }

    /**
     * Starts an attempt, first asking for the security key's PIN when the lockable says to.
     */
    private function begin(bool $hardware): void
    {
        $this->resetStages();
        $this->typed = $hardware ? null : $this->input->value();
        $this->hardware = $hardware;
        $this->input->wipe();

        try {
            $asksForPin = $this->target->asksForPin($this->typed, $hardware);
        } catch (Throwable $problem) {
            $this->fail(0, $problem);
            unset($problem);
            $this->forgetTyped();

            return;
        }

        $asksForPin ? $this->mode = self::MODE_PIN : $this->start();
    }

    private function handlePin(object $event): void
    {
        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
            $this->startOver(keepReason: true);

            return;
        }

        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Enter) {
            if ($this->pinInput->value() === '') {
                $this->status->set('Type the PIN of your security key.', true);

                return;
            }

            $this->pin = $this->pinInput->value();
            $this->pinInput->wipe();
            $this->start();

            return;
        }

        $this->pinInput->handle($event);
    }

    private function start(): void
    {
        $this->current = 0;
        $this->mode = self::MODE_RUNNING;

        try {
            $this->plan = $this->target->plan($this->typed, $this->hardware, $this->suspend, $this->pin);
            $this->stages = $this->redStages(array_map(fn (UnlockStep $step): string => $step->label, $this->plan->steps));
        } catch (Throwable $problem) {
            $this->fail(0, $problem);
            unset($problem);
            $this->forgetTyped();
        }
    }

    private function fail(int $index, Throwable $problem): void
    {
        $message = $problem instanceof UnlockFailed ? $problem->getMessage() : 'Could not unlock: '.$problem->getMessage();

        try {
            $this->plan?->abort();
        } catch (Throwable $second) {
            $message .= ' '.$second->getMessage();
        }

        $this->plan = null;
        $this->mode = self::MODE_INPUT;
        $index = min($index, count($this->stages) - 1);
        if ($index >= 0) {
            $this->stages[$index]['light'] = StageLight::Red;
            $this->stages[$index]['detail'] = $message;
        }
        $this->showsFailure = true;
        $this->status->set($message, true);
    }

    /**
     * Back to an empty field and red stages, whatever was going on.
     */
    private function startOver(bool $keepReason = false): void
    {
        $plan = $this->plan;
        $this->plan = null;
        $this->mode = self::MODE_INPUT;

        try {
            $plan?->abort();
        } catch (Throwable $problem) {
            $this->status->set($problem->getMessage(), true);
            unset($problem);
        }
        unset($plan);
        $this->input->wipe();
        $this->forgetTyped();

        if (! $keepReason) {
            $this->reason = null;
        }
        // Last, because it asks the lockable: by now everything is wiped.
        $this->resetStages();
    }

    /**
     * Wipes the password and the PIN of an attempt. Call it after the plan is gone, because PHP only overwrites text
     * that nothing else still holds.
     */
    private function forgetTyped(): void
    {
        $this->pinInput->wipe();
        $this->hardware = false;
        if ($this->typed !== null) {
            sodium_memzero($this->typed);
        }
        if ($this->pin !== null) {
            sodium_memzero($this->pin);
        }
        $this->typed = $this->pin = null;
    }

    private function resetStages(): void
    {
        $this->stages = $this->redStages($this->target->labels());
        $this->showsFailure = false;
    }

    /**
     * @param  list<string>  $labels
     * @return list<array{label: string, light: StageLight, detail: string}>
     */
    private function redStages(array $labels): array
    {
        return array_map(fn (string $label): array => ['label' => $label, 'light' => StageLight::Red, 'detail' => ''], $labels);
    }

    /**
     * @return list<Line>
     */
    private function lines(int $width): array
    {
        $text = new MarkdownRenderer;
        $lines = [
            ...$text->plain($this->target->name().' is locked', $width),
            Line::fromString(''),
            ...$this->rows($text->plain($this->reason ?? $this->target->reason(), $width)),
            Line::fromString(''),
        ];

        // Pad to the longest label, so a long one does not run into its result.
        $column = max([12, ...array_map(fn (array $stage): int => mb_strwidth($stage['label']) + 2, $this->stages)]);

        foreach ($this->stages as $stage) {
            $style = $stage['light'] === StageLight::Red ? Theme::danger() : Theme::muted();
            foreach ($this->rows($text->plain($stage['detail'], max(10, $width - $column - 2), $style)) as $row => $detail) {
                $lines[] = $row === 0
                    ? Line::fromSpans(Span::styled('● ', $this->colour($stage['light'])), Span::fromString($stage['label'].str_repeat(' ', $column - mb_strwidth($stage['label']))), ...$detail->spans)
                    : Line::fromSpans(Span::fromString(str_repeat(' ', $column + 2)), ...$detail->spans);
            }
        }

        $lines[] = Line::fromString('');
        if ($this->isBusy()) {
            $lines[] = Line::fromSpans(Span::styled('Unlocking...', Theme::muted()));
        } elseif ($this->mode === self::MODE_PIN) {
            $lines[] = Line::fromString('PIN of your security key:');
            $lines[] = Line::fromString($this->pinInput->viewport(true, $width, 1));
        } else {
            $lines[] = Line::fromString('Password or recovery key:');
            $lines[] = Line::fromString($this->input->viewport(true, $width, 1));
        }

        return $lines;
    }

    /**
     * At most MAX_ROWS of wrapped text, with a mark where it was cut.
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private function rows(array $lines): array
    {
        if (count($lines) <= self::MAX_ROWS) {
            return $lines;
        }

        return [...array_slice($lines, 0, self::MAX_ROWS - 1), Line::fromSpans(Span::styled('…', Theme::muted()))];
    }

    private function colour(StageLight $light): Style
    {
        return Style::default()->fg(match ($light) {
            StageLight::Red => AnsiColor::LightRed,
            StageLight::Yellow => AnsiColor::LightYellow,
            StageLight::Green => AnsiColor::LightGreen,
        });
    }
}
