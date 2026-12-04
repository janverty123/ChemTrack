<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Completion extends Model
{
    /** Recorded on the student's word alone, such as a Google Form ChemTrack cannot read. */
    public const STUDENT_CONFIRMED = 'student_confirmed';

    public $timestamps = false;

    protected $fillable = ['user_id', 'activity_id', 'completed_at', 'confirmation'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }
}
