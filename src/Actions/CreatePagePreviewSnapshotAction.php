<?php

declare(strict_types=1);

namespace Capell\FilamentPeek\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\FilamentPeek\Bridges\PublishingStudio\PeekWorkspaceBridge;
use Capell\FilamentPeek\Concerns\ResolvesPreviewContext;
use Capell\FilamentPeek\Data\PagePreviewSnapshotData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use SplFileInfo;

/**
 * @method static array{snapshot: PagePreviewSnapshotData, url: string} run(Model&Pageable $page, array<string, mixed> $formState, ?int $languageId = null)
 */
final class CreatePagePreviewSnapshotAction
{
    use AsFake;
    use AsObject;
    use ResolvesPreviewContext;

    /**
     * @param  array<string, mixed>  $formState
     * @return array{snapshot: PagePreviewSnapshotData, url: string}
     */
    public function handle(Model&Pageable $page, array $formState, ?int $languageId = null): array
    {
        $user = $this->currentPreviewUser();

        abort_unless($user instanceof Model, 403);

        $token = Str::random(48);
        $snapshot = new PagePreviewSnapshotData(
            token: $token,
            userId: $this->previewUserIdentifier($user),
            pageId: $this->modelIntKey($page),
            formState: $formState,
            workspaceId: $this->currentWorkspaceId(),
            layoutBuilderState: resolve(StoreLayoutBuilderPreviewStateAction::class)->resolve($page, $user),
            pageType: $page instanceof Page ? null : $page->getMorphClass(),
            languageId: $languageId,
        );

        $payload = $snapshot->toArray();

        // A picture that was just added is an open file until the page is saved, and no cache can hold one.
        $payload['formState'] = $this->withoutNewFiles($snapshot->formState);

        $this->assertPreviewPayloadWithinLimit($payload, 'page_preview_snapshot');

        Cache::store($this->previewCacheStore())->put(
            $this->snapshotCacheKey($token),
            $payload,
            now()->addMinutes($this->previewTtlMinutes()),
        );

        $this->indexSnapshotToken($page, $token);

        return [
            'snapshot' => $snapshot,
            'url' => URL::temporarySignedRoute(
                'capell-filament-peek.preview',
                now()->addMinutes($this->previewTtlMinutes()),
                ['token' => $token],
            ),
        ];
    }

    /**
     * Remember which tokens exist for a page so a save can revoke them. The index
     * lives as long as the longest-lived token it lists.
     */
    private function indexSnapshotToken(Model $page, string $token): void
    {
        $store = Cache::store($this->previewCacheStore());
        $key = $this->pageSnapshotIndexCacheKey($page);
        $tokens = $store->get($key);
        $tokens = is_array($tokens) ? array_values(array_filter($tokens, is_string(...))) : [];
        $tokens[] = $token;

        $store->put($key, $tokens, now()->addMinutes($this->previewTtlMinutes()));
    }

    /**
     * The place of the file stays, so that a new picture is not taken for a removed one.
     *
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    private function withoutNewFiles(array $state): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => $this->withoutNewFiles($value),
            $value instanceof SplFileInfo => null,
            default => $value,
        }, $state);
    }

    private function currentWorkspaceId(): ?int
    {
        return PeekWorkspaceBridge::currentWorkspaceId();
    }
}
