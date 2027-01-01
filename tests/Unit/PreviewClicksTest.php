<?php

declare(strict_types=1);

it('lets nobody click in the preview unless the site allows it', function (bool $allowed): void {
    config()->set('capell-filament-peek.preview.allow_iframe_pointer_events', $allowed);

    $clicksAreOff = str_contains(view('capell-filament-peek::preview-ribbon')->render(), 'pointer-events: none !important');

    expect($clicksAreOff)->toBe(! $allowed);
})->with(['as installed' => false, 'allowed by the site' => true]);
