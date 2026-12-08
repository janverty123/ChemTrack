<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class Activity extends Model
{
    protected $fillable = ['programme_id', 'title', 'type', 'position', 'content', 'video_url', 'questions', 'cycle', 'document_path', 'assessment_source', 'google_form_url'];

    protected $hidden = ['questions'];

    protected function casts(): array
    {
        return ['questions' => 'array', 'cycle' => 'integer'];
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(Programme::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $activity) {
            if ($activity->exists && $activity->changesStudentFacingContent()) {
                $activity->ensureStartedEditAcknowledged();
            }
            validator($activity->getAttributes(), [
                'type' => 'required|in:lesson,pre_test,checkpoint,video,post_test',
                'cycle' => 'nullable|integer|in:1,2',
                'video_url' => 'nullable|url:https|max:2048',
                'assessment_source' => 'sometimes|in:native,google_forms',
                'google_form_url' => ['nullable', 'url:https', 'max:2048', 'regex:~^https://(?:docs\.google\.com/forms/|forms\.gle/)~'],
                'document_path' => ['nullable', 'max:255', 'regex:~^modules/[a-zA-Z0-9_./-]+\.pdf$~'],
            ])->validate();
            if ($activity->document_path && (str_contains($activity->document_path, '..') || $activity->type !== 'lesson')) {
                throw ValidationException::withMessages(['document_path' => 'Choose a private module PDF for a reading part.']);
            }
            if ($activity->assessment_source === 'google_forms' && ! in_array($activity->type, ['pre_test', 'post_test'], true)) {
                throw ValidationException::withMessages(['assessment_source' => 'Google Forms is available for the research pre-test and post-test.']);
            }
            if (! in_array($activity->type, ['lesson', 'video']) && $activity->assessment_source !== 'google_forms') {
                validator(['questions' => $activity->questions], [
                    'questions' => 'required|array|min:1|max:100',
                    'questions.*.prompt' => 'required|string|max:2000',
                    'questions.*.options' => 'required|array|min:2|max:5',
                    'questions.*.options.*' => 'required|string|max:1000',
                    'questions.*.correct' => 'required|integer|min:0',
                ])->validate();
                foreach ($activity->questions as $question) {
                    if (! array_key_exists((int) $question['correct'], $question['options'])) {
                        throw ValidationException::withMessages(['questions' => 'The correct option must exist.']);
                    }
                }
            }
        });
        static::creating(function (self $activity) {
            $activity->ensureStageAdditionAcknowledged();
        });
        static::updated(function (self $activity) {
            if ($activity->questionsChanged()) {
                // Saved answers are stored by question position, so they cannot be kept once the questions change.
                Attempt::where('activity_id', $activity->id)->whereNull('submitted_at')->update(['answers' => json_encode([]), 'saved_at' => null]);
            }
        });
        static::deleting(function (self $activity) {
            Programme::whereKey($activity->programme_id)->lockForUpdate()->first();
            if ($activity->hasStudentWork(true)) {
                throw ValidationException::withMessages(['activity' => '"'.$activity->title.'" has student work, so it cannot be removed. Edit it instead; student records are never deleted.']);
            }
        });
    }

    /**
     * Fields that change what a student sees or what their saved work means. Position is excluded.
     *
     * @var array<int, string>
     */
    public const CONTENT_FIELDS = ['title', 'type', 'cycle', 'content', 'video_url', 'questions', 'document_path', 'assessment_source', 'google_form_url'];

    /** @var array<int, int>|null */
    private static ?array $acknowledgedStartedEdits = null;

    /** @var array<int, string>|null */
    private static ?array $acknowledgedStages = null;

    /**
     * Runs the callback with a teacher's explicit confirmation for the given activities. The scope ends
     * with the callback, so the confirmation never leaks into another save, request or test.
     *
     * @param  array<int, int>  $activityIds
     * @param  array<int, string>  $stageKeys  Stages (see stageKey) that may receive a new activity.
     */
    public static function acknowledgingStartedEdits(array $activityIds, Closure $callback, array $stageKeys = []): mixed
    {
        $previous = [self::$acknowledgedStartedEdits, self::$acknowledgedStages];
        self::$acknowledgedStartedEdits = array_map('intval', $activityIds);
        self::$acknowledgedStages = $stageKeys;
        try {
            return $callback();
        } finally {
            [self::$acknowledgedStartedEdits, self::$acknowledgedStages] = $previous;
        }
    }

    /**
     * Cycle and stage a type belongs to, e.g. "1:module". Readings and module assessments share the module stage.
     */
    public static function stageKey(?int $cycle, string $type): string
    {
        return ($cycle ?: 1).':'.(in_array($type, ['lesson', 'checkpoint'], true) ? 'module' : $type);
    }

    /**
     * Students with a completion or submitted attempt on any activity in this cycle and stage.
     *
     * @return array<int, int>
     */
    public static function stageCompleterIds(int $programmeId, int $cycle, string $type, bool $locking = false): array
    {
        $types = in_array($type, ['lesson', 'checkpoint'], true) ? ['lesson', 'checkpoint'] : [$type];
        $ids = static::where('programme_id', $programmeId)->whereIn('type', $types)
            ->where(fn ($query) => $cycle === 1 ? $query->where('cycle', 1)->orWhereNull('cycle') : $query->where('cycle', $cycle))->pluck('id');
        $lock = fn ($query) => $locking ? $query->lockForUpdate() : $query;

        return $lock(Completion::whereIn('activity_id', $ids))->pluck('user_id')
            ->merge($lock(Attempt::whereIn('activity_id', $ids)->whereNotNull('submitted_at'))->pluck('user_id'))->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function normalizedContent(array $attributes): array
    {
        $normalized = [];
        foreach (self::CONTENT_FIELDS as $field) {
            $value = $attributes[$field] ?? null;
            $normalized[$field] = match ($field) {
                'questions' => self::normalizedQuestions($value),
                'cycle' => (int) ($value ?: 1),
                'assessment_source' => $value ?: 'native',
                default => is_string($value) && trim($value) === '' ? null : $value,
            };
        }

        return $normalized;
    }

    /**
     * @return array<int, array{prompt: string, options: array<int, string>, correct: int}>
     */
    public static function normalizedQuestions(mixed $questions): array
    {
        return array_values(array_map(fn ($question) => [
            'prompt' => (string) ($question['prompt'] ?? ''),
            'options' => array_values(array_map('strval', (array) ($question['options'] ?? []))),
            'correct' => (int) ($question['correct'] ?? 0),
        ], is_array($questions) ? $questions : []));
    }

    /**
     * @return array<string, mixed>
     */
    private function originalContent(): array
    {
        return self::normalizedContent(array_combine(self::CONTENT_FIELDS, array_map(fn (string $field) => $this->getOriginal($field), self::CONTENT_FIELDS)));
    }

    private function currentContent(): array
    {
        return self::normalizedContent(array_combine(self::CONTENT_FIELDS, array_map(fn (string $field) => $this->{$field}, self::CONTENT_FIELDS)));
    }

    public function changesStudentFacingContent(): bool
    {
        return $this->isDirty(self::CONTENT_FIELDS) && $this->originalContent() !== $this->currentContent();
    }

    public function questionsChanged(): bool
    {
        return $this->wasChanged('questions') && self::normalizedQuestions($this->getOriginal('questions')) !== self::normalizedQuestions($this->questions);
    }

    /**
     * Uses current (locking) reads so work committed after an earlier REPEATABLE READ snapshot is seen.
     */
    public function hasStudentWork(bool $locking = false): bool
    {
        foreach ([Attempt::class, Completion::class, ReadingProgress::class] as $model) {
            $query = $model::where('activity_id', $this->id);
            if ($locking ? $query->lockForUpdate()->first(['id']) : $query->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Number of distinct students with an attempt, completion or reading record, per activity.
     *
     * @param  array<int, int>  $activityIds
     * @return array<int, int>
     */
    public static function studentCounts(array $activityIds): array
    {
        $students = [];
        foreach ([Attempt::class, Completion::class, ReadingProgress::class] as $model) {
            foreach ($model::whereIn('activity_id', $activityIds)->get(['activity_id', 'user_id']) as $row) {
                $students[$row->activity_id][$row->user_id] = true;
            }
        }

        return array_map('count', $students);
    }

    private function ensureStageAdditionAcknowledged(): void
    {
        if (! $this->programme_id) {
            return;
        }
        Programme::whereKey($this->programme_id)->lockForUpdate()->first();
        $stage = self::stageKey($this->cycle, (string) $this->type);
        if (self::stageCompleterIds($this->programme_id, (int) ($this->cycle ?: 1), (string) $this->type, true) !== [] && ! in_array($stage, self::$acknowledgedStages ?? [], true)) {
            throw ValidationException::withMessages(['activity' => 'Students have already completed work in this part of the programme. Adding "'.$this->title.'" needs your confirmation before it is saved.']);
        }
    }

    private function ensureStartedEditAcknowledged(): void
    {
        Programme::whereKey($this->programme_id)->lockForUpdate()->first();
        if ($this->hasStudentWork(true) && ! in_array($this->id, self::$acknowledgedStartedEdits ?? [], true)) {
            throw ValidationException::withMessages(['activity' => '"'.$this->getOriginal('title').'" has student work. Changes to it need your confirmation before they are saved.']);
        }
    }

    public function publicQuestions(): array
    {
        return array_map(fn ($q) => ['prompt' => $q['prompt'], 'options' => $q['options']], $this->questions ?? []);
    }

    /**
     * Identifies the question list. Answers are stored by question position, so a page built from
     * different questions must not save or submit against these.
     */
    public function questionsVersion(): string
    {
        return hash('sha256', json_encode(self::normalizedQuestions($this->questions)));
    }

    public function contentVersion(): string
    {
        $documentPath = $this->document_path;
        $fileHash = '';
        if ($documentPath && Storage::disk('local')->exists($documentPath)) {
            $absolutePath = Storage::disk('local')->path($documentPath);
            // Hashing a large PDF is costly and reports call this per learner; reuse the digest
            // within a request while the file is unchanged (same path, size and modification time).
            $fingerprint = $absolutePath.'|'.filesize($absolutePath).'|'.filemtime($absolutePath);
            $fileHash = self::$documentHashes[$fingerprint] ??= hash_file('sha256', $absolutePath);
        }

        return hash('sha256', ($this->content ?? '').'|'.($documentPath ?? '').'|'.$fileHash);
    }

    /** @var array<string, string> */
    private static array $documentHashes = [];
}
