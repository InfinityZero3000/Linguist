<?php

namespace Database\Seeders;

use App\Models\Assignment;
use App\Models\Lesson;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\AdminStore;
use App\Services\TeacherGraph;
use Illuminate\Database\Seeder;

class RoleDemoSeeder extends Seeder
{
    public function run(TeacherGraph $graph, AdminStore $store): void
    {
        abort_unless(app()->environment('local', 'testing'), 403);
        $teacher = User::where('email', 'teacher@example.com')->firstOrFail();
        $learner = User::where('email', 'learner@example.com')->firstOrFail();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        abort_unless($teacher->hasRole('teacher') && $learner->hasRole('learner') && $admin->hasRole('admin'), 409);
        $lesson = Lesson::where('slug', 'nguyen-lieu-va-trai-cay')->where('status', 'published')->firstOrFail();
        $scope = ['teacher_id' => $teacher->id, 'learner_id' => $learner->id];
        TeacherAssignment::firstOrCreate($scope, ['assigned_at' => now()]);
        $task = Assignment::firstOrCreate($scope + ['lesson_id' => $lesson->id], [
            'status' => 'pending', 'instructions' => 'Ôn từ vựng về trái cây rồi làm bài luyện tập.',
        ]);
        $graph->prepare();
        $graph->sync();
        if (! collect($graph->notes($learner->id, null, $teacher->id))->contains('assignment_id', $task->id)) {
            $graph->addNote($scope + ['assignment_id' => $task->id, 'note' => 'Theo dõi kết quả ôn tập chủ đề trái cây.']);
        }
        $store->prepare();
        $store->savePreferences($admin->id, ['notifications' => ['operational' => true], 'ui' => []], true);
    }
}
