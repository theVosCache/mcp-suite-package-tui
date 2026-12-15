# Changelog

All notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-16

### Added
- The TUI pieces from mdvrc: `TerminalRunner`, `TabbedViewer`, `Tab`, `TickResult`, `Theme`, `StatusMessage`,
  `TextInput`, `InputPane`, `Form`, `TakesEscape`, `ScrollablePreview`, `MarkdownRenderer`, `Notifier`, `TimingLog`.
- `Lock\LockGate`: the lock in front of a `TabbedViewer` as an interface, so any tool brings its own.
- `TimingLog::defaults()`: the tool's settings prefix and folder.
- `Testing\Keys` and `Testing\Render` for tests without a terminal.
- The building guide (`docs/TUI.md`).

[Unreleased]: https://github.com/theVosCache/mcp-suite-package-tui/compare/0.1.0...HEAD
[0.1.0]: https://github.com/theVosCache/mcp-suite-package-tui/releases/tag/0.1.0
