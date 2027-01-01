<?php

declare(strict_types=1);

use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\Frontend\Contracts\FrontendResponseRenderer;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actingAs($this->createUserWithRole('super_admin'));

    resolve(FrontendResponseRendererRegistry::class)->register(new class implements FrontendResponseRenderer
    {
        #[Override]
        public function runtime(): FrontendRuntime
        {
            return FrontendRuntime::Blade;
        }

        #[Override]
        public function render(FrontendRenderContextData $context): Response
        {
            $siteTitle = data_get($context->site, 'translation.title');
            $pageTitle = data_get($context->page, 'translation.title');

            return new Response(sprintf(
                '<html><body><header>%s</header><h1>%s</h1><p>Words of the theme: %s</p></body></html>',
                e(is_string($siteTitle) ? $siteTitle : ''),
                e(is_string($pageTitle) ? $pageTitle : ''),
                app()->getLocale(),
            ));
        }
    });
});

/** @return array{page: Page, german: Language} */
function previewPageInTwoLanguages(bool $germanWrittenFirst): array
{
    $english = Language::factory()->english()->createOne();
    $german = Language::factory()->german()->createOne();
    $languages = $germanWrittenFirst ? [$german, $english] : [$english, $german];
    $site = Site::factory()->language($english)->withTranslations($languages)->createOne();
    $layout = Layout::factory()->site($site)->default()->createOne(['containers' => []]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($languages, [
        $english->getKey() => ['title' => 'Opening hours'],
        $german->getKey() => ['title' => 'Zeiten'],
    ])->createOne();

    $site->translations()->where('language_id', $english->getKey())->update(['title' => 'The lighthouse']);
    $site->translations()->where('language_id', $german->getKey())->update(['title' => 'Der Leuchtturm']);

    return ['page' => $page->refresh(), 'german' => $german];
}

it('previews the language that is open in the form, with the words of the site around it', function (): void {
    ['page' => $page, 'german' => $german] = previewPageInTwoLanguages(germanWrittenFirst: false);

    $preview = CreatePagePreviewSnapshotAction::run(
        page: $page,
        formState: ['translations' => [['language_id' => $german->getKey(), 'title' => 'Neue Zeiten']]],
        languageId: $german->id,
    );

    $this->get($preview['url'])
        ->assertOk()
        ->assertSee('Neue Zeiten')
        ->assertSee('Der Leuchtturm')
        ->assertSee('Words of the theme: de')
        ->assertDontSee('Opening hours')
        // The notice speaks to the editor, not to a visitor.
        ->assertSee(__('capell-filament-peek::actions.preview.ribbon', locale: 'en'));

    expect(app()->getLocale())->toBe('en');
});

it('previews the language of the site when no other one is open, whichever was written first', function (): void {
    ['page' => $page] = previewPageInTwoLanguages(germanWrittenFirst: true);

    $this->get(CreatePagePreviewSnapshotAction::run(page: $page, formState: ['name' => 'Preview'])['url'])
        ->assertOk()
        ->assertSee('Opening hours')
        ->assertSee('The lighthouse')
        ->assertDontSee('Zeiten');
});
