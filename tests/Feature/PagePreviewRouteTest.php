<?php

declare(strict_types=1);

use Capell\Core\Database\Factories\MediaFactory;
use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\FilamentPeek\Tests\Fixtures\QueryGuardPreviewResponseRenderer;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\FrontendResponseRenderer;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

it('rejects unsigned preview URLs', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $page = Page::factory()->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $this->get('/capell-filament-peek/preview/' . $snapshot->token)->assertForbidden();
});

it('rejects snapshots owned by another user', function (): void {
    $owner = $this->createUserWithRole('super_admin');
    $otherUser = $this->createUserWithRole('super_admin', ['email' => 'other@example.test']);
    $this->actingAs($owner);

    $page = Page::factory()->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $this->actingAs($otherUser);

    $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertForbidden();
});

it('rejects expired signed preview URLs before loading snapshot data', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $page = Page::factory()->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];
    $url = URL::temporarySignedRoute('capell-filament-peek.preview', now()->subMinute(), ['token' => $snapshot->token]);

    $this->get($url)->assertForbidden();
});

it('rejects a validly-signed preview URL for an unauthenticated request', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $page = Page::factory()->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];
    $url = URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]);

    auth('web')->logout();

    $this->get($url)
        ->assertForbidden()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('Preview renderer reached');
});

it('rejects a validly-signed preview URL for a non-admin user who does not own the snapshot', function (): void {
    $owner = $this->createUserWithRole('super_admin');
    $this->actingAs($owner);

    $page = Page::factory()->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];
    $url = URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]);

    $nonAdmin = $this->createUser(['email' => 'non-admin@example.test']);
    $this->actingAs($nonAdmin);

    $this->get($url)
        ->assertForbidden()
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('rejects a validly-signed preview URL for a non-admin user who owns the snapshot before rendering', function (): void {
    $nonAdmin = $this->createUser(['email' => 'non-admin-owner@example.test']);
    registerPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create([
        'containers' => [],
    ]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, [
            'title' => 'Saved title',
            'content' => '<p>Saved body</p>',
        ])
        ->create(['name' => 'Saved page name']);

    // Core refuses a signed-in person's change to a visible page that needs review, so the page is set up before the
    // non-admin signs in; the test is about the preview URL, not about writing the page.
    $this->actingAs($nonAdmin);
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];
    $url = URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]);

    $this->get($url)
        ->assertForbidden()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('Preview renderer reached');
});

it('renders unsaved page fields through a private signed preview without saving them', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create([
        'containers' => [],
    ]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, [
            'title' => 'Saved title',
            'content' => '<p>Saved body</p>',
        ])
        ->create(['name' => 'Saved page name']);

    $snapshot = CreatePagePreviewSnapshotAction::run($page, [
        'name' => 'Unsaved page name',
        'translations' => [[
            'language_id' => $language->getKey(),
            'title' => 'Unsaved title',
            'content' => '<p>Unsaved body</p>',
            'meta' => ['slug' => 'saved-page-name'],
        ]],
    ])['snapshot'];

    $response = $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]));

    $response
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Unsaved preview - not published')
        ->assertSee('Unsaved page name')
        ->assertSee('Unsaved title')
        ->assertSee('Unsaved body', false)
        ->assertDontSee('data-capell-page-preview-modal', false)
        ->assertDontSee('capell-peek-panel', false)
        ->assertDontSee('peekPagePreview', false)
        ->assertDontSee('mountAction', false);

    $page->refresh();

    expect($page->name)->toBe('Saved page name')
        ->and($page->translation->title)->toBe('Saved title')
        ->and($page->translation->content)->toBe('<p>Saved body</p>');
});

it('primes render hooks before the query-guarded preview render starts', function (): void {
    config()->set('capell-frontend.public_view_query_guard.enabled', true);
    config()->set('capell-frontend.public_view_query_guard.mode', 'exception');

    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    resolve(FrontendResponseRendererRegistry::class)->register(new QueryGuardPreviewResponseRenderer);

    app()->forgetInstance(RenderHookRegistry::class);
    app()->afterResolving(
        RenderHookRegistry::class,
        static function (RenderHookRegistry $registry): void {
            DB::select('select 1');
        },
    );
    Event::listen(
        FrontendRenderPreparing::class,
        static function (FrontendRenderPreparing $event): void {
            $event->context->setFrontendData('test.preview.prepared', true);
        },
    );

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language)
        ->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertOk()
        ->assertSee('Query-safe preview renderer reached');
});

