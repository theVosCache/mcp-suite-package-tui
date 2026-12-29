# Changelog

All notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

### Changed
- The license is MIT, see `LICENSE`. It was `proprietary`.

## [0.5.0] - 2026-12-27

### Added
- `Lock\LockScreen`: a ready lock screen for `TabbedViewer`, a centred box with one field and the stages of an unlock as
  traffic lights. It takes a password, a recovery key or a security key (Enter on an empty field, or Ctrl+K), and asks
  for the key's PIN on the screen. An app gives it a `Lock\Lockable` with its own check, as a plan of steps. Apps with
  their own `LockGate`, or none, change nothing.
- `TextInput::wipe()`: empties a field and overwrites its text in memory.
- A guide for apps that lock a screen (`docs/lock_screen.md`): the contract, and how to keep and change the secret.

### Changed
- The package needs PHP's `sodium` extension.

## [0.4.0] - 2026-12-24

### Added
- `ListTab`: a tab with a list on the left and the chosen item on the right, with a form, a question before something that
  cannot be undone, an optional pane above it, and scrolling for both sides. Made from the copies in two tools; the list
  now scrolls with the chosen item.

### Changed
- `ScrollablePreview`: `bottom()` right before something else is shown also shows that from its end.

### Fixed
- `ScrollablePreview`: `page()` or the wheel right after `bottom()`, before a draw, no longer ends in an error.

## [0.3.0] - 2026-12-17

### Added
- `TabbedViewer` takes an optional `rightTitle` (a string, or a closure when it can change), drawn at the right of
  the tab bar and kept whole over the left title in a narrow terminal. Nothing is drawn when it is empty, and never on
  the lock screen. `Theme::withRightTitle()` adds such a title to any pane.

## [0.2.0] - 2026-12-16

### Changed
- `LockGate` has a new method, `partlyLocked()`: after a lock that left the gate open, the gate says what it locked.
  `TabbedViewer` no longer shows mdvrc's own text ("The encrypted spaces were locked."). A gate written for 0.1.0
  must add the method.

## [0.1.0] - 2026-12-16

### Added
- The TUI pieces from mdvrc: `TerminalRunner`, `TabbedViewer`, `Tab`, `TickResult`, `Theme`, `StatusMessage`,
  `TextInput`, `InputPane`, `Form`, `TakesEscape`, `ScrollablePreview`, `MarkdownRenderer`, `Notifier`, `TimingLog`.
- `Lock\LockGate`: the lock in front of a `TabbedViewer` as an interface, so any tool brings its own.
- `TimingLog::defaults()`: the tool's settings prefix and folder.
- `Testing\Keys` and `Testing\Render` for tests without a terminal.
- The building guide (`docs/TUI.md`).

[Unreleased]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.5.0...HEAD
[0.5.0]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/theVosCache/mcp-suite-package-tui/releases/tag/0.1.0
