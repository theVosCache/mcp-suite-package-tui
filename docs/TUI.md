# Building TUI screens with the mcp-suite TUI package

The reusable TUI pieces of mdvrc (`mdvrc-v2/app/Tui`, ported there from the old mdvrc) live in this package:

| Class | What it does |
|---|---|
| `TerminalRunner` | Owns the fullscreen terminal and the event loop (resize, batched keys, mouse wheel, signals, `suspend()` for prompts that need the normal screen). Always restores the terminal. |
| `TabbedViewer` + `Tab` | Tab bar, active tab and status line. Tab/Shift+Tab switch, Esc twice quits, Ctrl+T toggles the timing log. A tab that `isEditing()` gets Esc and Tab itself. |
| `Lock\LockGate` | A lock in front of `TabbedViewer` (a tool brings its own, such as mdvrc's lock screen): Esc and Ctrl+L lock, the idle lock, no tabs while locked, the tabs built anew at every unlock. A gate that locks only part stays open and names what it locked (`partlyLocked()`). |
| `Lock\LockScreen` + `Lock\Lockable` | A ready `LockGate`: a box with a masked field and the stages of an unlock as traffic lights, for a password, a recovery key or a security key with its PIN. The app gives a `Lockable`. Guide: [lock_screen.md](lock_screen.md). |
| `TickResult` | What a tick or key asks for: `Idle`, `Redraw`, `Quit`. |
| `Theme` | Panes, colours (16 ANSI only), text, overlays and confirm buttons. |
| `TextInput`, `InputPane` | Single and multi-line text fields with caret, selection and masking; a pane that scrolls around the caret. |
| `Form` | A small form of text, hidden (password) and yes/no fields with Tab/Enter/Esc/Ctrl+S. |
| `ListTab` | A tab to extend: a list on the left, the chosen item on the right, both scrolling, with a form and a question (`openForm()`, `ask()`). A tool gives `items()`, `detail()`, the titles, `keys()` and `refresh()`. |
| `Bar` | A row of labels with one chosen (a filter with counts). `Bar::stack($body, $framesFrom, ...$bars)` draws bars above a tab's content; the tab handles the keys. `$framesFrom` is the height of the tab's area, 6 lines less than the window. |
| `CardList` | Cards under each other with one chosen, or a line for each item where there is little room. Keep the object: it remembers the scroll position. |
| `TextFit` | Cut and wrap text in columns, and a line with something at its right end. |
| `StatusMessage` | Status text that clears itself after 3 seconds. |
| `MarkdownRenderer`, `ScrollablePreview` | Markdown as styled, wrapped lines; a preview that scrolls with PgUp/PgDn/Home/End and the wheel. |
| `Notifier` | Terminal bell, plus an iTerm2 notification. |
| `TimingLog` | Opt-in timing log for a slow screen (`<PREFIX>_TIMING_LOG`, Ctrl+T or `kill -USR1 <pid>`); the tool sets its prefix and folder with `TimingLog::defaults('MCP_SUITE', $home)`. |
| `Testing\Keys`, `Testing\Render` | Drive a screen with key events and render it into a buffer, without a terminal. |

A screen with tabs:

```php
if (! TerminalRunner::isInteractive()) {
    $this->error('The interface requires an interactive terminal.');

    return self::FAILURE;
}

TimingLog::defaults('MCP_SUITE', $home->path);
(new TabbedViewer('mcp-suite', fn (): array => [new SessionsTab($backend), new ServersTab($backend)], timing: TimingLog::fromEnvironment()))
    ->run(new TerminalRunner);
```

A screen talks to its tool's service through a small backend class of the tool's own; this package knows no tool.

The rest of this document is the old guide. Section 2 shows the loop that `TerminalRunner` now owns; read it to understand the runner, not to copy it. Examples it names are in the old repository's git at commit `1017671`.

Library: `php-tui/php-tui` ^0.2.1 (widgets and display) on top of `php-tui/term` (raw terminal, key events).

## 1. Four parts per screen

| Part | Class | Rule |
|---|---|---|
| Service | `FooService` | Business rules and persistence. No terminal code. |
| State | `FooState` | Plain object: mode, selection, form buffers, status text. No I/O. |
| Renderer | `FooRenderer` | `build(state, data): Widget`. Pure, so it can be unit tested. |
| Command | `FooCommand` | Owns the terminal and the event loop. Maps keys to state and service calls. |

## 2. Terminal setup and loop

```php
if (! function_exists('stream_isatty') || ! stream_isatty(STDIN) || ! stream_isatty(STDOUT)) {
    $this->error('The interface requires an interactive terminal.');
    return self::FAILURE;
}

// Force stty for the size. The default provider prefers the LINES/COLUMNS env vars,
// which are fixed at launch and never change on resize.
$terminal = Terminal::new(infoProvider: SizeFromSttyProvider::new());
$displayBuilder = DisplayBuilder::default(PhpTermBackend::new($terminal))->fullscreen();
$display = $displayBuilder->build();
$terminal->enableRawMode();
$terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide());

try {
    $needsRedraw = true;
    $lastSize = $terminal->info(Size::class);
    $lastSizeCheck = microtime(true);

    while (true) {
        // Resize: poll about 4 times a second, then clear everything and rebuild the display.
        if (microtime(true) - $lastSizeCheck >= 0.25) {
            $size = $terminal->info(Size::class);
            $lastSizeCheck = microtime(true);
            if ($size != $lastSize) {
                $lastSize = $size;
                $terminal->execute(Actions::clear(ClearType::All));
                $display = $displayBuilder->build();
                $needsRedraw = true;
            }
        }

        if ($state->clearExpiredStatus()) {
            $needsRedraw = true;
        }

        if ($needsRedraw) {
            $display->draw($renderer->build($state, $data));
            $needsRedraw = false;
        }

        $event = $terminal->events()->next();
        if ($event === null) {
            usleep(10_000);   // idle: avoid burning a core
            continue;
        }

        if ($this->handleEvent($event, $state /* ... */)) {
            break;            // handler returns true to quit
        }
        $needsRedraw = true;
    }
} finally {
    $display->clear();
    $terminal->execute(Actions::cursorShow(), Actions::alternateScreenDisable(), Actions::reset());
    $terminal->disableRawMode();   // always restore the terminal, even on exceptions
}
```

Things that went wrong before, and are easy to repeat:
- **Resize.** The default size provider uses `LINES` and `COLUMNS` and never updates. Always pass `SizeFromSttyProvider`. A clear on resize only clears the new viewport, so do `Actions::clear(ClearType::All)` yourself.
- **Redraw only when needed.** Drawing every 10ms is wasteful and flickers. Set `$needsRedraw` after any event, status expiry or resize.
- **Always restore the terminal** in `finally`.
- **iTerm2 scrollback.** The setting "Save lines to scrollback in alternate screen mode" keeps frames in scrollback. It is a user setting, not a bug in the app.

## 3. Key events

```php
use PhpTui\Term\Event\CharKeyEvent;   // printable keys: $event->char, $event->modifiers
use PhpTui\Term\Event\CodedKeyEvent;  // $event->code is a KeyCode: Enter, Esc, Tab, BackTab, Up, Down, Left, Right,
                                      // Backspace, Delete, ...
use PhpTui\Term\KeyModifiers;         // ($event->modifiers & KeyModifiers::CONTROL) !== 0 for Ctrl+S
use PhpTui\Term\Event\TerminalResizedEvent; // exists, but delivery is unreliable; poll the size instead
```

The pattern is one `handleEvent()` that checks global keys first (`Esc`, `Tab`), then dispatches on `$state->mode` to a small handler per mode (browse, prompt, confirm, grabbed). Keep the mode as a string constant on the state.

## 4. Text input

Laravel Prompts cannot run inside a fullscreen TUI, so text fields are hand-written on the state object:

```php
public string $prompt = '';
public int $promptCursor = 0;

public function append(string $v): void { /* insert at cursor with mb_substr, advance cursor */ }
public function backspace(): void { /* remove char before cursor */ }
public function delete(): void { /* remove char at cursor */ }
public function moveCursor(int $offset): void { $this->promptCursor = max(0, min(mb_strlen($this->prompt), $this->promptCursor + $offset)); }
```

Always use `mb_*` functions. The cursor is drawn by inserting a literal `|` into the displayed string. Multi-line fields (snippet content) also need vertical cursor movement, indent and unindent. A reusable `TextInput` class would remove the copies that existed in three states.

## 5. Building the widget tree

Everything is composed from php-tui core widgets (`PhpTui\Tui\Extension\Core\Widget\*`).

```php
GridWidget::default()
    ->direction(Direction::Vertical)
    ->constraints(Constraint::length(3), Constraint::min(8), Constraint::length(3), Constraint::length(3))
    ->widgets($tabs, $columnsGrid, $actionsPane, $statusPane);
```

Defaults that gave the app its look:
- `pane($title, $widget)`: `BlockWidget::default()->borders(Borders::ALL)->borderType(BorderType::Rounded)->titles(Title::fromString($title))->borderStyle(Style::default()->fg(AnsiColor::DarkGray))->padding(Padding::horizontal(1))->widget($widget)`
- Selection: `Style::default()->fg(AnsiColor::Black)->bg(AnsiColor::LightCyan)->addModifier(Modifier::BOLD)`
- Muted text: `fg(AnsiColor::DarkGray)` plus `Modifier::DIM`
- Status text: `fg(AnsiColor::LightYellow)` plus bold
- Badges: blocked is `White` on `Red`, done is `Black` on `LightGreen`
- Use the 16 ANSI colours (`AnsiColor`) so the app follows the terminal theme. No RGB.
- Wrapping: `Wrap::Character` for status and dialogs, `Wrap::Word` for prose such as Jira content.
- Lists: `ListWidget::default()->items(...$listItems)->select($index)->highlightSymbol('> ')->highlightStyle($sel)`. Show `(empty)` when there are no rows. `ListItem::new(Text::fromLine(Line::fromSpans(...$spans)))` gives mixed styling per row.
- Tabs: `TabsWidget::fromTitles(Line::fromString('A'), ...)->select($i)->highlightStyle($sel)`.
- Other widgets used: `TableWidget` with `TableRow` and `TableCell`, `ScrollbarWidget` with `ScrollbarState`, `ParagraphWidget::fromString/fromSpans/fromLines`.
- Mark the active pane in its title (`' *'`, or `' * GRABBED'`) because colour alone is not enough.

### Dialogs and overlays
Compose the main widget with a dialog using `CompositeWidget::fromWidgets($main, $dialog)`.
The dialog is a `BufferWidget::new(fn (BufferContext $c) => ...)`. It first fills its rectangle with spaces in an opaque style (`putString(Position::at(x, y), str_repeat(' ', $w), $bg, $w)`), because otherwise the screen underneath shows through. Then it draws a pane into that area (`$c->draw($widget, $area)`). Width was `min(72, max(34, areaWidth - 4))` and the dialog was centered.
Confirm buttons were plain text, `[ Cancel ]` versus `  Cancel  `, with the selected one in brackets and left and right toggling.

## 6. Status line
`setStatus($text)` stores the text and `microtime(true) + 3`. `clearExpiredStatus()` returns true when it just cleared the text, which is the signal to redraw.

## 7. Testing without a terminal

Handlers and renderers are testable because state and rendering are separate from the terminal:

```php
// Call a private handler with a synthetic key.
$handle = new ReflectionMethod(FooCommand::class, 'handleEvent');
$handle->invoke(new FooCommand, CharKeyEvent::new('n'), /* ...args */);
expect($state->mode)->toBe(FooState::MODE_PROMPT);

// Render to a buffer and assert on text.
$buffer = Buffer::empty(Area::fromScalars(0, 0, 110, 30));
(new AggregateWidgetRenderer((new CoreExtension)->widgetRenderers()))
    ->render(new NullWidgetRenderer, $widget, $buffer, Area::fromScalars(0, 0, 110, 30));
expect($buffer->toString())->toContain('Expected text');
```

Test at 110x30 for the normal layout and about 80 columns to catch wrapping problems. The command itself should fail fast when not on a TTY, which is a one-line test: `$this->artisan('foo')->expectsOutputToContain('interactive terminal')->assertFailed()`.

## 8. Behaviors worth keeping
- Arrow keys move the selection. `Enter` grabs and releases an item, and while grabbed the arrows move it (left and right change column, up and down reorder). `Esc` releases, cancels or quits depending on the current mode.
- `n` new, `e` edit, `d` toggle done, `Delete` delete (with confirmation). Destructive actions always get a confirm dialog that defaults to Cancel.
- Tabs switch with `Tab`.
- Screens that show external data (kanban) can auto-refresh. Use a timeout-based event wait and refresh every 15 seconds.
- Read-only states (Work scrum on weekends) should still render and show a status message instead of failing.
