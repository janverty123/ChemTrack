<?php

namespace App\Filament\Resources\Programmes\Pages;

use App\Filament\Actions\OpenCycleTwo;
use App\Filament\Resources\Programmes\ProgrammeResource;
use App\Models\Activity;
use App\Models\Attempt;
use App\Services\CycleProgress;
use App\Services\Learning;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditProgramme extends EditRecord
{
    use ReportsProgrammeSaveErrors;

    protected static string $resource = ProgrammeResource::class;

    private const TYPES = ['pre_test', 'lesson', 'checkpoint', 'video', 'post_test'];

    /**
     * Activities the teacher confirmed in the modal. Only server code sets it, and it is cleared after the save.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $confirmedActivityIds = [];

    /**
     * Activities listed in the open confirmation modal.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $pendingActivityIds = [];

    /**
     * Stages (cycle:stage) whose new activities the teacher confirmed, and those shown in the open modal.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $confirmedStages = [];

    /**
     * @var array<int, string>
     */
    #[Locked]
    public array $pendingStages = [];

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        try {
            $plan = $this->planStartedEdits();
            $ids = array_keys($plan['edits']);
            if (array_diff($ids, $this->confirmedActivityIds) !== [] || array_diff($plan['stages'], $this->confirmedStages) !== []) {
                $this->pendingActivityIds = $ids;
                $this->pendingStages = $plan['stages'];
                $this->mountAction('confirmStartedEdits');

                return;
            }
            Activity::acknowledgingStartedEdits($ids, fn () => parent::save($shouldRedirect, $shouldSendSavedNotification), $plan['stages']);
        } catch (ValidationException $exception) {
            $this->reportSaveError($exception);

            throw $exception;
        }
    }

    public function confirmStartedEditsAction(): Action
    {
        return Action::make('confirmStartedEdits')->color('warning')
            ->modalHeading('Save changes that affect student work?')
            ->modalContent(fn () => view('filament.programmes.started-edits-warning', $this->planStartedEdits()))
            ->modalSubmitActionLabel('Save changes')->modalWidth('2xl')
            ->action(function () {
                $this->confirmedActivityIds = $this->pendingActivityIds;
                $this->confirmedStages = $this->pendingStages;
                try {
                    $this->save();
                } finally {
                    $this->confirmedActivityIds = [];
                    $this->pendingActivityIds = [];
                    $this->confirmedStages = [];
                    $this->pendingStages = [];
                }
            });
    }

    /**
     * Compares the unsaved form with the stored activities.
     *
     * @return array{edits: array<int, array{title: string, cycle: int, students: int, notes: array<int, string>}>, additions: array<int, string>, stages: array<int, string>}
     */
    private function planStartedEdits(): array
    {
        $state = $this->form->getRawState();
        $activities = $this->getRecord()->activities()->get()->keyBy('id');
        $counts = Activity::studentCounts($activities->keys()->all());
        $seen = [];
        $edits = [];
        $added = [];
        foreach ([1, 2] as $cycle) {
            foreach (self::TYPES as $type) {
                foreach ((array) ($state['cycle'.$cycle.'_'.$type] ?? []) as $key => $item) {
                    $id = str_starts_with((string) $key, 'record-') ? (int) substr((string) $key, 7) : 0;
                    if (! $activities->has($id)) {
                        $added[] = [$cycle, $type, (string) (((array) $item)['title'] ?? '')];

                        continue;
                    }
                    $seen[] = $id;
                    if (isset($counts[$id]) && ($notes = $this->changeNotes($activities[$id], (array) $item, $cycle, $type)) !== []) {
                        $edits[$id] = ['title' => (string) $activities[$id]->title, 'cycle' => $cycle, 'students' => $counts[$id], 'notes' => $notes];
                    }
                }
            }
        }
        foreach ($activities as $id => $activity) {
            if (isset($counts[$id]) && ! in_array($id, $seen, true)) {
                throw ValidationException::withMessages(['activity' => '"'.$activity->title.'" has student work, so it cannot be removed. Edit it instead; student records are never deleted.']);
            }
        }

        $additions = $this->additionNotes($added);

        return ['edits' => $edits, 'additions' => array_values($additions), 'stages' => array_keys($additions)];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<int, string>
     */
    private function changeNotes(Activity $activity, array $item, int $cycle, string $type): array
    {
        $old = Activity::normalizedContent(array_merge($activity->getAttributes(), ['questions' => $activity->questions]));
        $attributes = array_merge($old, array_intersect_key($item, array_flip(Activity::CONTENT_FIELDS)), ['cycle' => $cycle, 'type' => $type]);
        $attributes['questions'] = $this->questionsFromForm($item['questions'] ?? $old['questions']);
        $attributes['document_path'] = is_array($item['document_path'] ?? null) ? $this->firstFile($item['document_path']) : ($item['document_path'] ?? $old['document_path']);
        // Fields hidden by the chosen format are not saved, so they cannot change.
        if (in_array($type, ['pre_test', 'post_test'], true)) {
            $key = ($item['assessment_source'] ?? 'native') === 'google_forms' ? 'questions' : 'google_form_url';
            $attributes[$key] = $old[$key];
        }
        // The form resolves forms.gle short links over the network when saving, so a short link will change.
        if (is_string($attributes['google_form_url'] ?? null) && preg_match('~^https://forms\.gle/[A-Za-z0-9_-]+/?$~', trim($attributes['google_form_url']))) {
            $attributes['google_form_url'] = 'short link to be resolved';
        }
        $new = Activity::normalizedContent($attributes);
        $changed = array_keys(array_filter($new, fn ($value, $field) => $value !== $old[$field], ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return [];
        }
        $notes = [];
        if (in_array('questions', $changed, true)) {
            $unsubmitted = Attempt::where('activity_id', $activity->id)->whereNull('submitted_at')->count();
            $notes[] = 'The questions change. Saved but unsubmitted answers ('.$unsubmitted.') are cleared so they cannot match the wrong question. Submitted answers and scores are kept.';
        }
        if (array_intersect(['content', 'document_path'], $changed) !== [] && $type === 'lesson') {
            $notes[] = 'Students who already started this reading begin again at the new version. Their completions stay.';
        }
        $others = array_diff($changed, ['questions', 'content', 'document_path']);
        if ($others !== [] || ($notes === [] && $changed !== [])) {
            $notes[] = 'Other details change ('.implode(', ', str_replace('_', ' ', $others ?: $changed)).'). Students keep their completions and scores.';
        }

        return $notes;
    }

    /**
     * @param  array<int|string, mixed>  $files
     */
    private function firstFile(array $files): ?string
    {
        $file = reset($files);

        return $file === false ? null : (is_string($file) ? $file : 'pending-upload');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function questionsFromForm(mixed $questions): array
    {
        return array_values(array_map(function ($question) {
            $question = (array) $question;
            $question['options'] = array_values(array_map(fn ($option) => is_array($option) ? (string) reset($option) : (string) $option, (array) ($question['options'] ?? [])));

            return $question;
        }, (array) $questions));
    }

    /**
     * Notes for new activities added to a stage where students already completed work, keyed by stage.
     *
     * @param  array<int, array{0: int, 1: string, 2: string}>  $added
     * @return array<string, string>
     */
    private function additionNotes(array $added): array
    {
        $progress = app(CycleProgress::class);
        $learning = app(Learning::class);
        $programme = $this->getRecord()->load('activities', 'students');
        $notes = [];
        foreach ($added as [$cycle, $type]) {
            $key = Activity::stageKey($cycle, $type);
            if (isset($notes[$key]) || Activity::stageCompleterIds($programme->id, $cycle, $type) === []) {
                continue;
            }
            $stage = $progress->stage(new Activity(['type' => $type]));
            $finished = 0;
            foreach ($programme->students as $student) {
                $finished += $progress->summary($programme, $cycle, $learning->completedIds($student))['stages'][$stage]['complete'] ? 1 : 0;
            }
            $note = $cycle === 1
                ? 'Students who have not entered Cycle 2 yet will have to complete the new activity first. Students already working in Cycle 2 are not blocked.'
                : 'Students must complete the new activity before moving past it.';
            $notes[$key] = $finished.' '.str('student')->plural($finished).' finished the '.CycleProgress::STAGES[$stage].' in Cycle '.$cycle.'. '.$note;
        }

        return $notes;
    }

    protected function getHeaderActions(): array
    {
        return [
            OpenCycleTwo::make(),
            Action::make('progress')->label('Student progress')->url(fn () => '/teacher/programmes/'.$this->getRecord()->id.'/results'),
            Action::make('enrolment')->label('Manage enrolment')->color('gray')->url(ProgrammeResource::getUrl()),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $this->ensurePublishable($this->record);
    }
}
