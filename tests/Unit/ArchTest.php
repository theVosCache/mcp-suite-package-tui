<?php

declare(strict_types=1);

arch('every class uses strict types')
    ->expect('TheVosCache\McpSuite\Tui')
    ->toUseStrictTypes();

arch('no debugging left behind')
    ->expect(['dd', 'dump', 'var_dump', 'ray'])
    ->not->toBeUsed();

it('has strict types in every PHP file, tests included', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2), FilesystemIterator::SKIP_DOTS));
    $missing = [];
    foreach ($files as $file) {
        $path = $file->getPathname();
        if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/')) {
            continue;
        }
        if (! str_contains((string) file_get_contents($path), 'declare(strict_types=1);')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([]);
});

arch('the TUI package uses no framework and no other package of the suite')
    ->expect('TheVosCache\McpSuite\Tui')
    ->not->toUse(['Illuminate', 'TheVosCache\McpSuite\Service', 'TheVosCache\McpSuite\Common']);

it('draws only with the 16 ANSI colours, never RGB', function () {
    foreach ([...glob(dirname(__DIR__, 2).'/src/*.php'), ...glob(dirname(__DIR__, 2).'/src/*/*.php')] as $file) {
        expect((string) file_get_contents($file))->not->toMatch('/RgbColor|LinearGradient|Color::rgb|fromRgb|fromHex/');
    }
});
