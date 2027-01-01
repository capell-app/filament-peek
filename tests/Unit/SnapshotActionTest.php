<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\FilamentPeek\Actions\FindPagePreviewSnapshotAction;
use Capell\FilamentPeek\Actions\StoreLayoutBuilderPreviewStateAction;
use Capell\FilamentPeek\Contracts\StoresLayoutBuilderPreviewState;
use Capell\FilamentPeek\Data\LayoutBuilderPreviewStateData;
use Capell\FilamentPeek\Data\PagePreviewSnapshotData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

it('exposes a typed layout builder preview state store contract', function (): void {
    expect(resolve(StoreLayoutBuilderPreviewStateAction::class))->toBeInstanceOf(StoresLayoutBuilderPreviewState::class);
});

it('stores private expiring page preview snapshots for the current user', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $page = Page::factory()->create();

    $result = CreatePagePreviewSnapshotAction::run($page, [
        'name' => 'Unsaved page name',
    ]);

    expect($result['url'])->toContain('/capell-filament-peek/preview/')
        ->and($result['snapshot']->userId)->toBe($user->getAuthIdentifier())
        ->and($result['snapshot']->formState['name'])->toBe('Unsaved page name')
        ->and(FindPagePreviewSnapshotAction::run($result['snapshot']->token))->not->toBeNull();
});

it('opens a preview while the form holds a picture that is not saved yet', function (): void {
    // The stores of a real site write text, unlike the one the tests use.
    config()->set('cache.stores.preview-writes-text', ['driver' => 'array', 'serialize' => true]);
    config()->set('capell-filament-peek.preview.cache_store', 'preview-writes-text');
    $this->actingAs($this->createUserWithRole('super_admin'));

    $result = CreatePagePreviewSnapshotAction::run(Page::factory()->create(), [
        'name' => 'Unsaved page name',
        'image' => ['66666666-6666-4666-8666-666666666666' => UploadedFile::fake()->create('lighthouse.jpg', 4, 'image/jpeg')],
    ]);

    $stored = FindPagePreviewSnapshotAction::run($result['snapshot']->token);
    throw_unless($stored instanceof PagePreviewSnapshotData, RuntimeException::class, 'The preview was not stored.');

    expect($stored->formState)->toHaveKey('name', 'Unsaved page name');
});

it('returns null for missing preview snapshot tokens', function (): void {
    expect(FindPagePreviewSnapshotAction::run('missing-token'))->toBeNull();
});

it('expires page preview snapshots after the configured ttl', function (): void {
    config()->set('capell-filament-peek.preview.ttl_minutes', 1);

    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $page = Page::factory()->create();

    $result = CreatePagePreviewSnapshotAction::run($page, [
        'name' => 'Short lived preview',
    ]);

    expect(FindPagePreviewSnapshotAction::run($result['snapshot']->token))->not->toBeNull();

    $this->travel(2)->minutes();

    expect(FindPagePreviewSnapshotAction::run($result['snapshot']->token))->toBeNull();
});

it('rejects oversized page preview snapshots before caching them', function (): void {
    config()->set('capell-filament-peek.preview.max_payload_kb', 1);
    $logger = Log::spy();

    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $page = Page::factory()->create();

    expect(fn (): array => CreatePagePreviewSnapshotAction::run($page, [
        'body' => str_repeat('x', 2048),
    ]))->toThrow(RuntimeException::class, __('capell-filament-peek::errors.payload_too_large'));

    $logger->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Filament Peek preview payload exceeded the configured cache limit.'
        && ($context['payload_type'] ?? null) === 'page_preview_snapshot'
        && ($context['max_bytes'] ?? null) === 1024);

    Cache::store('array')->flush();
});

it('caches the latest layout builder preview state per user and page', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['layout_id' => $layout->id]);

    StoreLayoutBuilderPreviewStateAction::run(
        page: $page,
        layout: $layout,
        containers: [
            'main' => ['widgets' => [['widget_key' => 'hero', 'occurrence' => 1]]],
        ],
    );

    $state = resolve(StoreLayoutBuilderPreviewStateAction::class)->resolve($page, $user);

    throw_unless($state instanceof LayoutBuilderPreviewStateData, RuntimeException::class, 'Expected layout builder preview state to resolve.');
    $mainContainer = $state->containers['main'] ?? null;

    throw_unless(is_array($mainContainer), RuntimeException::class, 'Expected main preview container array.');
    $widgets = $mainContainer['widgets'] ?? null;

    throw_unless(is_array($widgets), RuntimeException::class, 'Expected main preview widgets array.');
    $firstWidget = $widgets[0] ?? null;

    throw_unless(is_array($firstWidget), RuntimeException::class, 'Expected first preview widget array.');

    expect($state)->not->toBeNull()
        ->and($state->layoutId)->toBe($layout->id)
        ->and($firstWidget['widget_key'] ?? null)->toBe('hero')
        ->and($state->signature)->toBeString();

    Cache::store('array')->flush();
});

it('expires layout builder preview state after the configured ttl', function (): void {
    config()->set('capell-filament-peek.preview.ttl_minutes', 1);

    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['layout_id' => $layout->id]);
    $action = resolve(StoreLayoutBuilderPreviewStateAction::class);

    StoreLayoutBuilderPreviewStateAction::run(
        page: $page,
        layout: $layout,
        containers: [
            'main' => ['widgets' => [['widget_key' => 'gallery', 'occurrence' => 1]]],
        ],
    );

    expect($action->resolve($page, $user))->toBeInstanceOf(LayoutBuilderPreviewStateData::class);

    $this->travel(2)->minutes();

    expect($action->resolve($page, $user))->toBeNull();
});

it('rejects oversized layout builder preview state before caching it', function (): void {
    config()->set('capell-filament-peek.preview.max_payload_kb', 1);
    $logger = Log::spy();

    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['layout_id' => $layout->id]);

    expect(function () use ($layout, $page): void {
        StoreLayoutBuilderPreviewStateAction::run(
            page: $page,
            layout: $layout,
            containers: [
                'main' => ['widgets' => [['payload' => str_repeat('x', 2048)]]],
            ],
        );
    })->toThrow(RuntimeException::class, __('capell-filament-peek::errors.payload_too_large'));

    $logger->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Filament Peek preview payload exceeded the configured cache limit.'
        && ($context['payload_type'] ?? null) === 'layout_builder_preview_state'
        && ($context['max_bytes'] ?? null) === 1024);

    expect(resolve(StoreLayoutBuilderPreviewStateAction::class)->resolve($page, $user))->toBeNull();
});

it('clears stale layout builder preview state after saved layout changes reset the editor', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['layout_id' => $layout->id]);

    StoreLayoutBuilderPreviewStateAction::run(
        page: $page,
        layout: $layout,
        containers: [
            'main' => ['widgets' => [['widget_key' => 'hero', 'occurrence' => 1]]],
        ],
        assets: [
            'main' => [
                [
                    ['asset_type' => 'page', 'asset_id' => 1],
                ],
            ],
        ],
    );

    $action = resolve(StoreLayoutBuilderPreviewStateAction::class);

    expect($action->resolve($page, $user))->not->toBeNull();

    $action->clear($page, $user);

    expect($action->resolve($page, $user))->toBeNull();
});
