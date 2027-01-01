<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\FilamentPeek\Filament\Actions\PeekPagePreviewAction;
use Filament\Notifications\Notification;

it('tells the editor when a page is too large to preview', function (): void {
    config()->set('capell-filament-peek.preview.max_payload_kb', 1);
    $this->actingAs($this->createUserWithRole('super_admin'));
    $page = Page::factory()->create();

    PeekPagePreviewAction::make()
        ->action(fn (): array => CreatePagePreviewSnapshotAction::run($page, ['name' => str_repeat('x', 2048)]))
        ->call();

    Notification::assertNotified(__('capell-filament-peek::errors.payload_too_large'));
});
