<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Vite;

it('renders labelled device controls instead of icon-only buttons', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)
        ->toContain(__('capell-filament-peek::actions.preview.devices.desktop'))
        ->toContain(__('capell-filament-peek::actions.preview.devices.tablet'))
        ->toContain(__('capell-filament-peek::actions.preview.devices.mobile'))
        ->toContain(__('capell-filament-peek::actions.preview.rotate'));
});

it('names the preview for a screen reader in the language of the admin', function (): void {
    app()->setLocale('de');

    expect(view('capell-filament-peek::page-preview-modal')->render())
        ->toContain('title="Seitenvorschau"')
        ->not->toContain('Page preview');
});

it('exposes every configured toolbar label on the Alpine component state', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)
        ->toContain('closeLabel: config.closeLabel')
        ->toContain('loadingLabel: config.loadingLabel')
        ->toContain('unavailableLabel: config.unavailableLabel')
        ->toContain('recoverLabel: config.recoverLabel')
        ->toContain('rotateLabel: config.rotateLabel')
        ->toContain('deviceGroupLabel: config.deviceGroupLabel');
});

it('renders an accessible, keyboard-reachable dialog with a labelled close action', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)
        ->toContain('role="dialog"')
        ->toContain('x-bind:aria-modal="open ? \'true\' : null"')
        ->toContain('aria-labelledby="capell-peek-title"')
        ->toContain('x-trap="open"')
        ->toContain('x-on:keydown.escape.window="close()"')
        ->toContain('x-bind:aria-label="closeLabel"');
});

it('marks the panel modal only while the preview is open, so the editor keeps its keyboard shortcuts', function (): void {
    // Filament's key bindings (Cmd/Ctrl+S on Save draft and Save changes) do nothing while any
    // displayed element carries aria-modal="true" and does not contain the button. The panel sits
    // inside the hidden overlay, so a static attribute counted as an open modal on every editor page.
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)->not->toContain('aria-modal="true"')
        ->and($html)->toContain('x-bind:aria-modal="open ? \'true\' : null"');
});

it('respects prefers-reduced-motion for the preview modal chrome', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)->toContain('prefers-reduced-motion: reduce');
});

it('sizes device presets responsively instead of a fixed pixel box', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)->toContain('min(${width}, 100%)')
        ->toContain('min(${height}, 100%)');
});

it('restores focus to the invoking action and re-triggers it for recovery', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)
        ->toContain('previouslyFocused')
        ->toContain("component.call('mountAction', 'peekPagePreview')");
});

it('detects a failed or expired render without exposing the signed preview url', function (): void {
    $html = view('capell-filament-peek::page-preview-modal')->render();

    expect($html)
        ->toContain('data-capell-preview-ribbon')
        ->not->toContain('temporary_signed');
});

it('prints the response nonce on its script, so an enforced content security policy runs it', function (): void {
    $script = static fn (): string => preg_match('/<script[^>]*>/', view('capell-filament-peek::page-preview-modal')->render(), $tag) === 1 ? $tag[0] : '';

    expect($script())->toStartWith('<script')->not->toContain('nonce');

    Vite::useCspNonce('probe-nonce');

    expect($script())->toContain(' nonce="probe-nonce"');
});

it('is dark when the admin is, whatever the computer is set to', function (): void {
    expect(view('capell-filament-peek::page-preview-modal')->render())
        ->toContain('.dark [data-capell-page-preview-modal]')
        ->not->toContain('prefers-color-scheme');
});

it('names the language of the error page for screen readers', function (): void {
    app()->setLocale('de');

    expect(view('capell-filament-peek::preview-error', ['title' => 'Titel', 'body' => 'Text'])->render())
        ->toContain('<html lang="de">');
});
