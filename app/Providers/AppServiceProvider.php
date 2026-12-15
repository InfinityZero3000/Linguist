<?php

namespace App\Providers;

use App\Models\Attempt;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\LearningEvent;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\Progress;
use App\Models\Quiz;
use App\Models\Topic;
use App\Models\User;
use App\Models\Vocabulary;
use App\Models\VocabularyDeck;
use App\Observers\AttemptObserver;
use App\Observers\DashboardObserver;
use App\Observers\LearningEventObserver;
use App\Policies\LearningPolicy;
use App\Policies\OperationsPolicy;
use App\Policies\UserPolicy;
use App\Support\MongoConnection;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->app['db']->extend('mongodb', fn (array $config, string $name) => new MongoConnection($config + ['name' => $name]));

        foreach ([Course::class, CourseCategory::class, Lesson::class, Level::class, Topic::class, Quiz::class, Vocabulary::class, VocabularyDeck::class, Progress::class, LearningEvent::class] as $model) {
            $model::observe(DashboardObserver::class);
        }
        Attempt::observe(AttemptObserver::class);
        LearningEvent::observe(LearningEventObserver::class);

        VerifyEmail::createUrlUsing(fn ($user) => URL::temporarySignedRoute(
            'api.verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        ));

        ResetPassword::createUrlUsing(fn ($user, string $token) => sprintf(
            '%s/reset-password?token=%s&email=%s',
            rtrim(config('app.frontend_url'), '/'),
            urlencode($token),
            urlencode($user->getEmailForPasswordReset()),
        ));

        Gate::policy(User::class, UserPolicy::class);
        Gate::define('is-admin', fn (User $user) => $user->hasRole('admin', 'super_admin'));
        Gate::define('manage-content', [OperationsPolicy::class, 'manageContent']);
        Gate::define('manage-operations', [OperationsPolicy::class, 'manageOperations']);
        Gate::define('manage-users', [OperationsPolicy::class, 'manageUsers']);
        Gate::define('manage-roles', [OperationsPolicy::class, 'manageRoles']);
        Gate::define('assign-teachers', [OperationsPolicy::class, 'assignTeachers']);
        Gate::define('start-content-sync', [OperationsPolicy::class, 'startContentSync']);
        Gate::define('retry-content-sync', [OperationsPolicy::class, 'retryContentSync']);
        Gate::define('apply-content-import', [OperationsPolicy::class, 'applyContentImport']);
        Gate::define('view-learning-evidence', [LearningPolicy::class, 'viewEvidence']);
        Gate::define('upload-media', fn (User $user) => $user->hasRole('admin', 'super_admin'));
        Gate::define('delete-media', fn (User $user) => $user->hasRole('admin', 'super_admin'));
    }
}
