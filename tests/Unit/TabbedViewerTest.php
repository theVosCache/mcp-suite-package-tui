<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;
use TheVosCache\McpSuite\Tui\TimingLog;

function fakeTab(string $title): Tab
{
    return new class($title) implements Tab
    {
        public bool $editing = false;

        public array $keys = [];

        public TickResult $nextTick = TickResult::Idle;

        public function __construct(private string $name) {}

        public function title(): string
        {
            return $this->name;
        }

        public function build(): Widget
        {
            return Theme::text("Inside {$this->name}");
        }

        public function handle(object $event): void
        {
            $this->keys[] = $event;
        }

        public function isEditing(): bool
        {
            return $this->editing;
        }

        public function hint(): string
        {
            return "{$this->name} keys.";
        }

        public function tick(): TickResult
        {
            return $this->nextTick;
        }
    };
}

beforeEach(function () {
    $this->tabs = [fakeTab('One'), fakeTab('Two'), fakeTab('Three')];
    $this->viewer = new TabbedViewer('mdvrc / test', fn () => $this->tabs);
});

it('shows the title, the tabs, the active tab and its hint', function () {
    $screen = renderWidget($this->viewer->build());

    expect($screen)->toContain('mdvrc / test')->toContain('One')->toContain('Three')
        ->toContain('Inside One')->toContain('One keys. Esc twice quits.');
});

it('switches tabs with Tab and Shift+Tab and wraps around', function () {
    pressKey($this->viewer, KeyCode::Tab);
    expect($this->viewer->activeTab()->title())->toBe('Two');

    pressKey($this->viewer, KeyCode::Tab, 2);
    expect($this->viewer->activeTab()->title())->toBe('One');

    pressKey($this->viewer, KeyCode::BackTab);
    expect($this->viewer->activeTab()->title())->toBe('Three');
});

it('passes other keys to the active tab', function () {
    typeKeys($this->viewer, 'ab');

    expect($this->tabs[0]->keys)->toHaveCount(2)->and($this->tabs[1]->keys)->toBe([]);
});

it('quits on Esc twice, and a key in between cancels it', function () {
    expect($this->viewer->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Redraw)
        ->and($this->viewer->status()->text())->toBe('Press Esc again to quit.');

    typeKeys($this->viewer, 'x');
    expect($this->viewer->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Redraw)
        ->and($this->viewer->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Quit);
});

it('leaves Esc and Tab to a tab that is editing', function () {
    $this->tabs[0]->editing = true;

    pressKey($this->viewer, KeyCode::Tab);
    pressKey($this->viewer, KeyCode::Esc, 2);

    expect($this->viewer->activeTab()->title())->toBe('One')
        ->and($this->tabs[0]->keys)->toHaveCount(3)
        ->and(renderWidget($this->viewer->build()))->not->toContain('Esc twice quits');
});

it('redraws when a tab asks for it and quits when one requests it', function () {
    expect($this->viewer->tick())->toBe(TickResult::Idle);

    $this->tabs[2]->nextTick = TickResult::Redraw;
    expect($this->viewer->tick())->toBe(TickResult::Redraw);

    $this->viewer->requestQuit();
    expect($this->viewer->tick())->toBe(TickResult::Quit);
});

it('rebuilds the tabs and keeps the position', function () {
    pressKey($this->viewer, KeyCode::Tab, 2);
    $this->tabs = [fakeTab('A'), fakeTab('B')];
    $this->viewer->rebuildTabs();

    expect($this->viewer->activeTab()->title())->toBe('B');
});

it('switches the timing log with Ctrl+T and says so', function () {
    TimingLog::defaults('TUITEST', sys_get_temp_dir());
    $timing = TimingLog::fromEnvironment();
    $viewer = new TabbedViewer('t', fn () => [fakeTab('One')], timing: $timing);

    $viewer->handle(CharKeyEvent::new('t', KeyModifiers::CONTROL));
    expect($timing->enabled())->toBeTrue()->and($viewer->status()->text())->toContain('Timing log is on');

    $viewer->handle(CharKeyEvent::new('t', KeyModifiers::CONTROL));
    expect($timing->enabled())->toBeFalse();
});
