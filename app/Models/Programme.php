<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class Programme extends Model
{
    protected $fillable = ['teacher_id', 'title', 'description', 'published', 'cycle_workflow'];

    protected function casts(): array
    {
        return ['published' => 'boolean', 'cycle_workflow' => 'boolean'];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function invitation(): HasOne
    {
        return $this->hasOne(ProgrammeInvitation::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class)->orderBy('position')->orderBy('id');
    }

    public function hasStudentWork(): bool
    {
        $ids = $this->activities()->select('id');

        return Attempt::whereIn('activity_id', $ids)->exists() || Completion::whereIn('activity_id', $ids)->exists() || ReadingProgress::whereIn('activity_id', $ids)->exists();
    }

    /**
     * Only programme deletion is blocked by student work; edits are guarded per activity.
     */
    public function ensureDeletable(): void
    {
        static::whereKey($this->id)->lockForUpdate()->first();
        // Current reads must see learner work committed after an earlier REPEATABLE READ snapshot.
        $ids = Activity::where('programme_id', $this->id)->lockForUpdate()->pluck('id');
        $started = Attempt::whereIn('activity_id', $ids)->lockForUpdate()->first(['id'])
            || Completion::whereIn('activity_id', $ids)->lockForUpdate()->first(['id'])
            || ReadingProgress::whereIn('activity_id', $ids)->lockForUpdate()->first(['id']);
        if ($started) {
            throw ValidationException::withMessages(['title' => 'Students have work in this programme, so it cannot be deleted. Student records are never removed.']);
        }
    }

    protected static function booted(): void
    {
        static::deleting(fn (self $programme) => $programme->ensureDeletable());
    }
}
