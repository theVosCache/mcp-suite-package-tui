# CLAUDE.md

## What this is
`thevoscache/mcp-suite-tui`, the TUI package of the mcp-suite (`../../`, the workspace repository
`theVosCache/mcp-suite-workspace`). Its plan is `../../docs/packages/plan/packages.md` and its build plan
`../../docs/packages/build_plan/packages/phase-3-tui.md`. The suite's rules are in `../../docs/code_standards.md`.

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages.
- Short, plain answers. Say what was verified and what was not.
- A package never knows a tool: no tool names, paths or methods in `src/`. Everything tool-specific comes from
  `Tool` or an interface the tool binds.

## Commands
- `./vendor/bin/pest` must pass before anything is reported as done (CI runs it on PHP 8.3, 8.4 and 8.5).
- `./vendor/bin/pint` formats; CI runs `pint --test`.

## Conventions
- PHP 8.3 to 8.5: `config.platform.php` is 8.3.0; no 8.4-only language features. `declare(strict_types=1)` in every
  file (a test checks it).
- No framework (no Illuminate) and no other package of the suite (a test checks it).
- The guide is `docs/TUI.md`; keep it true when a piece changes.
- Only the 16 ANSI colours, through `Theme`.
- Tests drive screens with `pressKey()` / `typeKeys()` and read them with `renderWidget()` (`Testing\Keys`,
  `Testing\Render`); a new screen is also run once in a real terminal.
- Releases: move `[Unreleased]` in `CHANGELOG.md` to a version section, commit, tag (`0.2.0`); the release workflow
  publishes it.
