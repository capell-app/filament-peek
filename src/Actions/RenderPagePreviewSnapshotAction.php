<?php

declare(strict_types=1);

namespace Capell\FilamentPeek\Actions;

use Capell\Core\Contracts\Capabilities\LayoutWidgetHost;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\FilamentPeek\Bridges\PublishingStudio\PeekWorkspaceBridge;
use Capell\FilamentPeek\Data\LayoutBuilderPreviewStateData;
use Capell\FilamentPeek\Data\PagePreviewSnapshotData;
use Capell\Frontend\Actions\BuildPublicPageRenderDataAction;
use Capell\Frontend\Actions\BuildPublicRenderPerformanceReportAction;
use Capell\Frontend\Actions\ResolveFrontendRuntimeAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\FileViewFinder;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class RenderPagePreviewSnapshotAction
{
    use AsFake;
    use AsObject;

    public function handle(PagePreviewSnapshotData $snapshot): Response
    {
        return $this->withWorkspaceContext($snapshot, fn (): Response => $this->renderSnapshot($snapshot));
    }

    private function renderSnapshot(PagePreviewSnapshotData $snapshot): Response
    {
        $class = $this->pageClass($snapshot);
        $record = new $class;
        $page = $class::query()
            // An article has fewer relations than a page.
            ->with(array_values(array_filter([
                'blueprint',
                'layout.theme.blueprint',
                'media',
                'image',
                'pageUrl.siteDomain',
                'pageUrls.siteDomain',
                'site.blueprint',
                'site.language',
                'site.logo',
                'site.logoInverted',
                'site.siteDomains.language',
                'site.theme.blueprint',
                'site.translations.language',
                'socialImage',
                'translations.language',
                'type',
            ], static fn (string $relation): bool => $record->isRelation(Str::before($relation, '.')))))
            ->findOrFail($snapshot->pageId);

        abort_unless($page instanceof Pageable, 404);

        // The preview is a request of its own, so the rights a person holds on the page's site are asked for here.
        $user = Auth::user();
        $previewPage = PermissionTeamContext::run($page->site_id, function () use ($page, $snapshot): Model&Pageable {
            Gate::authorize('update', $page);

            return $this->previewPage($page, $snapshot);
        }, $user instanceof Model ? $user : null);
        $site = $previewPage->site;

        abort_unless($site instanceof Site, 404);

        $language = $previewPage->translation->language ?? $site->language;
        $layout = $previewPage->layout;
        $theme = $layout->theme ?? $site->theme;

        abort_unless($language instanceof Language, 404);
        abort_unless($layout instanceof Layout, 404);

        // The site's own words, such as its name in the header, follow the language of the page.
        $site->setRelation('translation', $site->translationFor($language) ?? $site->contextTranslation());

        $localeScope = resolve(FrontendLocaleScope::class);
        $finder = view()->getFinder();
        throw_unless($finder instanceof FileViewFinder, LogicException::class, 'The preview view finder must support theme namespaces.');
        $originalThemePaths = $finder->getHints()['capell'] ?? [];
        $previousContextReader = $this->resolvedInstance(FrontendContextReader::class);

        try {
            $localeScope->apply(filled($language->locale) ? (string) $language->locale : (string) $language->code);
            $this->registerThemeViews($theme, $finder);
            $state = $snapshot->layoutBuilderState;
            $renderPreview = function () use ($site, $language, $previewPage, $layout, $theme): Response {
                $context = $this->seedFrontendContext(
                    $site,
                    $language,
                    $previewPage,
                    $layout,
                    $theme,
                    $this->previewSiteDomain($site, $previewPage, $language),
                );
                $response = $this->render($context, $previewPage, $site, $language, $layout, $theme);

                return $response instanceof Response ? $response : $response->toResponse(request());
            };

            // Unsaved Layout Builder edits render through whichever package hosts layout widgets;
            // the host forgets them once the render ends.
            $response = $state instanceof LayoutBuilderPreviewStateData && $previewPage instanceof Page
                ? resolve(LayoutWidgetHost::class)->withPreviewWidgets($previewPage, $language, $state->containers, $state->assets, static fn (bool $registered): Response => $renderPreview())
                : $renderPreview();
        } finally {
            $finder->flush();
            $finder->replaceNamespace('capell', $originalThemePaths);
            $this->restoreFrontendContextReader($previousContextReader);
            $localeScope->restore();
        }

        return $this->withPreviewRibbon($response);
    }

    /** @return class-string<Model> */
    private function pageClass(PagePreviewSnapshotData $snapshot): string
    {
        if ($snapshot->pageType === null) {
            return Page::class;
        }

        $class = Relation::getMorphedModel($snapshot->pageType) ?? $snapshot->pageType;
        abort_unless(is_subclass_of($class, Model::class) && is_subclass_of($class, Pageable::class), 404);

        return $class;
    }

    private function previewPage(Model&Pageable $page, PagePreviewSnapshotData $snapshot): Model&Pageable
    {
        $previewPage = clone $page;
        $previewPage->exists = true;
        $previewPage->forceFill($this->pageAttributes($page, $snapshot->formState));

        $site = $page->site;
        $layout = $this->resolveLayout($page, $previewPage, $snapshot);
        $translations = $this->previewTranslations($page, $previewPage, $snapshot->formState);
        $translation = $this->currentTranslation($page, $translations, $snapshot->languageId);
        $pageUrls = $this->previewPageUrls($page, $translation);
        $media = $this->previewMedia($page, $snapshot->formState);

        $previewPage->setRelation('site', $site);
        $previewPage->setRelation('layout', $layout);
        $previewPage->setRelation('translations', $translations);
        $previewPage->setRelation('translation', $translation);
        $previewPage->setRelation('pageUrls', $pageUrls);
        $previewPage->setRelation('pageUrl', $pageUrls->firstWhere('language_id', $translation?->language_id) ?? $pageUrls->first());
        $previewPage->setRelation('media', $media);

        // Read again, because the form says which library picture is chosen now. An event has none. An upload may be unsaved,
        // so it comes from the form's files.
        $chosen = $this->libraryPicture($page, $previewPage->unsetRelation('image'));
        $previewPage->setRelation('image', $chosen instanceof MediaContract && ! $chosen instanceof Media
            ? $chosen
            : $media->firstWhere('collection_name', MediaCollectionEnum::Image->value));
        $previewPage->setRelation('socialImage', $media->firstWhere('collection_name', MediaCollectionEnum::SocialImage->value));

        if ($page->relationLoaded('blueprint')) {
            $previewPage->setRelation('blueprint', $page->blueprint);
        }

        return $previewPage;
    }

    /**
     * What the form changes on the page. A page stays on its site, so the site is not among them.
     *
     * @param  array<string, mixed>  $formState
     * @return array<string, mixed>
     */
    private function pageAttributes(Model&Pageable $page, array $formState): array
    {
        $attributes = Arr::only($formState, [
            // An article or event has fields of its own, such as its writer.
            ...$page instanceof Page ? [] : array_diff($page->getFillable(), ['site_id']),
            'admin',
            'layout_id',
            'meta',
            'name',
            'order',
            'parent_id',
            'uuid',
            'visible_from',
            'visible_until',
            'blueprint_id',
        ]);

        $parentId = $attributes['parent_id'] ?? null;

        if (filled($parentId) && (int) $parentId !== (int) $page->parent_id && ! $this->isOnSiteOf($page, $parentId)) {
            unset($attributes['parent_id']);
        }

        return $attributes;
    }

    private function isOnSiteOf(Model&Pageable $page, mixed $parentId): bool
    {
        return is_numeric($parentId)
            && $page::query()->whereKey((int) $parentId)->where('site_id', $page->site_id)->exists();
    }

    private function resolveLayout(Model&Pageable $page, Model&Pageable $previewPage, PagePreviewSnapshotData $snapshot): ?Layout
    {
        $layoutId = $snapshot->layoutBuilderState->layoutId ?? (int) $previewPage->layout_id;
        $loadedLayout = $page->layout;

        $layout = ((int) $page->layout_id === $layoutId && $page->relationLoaded('layout') && $loadedLayout instanceof Layout)
            ? clone $loadedLayout
            : Layout::query()->with('theme')->find($layoutId);

        // A layout the page could not be saved with, or one that is gone, is not drawn: the page keeps its own.
        if ($layoutId !== (int) $page->layout_id && (! $layout instanceof Layout || ! $this->mayUseLayout($page, $layout))) {
            $previewPage->setAttribute('layout_id', $page->layout_id);

            return $loadedLayout instanceof Layout ? clone $loadedLayout : null;
        }

        if (! $layout instanceof Layout) {
            return null;
        }

        if ($snapshot->layoutBuilderState instanceof LayoutBuilderPreviewStateData) {
            $layout->setAttribute('containers', $snapshot->layoutBuilderState->containers);
        }

        return $layout;
    }

    private function mayUseLayout(Model&Pageable $page, Layout $layout): bool
    {
        return ($layout->site_id === null || (int) $layout->site_id === (int) $page->site_id)
            && SiteAccess::forActor(Auth::user(), acrossAssignedSites: true)->canUseLayout($layout);
    }

    /** The library picture the form names, when this person may choose it. Otherwise the page keeps the one it has. */
    private function libraryPicture(Model&Pageable $page, Model&Pageable $previewPage): ?Model
    {
        $chosen = $previewPage->getRelationValue('image');

        if (! $chosen instanceof Model) {
            return null;
        }

        if ($chosen instanceof Media || Gate::allows('view', $chosen)) {
            return $chosen;
        }

        $saved = $page->getRelationValue('image');

        return $saved instanceof Model ? $saved : null;
    }

    private function mayUseMedia(Model&Pageable $page, Media $media): bool
    {
        return $page->is($media->model)
            || SiteAccess::forActor(Auth::user(), acrossAssignedSites: true)->canUseMedia($media);
    }

    /**
     * @param  array<string, mixed>  $formState
     * @return EloquentCollection<int, Translation>
     */
    private function previewTranslations(Model&Pageable $page, Model&Pageable $previewPage, array $formState): EloquentCollection
    {
        $translations = new EloquentCollection($page->relationLoaded('translations')
            ? $page->translations->map(function (Model $translation): Translation {
                throw_unless($translation instanceof Translation);

                return clone $translation;
            })
                ->all()
            : []);

        $stateTranslations = is_array($formState['translations'] ?? null) ? $formState['translations'] : [];

        foreach ($stateTranslations as $stateTranslation) {
            if (! is_array($stateTranslation)) {
                continue;
            }

            $languageId = isset($stateTranslation['language_id']) ? (int) $stateTranslation['language_id'] : null;

            if ($languageId === null) {
                continue;
            }

            $translation = $translations->first(
                fn (Translation $candidate): bool => (int) $candidate->language_id === $languageId,
            ) ?? new Translation;

            $translation->exists = true;
            $translation->forceFill(Arr::only($stateTranslation, ['content', 'language_id', 'meta', 'title']));
            $translation->setAttribute('translatable_type', $previewPage->getMorphClass());
            $translation->setAttribute('translatable_id', $previewPage->getKey());

            if (! $translation->relationLoaded('language')) {
                $language = Language::query()->find($languageId);
                if ($language instanceof Language) {
                    $translation->setRelation('language', $language);
                }
            }

            $translations = new EloquentCollection($translations->reject(
                fn (Translation $candidate): bool => (int) $candidate->language_id === $languageId,
            )->push($translation)->values()->all());
        }

        return $translations;
    }

    /**
     * The language that is open in the form, or else the site's own.
     *
     * @param  EloquentCollection<int, Translation>  $translations
     */
    private function currentTranslation(Model&Pageable $page, EloquentCollection $translations, ?int $languageId): ?Translation
    {
        // The Pageable contract does not promise contextTranslation(), which pages, articles and events all have.
        $current = method_exists($page, 'contextTranslation') ? $page->contextTranslation() : $page->translation;
        $currentLanguageId = $languageId ?? ($current instanceof Translation ? $current->language_id : null);

        if ($currentLanguageId !== null) {
            $translation = $translations->first(
                fn (Translation $candidate): bool => (int) $candidate->language_id === (int) $currentLanguageId,
            );

            if ($translation instanceof Translation) {
                return $translation;
            }
        }

        return $translations->first();
    }

    /**
     * @return EloquentCollection<int, PageUrl>
     */
    private function previewPageUrls(Model&Pageable $page, ?Translation $translation): EloquentCollection
    {
        $pageUrls = (new PageUrl)->newCollection($page->relationLoaded('pageUrls')
            ? $page->pageUrls->map(fn (PageUrl $pageUrl): PageUrl => clone $pageUrl)
                ->all()
            : []);

        if ($translation instanceof Translation) {
            $pageUrls->each(function (PageUrl $pageUrl) use ($translation): void {
                if ((int) $pageUrl->language_id !== (int) $translation->language_id) {
                    return;
                }

                $pageUrl->setRelation('translation', $translation);
            });
        }

        return $pageUrls;
    }

    private function registerThemeViews(?Theme $theme, FileViewFinder $finder): void
    {
        if (! $theme instanceof Theme || $theme->key === '') {
            return;
        }

        // Theme overrides take priority while other packages' components
        // remain available for this preview only.
        new ThemeViewRegistrar($finder)->register(
            array_values([
                ...resolve(ThemeChainResolver::class)->resolve($theme),
                ...array_filter($finder->getHints()['capell'] ?? [], is_string(...)),
            ]),
            $theme->key,
        );
    }

    private function seedFrontendContext(
        Site $site,
        Language $language,
        Model&Pageable $page,
        Layout $layout,
        ?Theme $theme,
        ?SiteDomain $siteDomain,
    ): FrontendState {
        $state = resolve(FrontendState::class)
            ->withSite($site)
            ->withLanguage($language)
            ->withPage($page)
            ->withLayout($layout)
            ->withParams([])
            ->withSlug(null)
            ->setFrontendData('renderAudience', FrontendRenderAudience::Preview);

        if ($theme instanceof Theme) {
            $state->withTheme($theme);
        }

        if ($siteDomain instanceof SiteDomain) {
            $site->setRelation('siteDomain', $siteDomain);
            $state->withDomain($siteDomain);
        }

        app()->instance(FrontendContextReader::class, $state);

        return $state;
    }

    private function previewSiteDomain(Site $site, Model&Pageable $page, Language $language): ?SiteDomain
    {
        $pageDomain = $page->relationLoaded('pageUrl')
            ? $page->pageUrl?->siteDomain
            : null;

        if ($pageDomain instanceof SiteDomain) {
            $pageDomainLanguageId = filter_var($pageDomain->getAttribute('language_id'), FILTER_VALIDATE_INT);
            $languageId = filter_var($language->getKey(), FILTER_VALIDATE_INT);

            if (is_int($pageDomainLanguageId) && is_int($languageId) && $pageDomainLanguageId === $languageId) {
                return $pageDomain;
            }
        }

        if (! $site->relationLoaded('siteDomains')) {
            return null;
        }

        return $site->siteDomains->firstWhere('language_id', $language->getKey())
            ?? $site->siteDomains->firstWhere('default', true)
            ?? $site->siteDomains->first();
    }

    private function render(
        FrontendContextReader $context,
        Model&Pageable $page,
        Site $site,
        Language $language,
        Layout $layout,
        ?Theme $theme,
    ): Response|Responsable {
        $runtimeResolution = ResolveFrontendRuntimeAction::run($context);
        $renderContext = new FrontendRenderContextData(
            page: $page,
            site: $site,
            language: $language,
            layout: $layout,
            theme: $theme,
        );

        $renderer = resolve(FrontendResponseRendererRegistry::class)->forRuntime($runtimeResolution->runtime);

        throw_if($renderer === null, RuntimeException::class, 'No Capell frontend renderer is available for Filament Peek preview.');

        $renderContext->runtimeManifest = $runtimeResolution->runtimeManifest;
        $publicRenderData = BuildPublicPageRenderDataAction::run($renderContext);
        $renderContext->publicRenderData = $publicRenderData;

        resolve(RenderHookRegistry::class);
        Event::dispatch(new FrontendRenderPreparing($context, $renderContext));

        $context->setFrontendData('runtimeManifest', $runtimeResolution->runtimeManifest);
        $context->setFrontendData('publicPageRenderData', $publicRenderData);
        $context->setFrontendData('resourcePlan', $publicRenderData->resourcePlan);
        $context->setFrontendData('mediaHints', $publicRenderData->mediaHints);
        $context->setFrontendData(
            'lcpMediaUrl',
            isset($publicRenderData->mediaHints[0])
                ? $publicRenderData->mediaHints[0]->url
                : null,
        );
        $context->setFrontendData(
            'performanceReport',
            BuildPublicRenderPerformanceReportAction::run($renderContext->publicRenderData, $renderContext),
        );

        return $renderer->render($renderContext);
    }

    private function withPreviewRibbon(Response $response): Response
    {
        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return $response;
        }

        $ribbon = view('capell-filament-peek::preview-ribbon')->render();
        $bodyPattern = <<<'REGEX'
~<body(?=[\s>])(?:[^'">]|"[^"]*"|'[^']*')*>~i
REGEX;
        $contentWithRibbon = preg_replace_callback(
            $bodyPattern,
            static fn (array $matches): string => $matches[0] . $ribbon,
            $content,
            1,
            $bodyCount,
        );

        if ($contentWithRibbon === null) {
            throw new RuntimeException('Unable to insert the private preview notice.');
        }

        $content = $bodyCount > 0 ? $contentWithRibbon : $ribbon . $content;

        $response->setContent($content);

        return $response;
    }

    /**
     * @param  class-string  $abstract
     */
    private function resolvedInstance(string $abstract): ?object
    {
        if (! app()->resolved($abstract)) {
            return null;
        }

        $instance = resolve($abstract);

        return is_object($instance) ? $instance : null;
    }

    private function restoreFrontendContextReader(?object $contextReader): void
    {
        $this->restoreInstance(FrontendContextReader::class, $contextReader);
    }

    /**
     * @param  class-string  $abstract
     */
    private function restoreInstance(string $abstract, ?object $instance): void
    {
        if ($instance !== null) {
            app()->instance($abstract, $instance);

            return;
        }

        app()->forgetInstance($abstract);
    }

    /**
     * @param  array<string, mixed>  $formState
     * @return EloquentCollection<int, Media>
     */
    private function previewMedia(Model&Pageable $page, array $formState): EloquentCollection
    {
        $media = [];
        $pageMedia = $page->getRelation('media');

        if ($page->relationLoaded('media') && $pageMedia instanceof EloquentCollection) {
            foreach ($pageMedia as $candidate) {
                if ($candidate instanceof Media) {
                    $media[] = clone $candidate;
                }
            }
        }

        $media = $this->newMediaCollection($media);

        foreach ([
            'image' => MediaCollectionEnum::Image,
            'social_image' => MediaCollectionEnum::SocialImage,
            'socialImage' => MediaCollectionEnum::SocialImage,
        ] as $field => $collection) {
            if (! array_key_exists($field, $formState)) {
                continue;
            }

            if (blank($formState[$field])) {
                // The picture was removed in the form, and saving would delete it.
                $media = $this->newMediaCollection(array_values($media
                    ->reject(fn (Media $candidate): bool => $candidate->collection_name === $collection->value)
                    ->all()));

                continue;
            }

            $previewMedia = $this->mediaFromFieldState($formState[$field], $collection);

            if (! $previewMedia instanceof Media || ! $this->mayUseMedia($page, $previewMedia)) {
                continue;
            }

            $previewMedia = clone $previewMedia;
            $previewMedia->setAttribute('collection_name', $collection->value);
            $previewMedia->setAttribute('model_type', $page->getMorphClass());
            $previewMedia->setAttribute('model_id', $page->getKey());

            $media = $this->newMediaCollection(array_values($media
                ->reject(fn (Media $candidate): bool => $candidate->collection_name === $collection->value)
                ->push($previewMedia)
                ->values()
                ->all()));
        }

        return $media;
    }

    /**
     * @param  list<Media>  $media
     * @return EloquentCollection<int, Media>
     */
    private function newMediaCollection(array $media): EloquentCollection
    {
        return new EloquentCollection($media);
    }

    private function mediaFromFieldState(mixed $state, MediaCollectionEnum $collection): ?Media
    {
        $uuid = $this->firstUuid($state);

        if ($uuid === null) {
            return null;
        }

        return Media::query()
            ->where('uuid', $uuid)
            ->where('collection_name', $collection->value)
            ->first();
    }

    private function firstUuid(mixed $state): ?string
    {
        if (is_string($state) && preg_match('/^[0-9a-fA-F-]{36}$/', $state) === 1) {
            return $state;
        }

        if (! is_array($state)) {
            return null;
        }

        foreach ($state as $key => $value) {
            if (is_string($key) && preg_match('/^[0-9a-fA-F-]{36}$/', $key) === 1) {
                return $key;
            }

            $uuid = $this->firstUuid($value);

            if ($uuid !== null) {
                return $uuid;
            }
        }

        return null;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withWorkspaceContext(PagePreviewSnapshotData $snapshot, callable $callback): mixed
    {
        return PeekWorkspaceBridge::runInWorkspace($snapshot->workspaceId, $callback);
    }
}
