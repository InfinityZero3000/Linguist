<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assignment extends MongoDocument
{
    protected $fillable = [
        'supervision_alert_id', 'teacher_id', 'learner_id', 'lesson_id',
        'vocabulary_id', 'status', 'instructions', 'due_at', 'completed_at',
    ];

    /**
     * `status` stays the raw state machine value (pending/in_progress/completed/cancelled)
     * so query filters and LearningSessionService transitions keep working unchanged.
     * `effective_status` is the outcome teachers see, deriving "overdue" without a cron job.
     */
    protected $appends = ['effective_status'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    protected function effectiveStatus(): Attribute
    {
        return Attribute::get(fn (): string => in_array($this->status, ['pending', 'in_progress'], true)
            && $this->due_at !== null && $this->due_at->isPast()
            ? 'overdue'
            : $this->status);
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(SupervisionAlert::class, 'supervision_alert_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    public function vocabulary(): BelongsTo
    {
        return $this->belongsTo(Vocabulary::class);
    }

    public function interventionNotes(): HasMany
    {
        return $this->hasMany(InterventionNote::class);
    }
}
