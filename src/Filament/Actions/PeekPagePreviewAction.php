<?php

declare(strict_types=1);

namespace Capell\FilamentPeek\Filament\Actions;

use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\FilamentPeek\Actions\CreatePagePreviewSnapshotAction;
use Capell\FilamentPeek\Actions\ReadPageFormAsSavedAction;
use Capell\FilamentPeek\Exceptions\PreviewCannotBePrepared;
use Capell\FilamentPeek\Providers\FilamentPeekServiceProvider;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use SplFileInfo;

final class PeekPagePreviewAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('capell-filament-peek::actions.preview.label'))
            ->tooltip(__('capell-filament-peek::actions.preview.tooltip'))
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->authorize(fn (?Model $record): bool => $record instanceof Pageable && Gate::allows('update', $record))
            ->visible(fn (?Model $record): bool => $record instanceof Pageable && CapellCore::isPackageInstalled(FilamentPeekServiceProvider::$packageName))
            ->action(function (Model $record, EditPage $livewire): void {
                if (! $record instanceof Pageable) {
                    return;
                }

                $formState = ReadPageFormAsSavedAction::run($livewire);

                $snapshot = CreatePagePreviewSnapshotAction::run(
                    page: $record,
                    formState: $formState,
                    languageId: $this->openLanguageId($livewire),
                );

                $livewire->dispatch(
                    'open-capell-page-preview-modal',
                    modalTitle: __('capell-filament-peek::actions.preview.modal_title'),
                    scopeLabel: __('capell-filament-peek::actions.preview.scope_label'),
                    subjectLabel: $this->subjectLabel($record, $formState),
                    ttlLabel: $this->holdsNewFile($formState)
                        ? __('capell-filament-peek::actions.preview.new_picture_notice')
                        : __('capell-filament-peek::actions.preview.ttl_notice', [
                            'minutes' => $this->previewTtlMinutes(),
                        ]),
                    iframeUrl: $snapshot['url'],
                    livewireId: $livewire->getId(),
                );
            });
    }

    public static function getDefaultName(): string
    {
        return 'peekPagePreview';
    }

    /** @param  array<string, mixed>  $parameters */
    public function call(array $parameters = []): mixed
    {
        try {
            return parent::call($parameters);
        } catch (PreviewCannotBePrepared $exception) {
            Notification::make()->danger()->title($exception->getMessage())->persistent()->send();

            return null;
        }
    }

    /** The language whose tab is open in the page form, so that the preview shows the words in front of the editor. */
    private function openLanguageId(EditPage $livewire): ?int
    {
        $languages = $livewire->form->getComponentByStatePath('translations', withHidden: true);

        if (! $languages instanceof RepeaterTabs) {
            return null;
        }

        $rows = $languages->getState();
        $row = is_array($rows) ? (array_values($rows)[$languages->getActiveTab() - 1] ?? null) : null;
        $languageId = is_array($row) ? ($row['language_id'] ?? null) : null;

        return is_numeric($languageId) ? (int) $languageId : null;
    }

    /**
     * @param  array<string, mixed>  $formState
     */
    private function subjectLabel(Pageable $record, array $formState): string
    {
        $name = $formState['name'] ?? null;

        if (is_string($name) && trim($name) !== '') {
            return $name;
        }

        return (string) ($record->name ?? '');
    }

    private function previewTtlMinutes(): int
    {
        $minutes = config('capell-filament-peek.preview.ttl_minutes', 15);

        return is_int($minutes) && $minutes > 0 ? $minutes : 15;
    }

    /**
     * @param  array<array-key, mixed>  $state
     */
    private function holdsNewFile(array $state): bool
    {
        foreach ($state as $value) {
            if ($value instanceof SplFileInfo || (is_array($value) && $this->holdsNewFile($value))) {
                return true;
            }
        }

        return false;
    }
}
