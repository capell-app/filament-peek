<?php

declare(strict_types=1);

namespace Capell\FilamentPeek\Actions;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The page form with every field written as a save would write it. The editor holds its text as a tree on screen and
 * only turns it into HTML when the form is saved, so the state on screen cannot be drawn as a page. Nothing is
 * validated or saved, so a half-filled form can be previewed too.
 *
 * @method static array<string, mixed> run(EditPage $livewire)
 */
final class ReadPageFormAsSavedAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<string, mixed>
     */
    public function handle(EditPage $livewire): array
    {
        // Fields a save writes elsewhere, such as images, are missing from the snapshot but are still drawn.
        /** @var array<string, mixed> $state */
        $state = array_replace($livewire->data ?? [], $livewire->form->getStateSnapshot());

        // Translations are saved row by row, each by its own form.
        $repeater = $livewire->form->getComponentByStatePath('translations', withHidden: true);

        if ($repeater instanceof Repeater) {
            $state['translations'] = $this->translations($repeater);
        }

        return $state;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function translations(Repeater $repeater): array
    {
        $stored = $repeater->getCachedExistingRecords();
        $translations = [];

        foreach ($repeater->getItems() as $key => $item) {
            $fields = Arr::only($item->getStateSnapshot(), ['language_id', 'title', 'content', 'meta']);
            $record = $stored->get($key);

            $fields = $record instanceof Model
                ? $repeater->mutateRelationshipDataBeforeSave($fields, $record)
                : $repeater->mutateRelationshipDataBeforeCreate($fields);

            if ($fields !== null) {
                $translations[] = $fields;
            }
        }

        return $translations;
    }
}
