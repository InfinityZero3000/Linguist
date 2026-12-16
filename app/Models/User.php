<?php

namespace App\Models;

use App\Models\Concerns\CascadesDeletes;
use App\Services\RoleStores;
use Database\Factories\UserFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['role_id', 'name', 'email', 'google_id', 'auth_provider', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends MongoDocument implements AuthenticatableContract, AuthorizableContract, CanResetPasswordContract, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use Authenticatable, Authorizable, CanResetPassword, CascadesDeletes, HasFactory, MustVerifyEmailTrait, Notifiable;

    protected static function booted(): void
    {
        static::deleted(fn (User $user) => RoleStores::queueErasure($user->id));
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role?->slug, $roles, true);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function progress(): HasMany
    {
        return $this->hasMany(Progress::class);
    }

    public function bookmarks(): HasMany
    {
        return $this->hasMany(Bookmark::class);
    }

    public function userVocabularies(): HasMany
    {
        return $this->hasMany(UserVocabulary::class);
    }

    public function adminPreference(): HasOne
    {
        return $this->hasOne(AdminPreference::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Thay cho FK tới users của schema SQL cũ. 'restrict' = dữ liệu nghiệp vụ phải xử lý trước (phân công, cảnh báo,
     * lịch sử import); 'cascade' = dữ liệu cá nhân của user; 'nullify' = nhật ký/cấu hình giữ lại nhưng bỏ tham chiếu.
     */
    protected function deleteRules(): array
    {
        return [
            'restrict' => [
                [TeacherAssignment::class, 'teacher_id'], [TeacherAssignment::class, 'learner_id'],
                [Assignment::class, 'teacher_id'], [Assignment::class, 'learner_id'],
                [InterventionNote::class, 'teacher_id'], [InterventionNote::class, 'learner_id'],
                [SupervisionAlert::class, 'learner_id'], [AdminImportRun::class, 'actor_id'],
            ],
            'cascade' => [
                [Enrollment::class, 'user_id'], [LearningSession::class, 'user_id'], [Attempt::class, 'user_id'],
                [Progress::class, 'user_id'], [Bookmark::class, 'user_id'], [UserVocabulary::class, 'user_id'],
                [LearningEvent::class, 'user_id'], [MediaListeningSession::class, 'user_id'],
                [VocabularyQuizSession::class, 'user_id'], [AdminPreference::class, 'user_id'],
            ],
            'pivots' => [
                ['learner_import_runs', 'user_id'], ['learner_notification_reads', 'user_id'],
                ['admin_notification_reads', 'user_id'],
            ],
            'nullify' => [
                [AlertRule::class, 'created_by'], [QuotaPolicy::class, 'created_by'],
                [SupervisionAlert::class, 'assignee_id'], [SupervisionAlert::class, 'resolved_by'],
                [OperationsAudit::class, 'actor_id'], [AuditLog::class, 'actor_id'],
            ],
        ];
    }
}
