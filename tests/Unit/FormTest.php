<?php

declare(strict_types=1);

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use TheVosCache\McpSuite\Tui\Form;

function formWith(): Form
{
    return (new Form('Title', 'What happens'))
        ->text('name', 'Name', 'YubiKey', 10)
        ->toggle('pin', 'PIN', false)
        ->secret('password', 'Password');
}

it('moves between fields, toggles, hides secrets and submits on the last field', function () {
    $form = formWith();

    expect($form->handle(CharKeyEvent::new('!')))->toBeNull()->and($form->value('name'))->toBe('YubiKey!');

    $form->handle(CodedKeyEvent::new(KeyCode::Enter));
    $form->handle(CharKeyEvent::new(' '));
    expect($form->isOn('pin'))->toBeTrue();

    $form->handle(CodedKeyEvent::new(KeyCode::Tab));
    foreach (str_split('hunter22') as $char) {
        $form->handle(CharKeyEvent::new($char));
    }

    $screen = renderWidget($form->build(), 80, 20);
    expect($screen)->toContain('Password *')->toContain('••••••••')->not->toContain('hunter22')->toContain('What happens')
        ->and($form->handle(CodedKeyEvent::new(KeyCode::Enter)))->toBe(Form::SUBMIT)
        ->and($form->value('password'))->toBe('hunter22');

    $form->clearSecrets();
    expect($form->value('password'))->toBe('')->and($form->value('name'))->toBe('YubiKey!')->and($form->focused())->toBe('name');
});

it('cancels with Esc and submits with Ctrl+S from any field', function () {
    expect(formWith()->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(Form::CANCEL)
        ->and(formWith()->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL)))->toBe(Form::SUBMIT)
        ->and(formWith()->hint())->toContain('Space or Left/Right changes a choice');
});