it('binds the preview site domain into frontend state before rendering', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $siteDomain = SiteDomain::factory()
        ->site($site)
        ->language($language)
        ->default()
        ->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Preview title'])
        ->create();

    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            $state = resolve(FrontendContextReader::class);

            return response()->make($state->domain()?->getKey() === $context->site?->siteDomain?->getKey()
                ? 'Preview domain bound'
                : 'Preview domain missing');
        }
    });

    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertOk()
        ->assertSee('Preview domain bound');

    expect($siteDomain->exists)->toBeTrue();
});

it('restores the previous frontend context after rendering a signed page preview', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $previousReader = new FrontendState;
    app()->instance(FrontendContextReader::class, $previousReader);

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create([
        'containers' => [],
    ]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, [
            'title' => 'Saved title',
            'content' => '<p>Saved body</p>',
        ])
        ->create(['name' => 'Saved page name']);

    $snapshot = CreatePagePreviewSnapshotAction::run($page, [
        'name' => 'Unsaved page name',
        'translations' => [[
            'language_id' => $language->getKey(),
            'title' => 'Unsaved title',
            'content' => '<p>Unsaved body</p>',
            'meta' => ['slug' => 'saved-page-name'],
        ]],
    ])['snapshot'];

    $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertOk();

    expect(resolve(FrontendContextReader::class))->toBe($previousReader);
});

it('overlays an existing unsaved featured image selection in the preview page context', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $savedImage = MediaFactory::new()->model($page)->collection(MediaCollectionEnum::Image)->create([
        'uuid' => '11111111-1111-4111-8111-111111111111',
    ]);
    $unsavedImage = MediaFactory::new()->model($page)->collection(MediaCollectionEnum::Image)->create([
        'uuid' => '22222222-2222-4222-8222-222222222222',
    ]);

    $snapshot = CreatePagePreviewSnapshotAction::run($page, [
        'image' => [$unsavedImage->uuid => $unsavedImage->uuid],
    ])['snapshot'];

    $response = $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]));

    $response
        ->assertOk()
        ->assertSee((string) $unsavedImage->uuid)
        ->assertDontSee((string) $savedImage->uuid);
});

it('shows no picture once the picture is removed in the form', function (string $field, MediaCollectionEnum $collection, ?array $removed): void {
    $this->actingAs($this->createUserWithRole('super_admin'));
    registerPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $savedImage = MediaFactory::new()->model($page)->collection($collection)->create([
        'uuid' => '55555555-5555-4555-8555-555555555555',
    ]);

    $this->get(CreatePagePreviewSnapshotAction::run($page, [$field => $removed])['url'])
        ->assertOk()
        ->assertSee('Preview renderer reached')
        ->assertDontSee((string) $savedImage->uuid);
})->with([
    'picture, Remove button' => ['image', MediaCollectionEnum::Image, null],
    'picture, emptied file box' => ['image', MediaCollectionEnum::Image, []],
    'sharing picture' => ['social_image', MediaCollectionEnum::SocialImage, []],
]);

it('overlays an existing unsaved social image selection in the preview page context', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $savedImage = MediaFactory::new()->model($page)->collection(MediaCollectionEnum::SocialImage)->create([
        'uuid' => '33333333-3333-4333-8333-333333333333',
    ]);
    $unsavedImage = MediaFactory::new()->model($page)->collection(MediaCollectionEnum::SocialImage)->create([
        'uuid' => '44444444-4444-4444-8444-444444444444',
    ]);

    $snapshot = CreatePagePreviewSnapshotAction::run($page, [
        'social_image' => [$unsavedImage->uuid => $unsavedImage->uuid],
    ])['snapshot'];

    $response = $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]));

    $response
        ->assertOk()
        ->assertSee((string) $unsavedImage->uuid)
        ->assertDontSee((string) $savedImage->uuid);
});

it('returns a private friendly response when preview rendering fails', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerFailingPreviewTestRenderer();

    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $response = $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]));

    $response
        ->assertStatus(500)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Preview could not render')
        ->assertDontSee('Preview renderer reached');
});

it('returns a private friendly response for missing preview snapshots', function (): void {
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);

    $response = $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => 'missing-token']));

    $response
        ->assertNotFound()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Preview expired');
});

