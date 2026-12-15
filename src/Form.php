<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Tui;

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;

/**
 * A small form of single-line fields inside a fullscreen screen: text, hidden text (passwords) and yes/no toggles.
 * Tab and Shift+Tab move between fields, Enter on the last field or Ctrl+S submits, Esc cancels.
 */
final class Form
{
    public const SUBMIT = 'submit';

    public const CANCEL = 'cancel';

    /**
     * @var array<string, array{label: string, input: TextInput|null, secret: bool, toggle: bool, toggleLabels: array{0: string, 1: string}}>
     */
    private array $fields = [];

    /**
     * Choice fields: the options (value => label) and the chosen index.
     *
     * @var array<string, array{options: array<string, string>, index: int}>
     */
    private array $choices = [];

    private int $focus = 0;

    public function __construct(
        public readonly string $title,
        private readonly string $explanation = '',
    ) {}

    public function text(string $key, string $label, string $value = '', ?int $maxLength = null): self
    {
        return $this->add($key, $label, new TextInput($value, maxLength: $maxLength), false);
    }

    public function secret(string $key, string $label): self
    {
        return $this->add($key, $label, new TextInput(masked: true), true);
    }

    /**
     * @param  array{0: string, 1: string}  $labels  what is shown for off and on
     */
    public function toggle(string $key, string $label, bool $value, array $labels = ['[ ] no', '[x] yes']): self
    {
        $this->fields[$key] = ['label' => $label, 'input' => null, 'secret' => false, 'toggle' => $value, 'toggleLabels' => $labels];

        return $this;
    }

    /**
     * One of several options; Left, Right and Space move through them.
     *
     * @param  array<string, string>  $options  value => label
     */
    public function choice(string $key, string $label, array $options, ?string $selected = null): self
    {
        $this->fields[$key] = ['label' => $label, 'input' => null, 'secret' => false, 'toggle' => false, 'toggleLabels' => ['', '']];
        $this->choices[$key] = ['options' => $options, 'index' => max(0, (int) array_search($selected, array_keys($options), true))];

        return $this;
    }

    public function has(string $key): bool
    {
        return isset($this->fields[$key]);
    }

    public function value(string $key): string
    {
        if (isset($this->choices[$key])) {
            return (string) array_keys($this->choices[$key]['options'])[$this->choices[$key]['index']];
        }

        return $this->fields[$key]['input']?->value() ?? '';
    }

    public function isOn(string $key): bool
    {
        return $this->fields[$key]['toggle'];
    }

    public function focused(): string
    {
        return array_keys($this->fields)[$this->focus];
    }

    /**
     * Empty the hidden fields and go back to the first one, after a wrong password for example.
     */
    public function clearSecrets(): void
    {
        foreach ($this->fields as $field) {
            if ($field['secret']) {
                $field['input']?->clear();
            }
        }

        $this->focus = 0;
    }

    public function hint(): string
    {
        return 'Tab next field. Enter on the last field or Ctrl+S continues. Esc cancels.'
            .(array_filter($this->fields, fn (array $field): bool => $field['input'] === null) !== [] ? ' Space or Left/Right changes a choice.' : '');
    }

    /**
     * @return self::SUBMIT|self::CANCEL|null
     */
    public function handle(object $event): ?string
    {
        if ($event instanceof CharKeyEvent && $event->char === 's' && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            return self::SUBMIT;
        }

        $count = count($this->fields);
        $key = $this->focused();

        if ($event instanceof CodedKeyEvent) {
            switch ($event->code) {
                case KeyCode::Esc:
                    return self::CANCEL;
                case KeyCode::Tab:
                case KeyCode::Down:
                    $this->focus = ($this->focus + 1) % $count;

                    return null;
                case KeyCode::BackTab:
                case KeyCode::Up:
                    $this->focus = ($this->focus - 1 + $count) % $count;

                    return null;
                case KeyCode::Enter:
                    if ($this->focus === $count - 1) {
                        return self::SUBMIT;
                    }

                    $this->focus++;

                    return null;
                default:
                    break;
            }
        }

        if ($this->fields[$key]['input'] === null) {
            $step = match (true) {
                $event instanceof CharKeyEvent && $event->char === ' ', $event instanceof CodedKeyEvent && $event->code === KeyCode::Right => 1,
                $event instanceof CodedKeyEvent && $event->code === KeyCode::Left => -1,
                default => 0,
            };

            if ($step !== 0 && isset($this->choices[$key])) {
                $count = count($this->choices[$key]['options']);
                $this->choices[$key]['index'] = ($this->choices[$key]['index'] + $step + $count) % $count;
            } elseif ($step !== 0) {
                $this->fields[$key]['toggle'] = ! $this->fields[$key]['toggle'];
            }

            return null;
        }

        $this->fields[$key]['input']->handle($event);

        return null;
    }

    public function build(): Widget
    {
        $panes = [];
        $constraints = [];
        $index = 0;

        foreach ($this->fields as $key => $field) {
            $focused = $index++ === $this->focus;
            $text = match (true) {
                isset($this->choices[$key]) => $this->renderChoice($key),
                $field['input'] === null => $field['toggleLabels'][(int) $field['toggle']],
                default => $field['input']->render($focused),
            };

            $constraints[] = Constraint::length(3);
            $panes[] = Theme::pane($field['label'].($focused ? ' *' : ''), Theme::text($text, $focused ? null : Theme::muted()));
        }

        $constraints[] = Constraint::min(3);
        $panes[] = Theme::pane($this->title, Theme::text($this->explanation));

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(...$constraints)
            ->widgets(...$panes);
    }

    private function renderChoice(string $key): string
    {
        $labels = array_values($this->choices[$key]['options']);

        return implode('   ', array_map(
            fn (string $label, int $index): string => $index === $this->choices[$key]['index'] ? "[ {$label} ]" : "  {$label}  ",
            $labels,
            array_keys($labels),
        ));
    }

    private function add(string $key, string $label, TextInput $input, bool $secret): self
    {
        $this->fields[$key] = ['label' => $label, 'input' => $input, 'secret' => $secret, 'toggle' => false, 'toggleLabels' => ['', '']];

        return $this;
    }
}
