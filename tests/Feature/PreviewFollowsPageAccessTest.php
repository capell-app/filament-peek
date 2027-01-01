<?php

declare(strict_types=1);

use Capell\Core\Database\Factories\MediaFactory;
use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\Frontend\Contracts\FrontendResponseRenderer;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** The preview follows the same access check as the page. */
beforeEach(function (): void {
    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        public function render(FrontendRenderContextData $context): SymfonyResponse
        {
            $page = $context->page;
            $image = $page instanceof Page ? $page->getRelation('image') : null;
            $word = static fn (?Model $record, string $attribute): string => e(json_encode($record?->getAttribute($attribute), JSON_THROW_ON_ERROR), false);

            return response()->make(strtr(sprintf(
                '<main>layout=[%s] site=[%s] parent=[%s] image=[%s]</main>',
                $word($context->layout, 'name'),
                $word($context->site, 'name'),
                $word($page instanceof Model ? $page : null, 'parent_id'),
                $word($image instanceof Model ? $image : null, 'name'),
            ), ['&quot;' => '', '[null]' => '[]']));
        }
    });

    $this->language = Language::factory()->create();
    $this->own = Site::factory()->withTranslations($this->language)->language($this->language)->create(['name' => 'Own site']);
    $this->other = Site::factory()->withTranslations($this->language)->language($this->language)->create(['name' => 'Other site']);
    $this->ownLayout = Layout::factory()->site($this->own)->default()->create(['name' => 'Own layout', 'containers' => []]);
    $this->secondLayout = Layout::factory()->site($this->own)->create(['name' => 'Second layout', 'containers' => []]);
    $this->otherLayout = Layout::factory()->site($this->other)->create(['name' => 'Layout of the other site', 'containers' => []]);
    $this->page = Page::factory()->site($this->own)->layout($this->ownLayout)
        ->withTranslations($this->language, ['title' => 'Saved title', 'content' => '<p>Saved body</p>'])
        ->create(['name' => 'Own page']);
    $this->otherPage = Page::factory()->site($this->other)->layout($this->otherLayout)->create(['name' => 'Page of the other site']);
    $this->otherPicture = MediaFactory::new()->create([
        'model_type' => $this->otherPage->getMorphClass(),
        'model_id' => $this->otherPage->getKey(),
        'collection_name' => MediaCollectionEnum::Image->value,
        'name' => 'Picture of the other site',
    ]);

    $this->role = Role::findOrCreate('page_editor', 'web');
    foreach (['ViewAny:Page', 'View:Page', 'Update:Page'] as $right) {
        $this->role->givePermissionTo(Permission::findOrCreate($right, 'web'));
    }

    $this->preview = function (array $form): string {
        $snapshot = CreatePagePreviewSnapshotAction::run($this->page, ['name' => 'Own page', ...$form])['snapshot'];

        return (string) $this->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
            ->assertOk()
            ->getContent();
    };
});

afterEach(function (): void {
    config(['permission.teams' => false]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = false;
    $registrar->setPermissionsTeamId(null);
});

it('draws a preview with what belongs to the site of the page', function (): void {
    $editor = $this->createUser(['email' => 'editor-of-one-site@example.test']);
    $editor->assignRoleForSite($this->own, 'page_editor');
    $editor = $editor->refresh();
    $this->actingAs($editor);

    expect(Gate::forUser($editor)->allows('update', $this->page))->toBeTrue()
        ->and(Gate::forUser($editor)->allows('update', $this->otherPage))->toBeFalse();

    expect(($this->preview)([]))->toContain('layout=[Own layout]')->toContain('site=[Own site]')
        ->and(($this->preview)(['layout_id' => $this->secondLayout->getKey()]))->toContain('layout=[Second layout]')
        ->and(($this->preview)(['layout_id' => $this->otherLayout->getKey()]))->toContain('layout=[Own layout]')
        ->and(($this->preview)(['site_id' => $this->other->getKey()]))->toContain('site=[Own site]')
        ->and(($this->preview)(['parent_id' => $this->otherPage->getKey()]))->toContain('parent=[]')
        ->and(($this->preview)(['image' => [$this->otherPicture->uuid => $this->otherPicture->uuid]]))->toContain('image=[]');
});

it('opens a preview for a person whose rights are given for one site', function (): void {
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;

    $editor = $this->createUser(['email' => 'editor-of-one-site@example.test']);
    $editor->assignRoleForSite($this->own, 'page_editor');

    $registrar->setPermissionsTeamId($this->own->getKey());
    $this->actingAs($editor->refresh());
    $snapshot = CreatePagePreviewSnapshotAction::run($this->page, ['name' => 'Own page'])['snapshot'];
    // The preview is a request of its own: nothing has chosen a site for it yet.
    $registrar->setPermissionsTeamId(null);

    $this->actingAs($editor->refresh())
        ->get(URL::signedRoute('capell-filament-peek.preview', ['token' => $snapshot->token]))
        ->assertOk()
        ->assertSee('layout=[Own layout]', false);
});
