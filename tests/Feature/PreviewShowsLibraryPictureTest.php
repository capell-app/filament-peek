<?php

declare(strict_types=1);

use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\FilamentPeek\Actions\RenderPagePreviewSnapshotAction;
use Capell\Frontend\Contracts\FrontendResponseRenderer;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\MediaLibrary\Models\CuratorMedia;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

it('previews the library picture that is chosen in the form and not saved yet', function (): void {
    $this->actingAs($this->createUserWithRole('super_admin'));

    // The library is optional for the preview, so its own columns are not in this package's test database.
    $missing = array_filter(['custom_properties', 'responsive_images'], static fn (string $column): bool => ! Schema::hasColumn('curator', $column));
    Schema::table('curator', static function (Blueprint $table) use ($missing): void {
        foreach ($missing as $column) {
            $table->json($column)->nullable();
        }
    });

    $photo = DB::table('curator')->insertGetId(['disk' => 'public', 'visibility' => 'public', 'name' => 'lighthouse', 'path' => 'media/lighthouse.jpg', 'type' => 'image/jpeg', 'ext' => 'jpg']);
    config()->set('capell.media.model', CuratorMedia::class);
    config()->set('filesystems.disks.public.visibility', 'public');

    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => [], 'theme_id' => $theme->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $renderer = new class implements FrontendResponseRenderer
    {
        public mixed $image = null;

        #[Override]
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        #[Override]
        public function render(FrontendRenderContextData $context): Response
        {
            $this->image = $context->page?->getRelation('image');

            return new Response('<html><body>preview</body></html>');
        }
    };
    resolve(FrontendResponseRendererRegistry::class)->register($renderer);

    $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview', 'meta' => ['image_source' => ['type' => 'media'], 'image_id' => $photo]])['snapshot'];
    RenderPagePreviewSnapshotAction::run($snapshot);

    $image = $renderer->image;
    throw_unless($image instanceof CuratorMedia, RuntimeException::class, 'The preview has no library picture.');

    expect($image->getKey())->toBe($photo);
});

it('previews a library picture only for a person who may choose it, and keeps the one the page has', function (): void {
    // The library is optional for the preview, so its own columns are not in this package's test database.
    $missing = array_filter(['custom_properties', 'responsive_images'], static fn (string $column): bool => ! Schema::hasColumn('curator', $column));
    Schema::table('curator', static function (Blueprint $table) use ($missing): void {
        foreach ($missing as $column) {
            $table->json($column)->nullable();
        }
    });

    $photo = DB::table('curator')->insertGetId(['disk' => 'public', 'visibility' => 'public', 'name' => 'lighthouse', 'path' => 'media/lighthouse.jpg', 'type' => 'image/jpeg', 'ext' => 'jpg']);
    config()->set('capell.media.model', CuratorMedia::class);
    config()->set('filesystems.disks.public.visibility', 'public');

    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $layout = Layout::factory()->site($site)->default()->create(['containers' => [], 'theme_id' => $theme->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $renderer = new class implements FrontendResponseRenderer
    {
        public mixed $image = null;

        #[Override]
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        #[Override]
        public function render(FrontendRenderContextData $context): Response
        {
            $this->image = $context->page?->getRelation('image');

            return new Response('<html><body>preview</body></html>');
        }
    };
    resolve(FrontendResponseRendererRegistry::class)->register($renderer);

    $other = Site::factory()->withTranslations($language)->language($language)->create();
    $otherLayout = Layout::factory()->site($other)->create(['containers' => []]);
    Page::factory()->site($other)->layout($otherLayout)->withTranslations($language)->create(['meta' => ['image_source' => ['type' => 'media'], 'image_id' => $photo]]);
    $role = Role::findOrCreate('page_editor', 'web');
    foreach (['ViewAny:Page', 'View:Page', 'Update:Page'] as $right) {
        $role->givePermissionTo(Permission::findOrCreate($right, 'web'));
    }

    $editor = $this->createUser(['email' => 'one@example.test']);
    $editor->assignRoleForSite($site, 'page_editor');
    $this->actingAs($editor->refresh());
    $drawn = function (int $chosen) use ($page, $renderer): mixed {
        $snapshot = CreatePagePreviewSnapshotAction::run($page, ['name' => 'Preview', 'meta' => ['image_source' => ['type' => 'media'], 'image_id' => $chosen]])['snapshot'];
        RenderPagePreviewSnapshotAction::run($snapshot);

        return $renderer->image instanceof CuratorMedia ? $renderer->image->getKey() : null;
    };

    expect($drawn($photo))->toBeNull();

    $page->forceFill(['meta' => ['image_source' => ['type' => 'media'], 'image_id' => $photo]])->saveQuietly();

    expect($drawn($photo))->toBe($photo);
});