it('places the private preview notice before page content without changing body attributes', function (string $bodyTag): void {
    $this->actingAs($this->createUserWithRole('super_admin'));
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    resolve(FrontendResponseRendererRegistry::class)->register(new readonly class($bodyTag) implements FrontendResponseRenderer
    {
        public function __construct(private string $bodyTag) {}

        #[Override]
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        #[Override]
        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            return new SymfonyResponse('<!doctype html><html>' . $this->bodyTag . '<header id="native-header">Navigation</header><main>Page content</main></body></html>');
        }
    });
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];

    $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertOk()
        ->assertContainsElement('body', ['data-example' => 'a > b'])
        ->assertContainsElement('body > [data-capell-preview-ribbon]:first-child', ['role' => 'status'])
        ->assertContainsElement('body > [data-capell-preview-ribbon] + header#native-header', ['text' => 'Navigation']);
})->with(['standard body' => '<body data-example="a > b">', 'uppercase body' => '<BODY data-example="a > b">']);

function registerPreviewTestRenderer(): void
{
    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            $title = $context->page->translation->title ?? '';
            $content = $context->page->translation->content ?? '';
            $name = $context->page?->getAttribute('name') ?? '';
            $image = $context->page instanceof Page && $context->page->relationLoaded('image')
                ? previewTestRelatedMediaUuid($context->page->getRelation('image'))
                : '';
            $socialImage = $context->page instanceof Page && $context->page->relationLoaded('socialImage')
                ? previewTestRelatedMediaUuid($context->page->getRelation('socialImage'))
                : '';

            return response()->make(sprintf(
                '<main><h1>%s</h1><h2>%s</h2><div>%s</div><span>%s</span><span>%s</span></main>',
                e((string) $name),
                e((string) $title),
                $content,
                e($image) . ' Preview renderer reached',
                e($socialImage),
            ));
        }
    });
}

function previewTestRelatedMediaUuid(mixed $media): string
{
    if (! $media instanceof Model) {
        return '';
    }

    $uuid = $media->getAttribute('uuid');

    return is_string($uuid) ? $uuid : '';
}

function registerFailingPreviewTestRenderer(): void
{
    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            throw new RuntimeException('Preview renderer failed for test.');
        }
    });
}

it('stops serving a signed preview URL once the page is saved', function (): void {
    // Bug caught: an editor previews unsaved changes, saves, and the old signed URL keeps rendering stale pre-save form state.
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $page = Page::factory()->create();
    $result = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Unsaved name']);

    $this->get($result['url'])->assertOk();

    $page->touch();

    $this->get($result['url'])->assertNotFound();
});

it('keeps previews for other pages when one page is saved', function (): void {
    // Bug caught: revocation clearing by user or globally would kill unrelated open previews.
    $user = $this->createUserWithRole('super_admin');
    $this->actingAs($user);
    registerPreviewTestRenderer();

    $saved = Page::factory()->create();
    $other = Page::factory()->create();
    CreatePagePreviewSnapshotAction::run($saved, ['name' => 'A']);
    $otherResult = CreatePagePreviewSnapshotAction::run($other, ['name' => 'B']);

    $saved->touch();

    $this->get($otherResult['url'])->assertOk();
});

it('draws unsaved changes as a preview, so that they name a missing block and stay out of the public caches', function (): void {
    $this->actingAs($this->createUserWithRole('super_admin'));
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview'])['snapshot'];
    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            return response('<main>Drawn for: ' . resolve(FrontendContextReader::class)->renderPayload()->renderAudience?->value . '</main>');
        }
    });

    $this->get(URL::temporarySignedRoute('capell-filament-peek.preview', now()->addMinute(), ['token' => $snapshot->token]))
        ->assertOk()
        ->assertSee('Drawn for: ' . FrontendRenderAudience::Preview->value);
});

it('draws a page on its own site, with a layout that site has', function (string $field, string $given): void {
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create(['name' => 'Bakery']);
    $florist = Site::factory()->withTranslations($language)->language($language)->create(['name' => 'Florist']);
    $layout = Layout::factory()->site($site)->default()->create(['name' => 'Bakery layout', 'containers' => []]);
    $floristLayout = Layout::factory()->site($florist)->create(['name' => 'Florist layout', 'containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();

    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            return response(sprintf('<main>%s, %s</main>', $context->site?->name, $context->layout?->name));
        }
    });

    $this->actingAs($this->createUserWithRole('super_admin'));

    $url = CreatePagePreviewSnapshotAction::run($page, [$field => match ($given) {
        'site' => $florist->getKey(),
        'layout' => $floristLayout->getKey(),
        default => $floristLayout->getKey() + 1000,
    }])['url'];

    $this->get($url)
        ->assertOk()
        ->assertDontSee('Florist')
        ->assertSee('Bakery, Bakery layout');
})->with([
    'another site' => ['site_id', 'site'],
    'a layout of another site' => ['layout_id', 'layout'],
    'a layout that is gone' => ['layout_id', 'gone'],
]);
