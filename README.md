# mcp-suite TUI

`thevoscache/mcp-suite-tui`: the common parts for building a terminal screen of an mcp-suite tool on php-tui, so
every tool's screens look and behave the same. Taken from mdvrc's `app/Tui`. Uses no framework and no other package
of the suite. Part of the mcp-suite workspace (`theVosCache/mcp-suite-workspace`, plan in its
`docs/packages/plan/packages.md`).

The building guide is [docs/TUI.md](docs/TUI.md): the pieces, a screen with tabs, the loop, keys, text input, the
widget tree, the status line and testing without a terminal. An app that puts a lock in front of its screen reads
[docs/lock_screen.md](docs/lock_screen.md): the contract, and how to keep and change the secret.

## Testing a screen

```php
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

Keys::type($viewer, 'hello');
Keys::press($viewer, KeyCode::Enter);
expect(Render::text($viewer->build(), 110, 30))->toContain('hello');
```

Test at 110x30, and about 80 wide for wrapping; run a new screen once in a real terminal too.

## Develop

```bash
composer install
./vendor/bin/pest
./vendor/bin/pint
```

Tests run on PHP 8.3, 8.4 and 8.5 (CI). php-tui 0.2 itself raises one deprecation on PHP 8.4 and later
(`Terminal::new()`); it is php-tui's, not this package's.

## License

MIT, see [LICENSE](LICENSE).
