<?php

namespace Tests\Feature\NoSql;

use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\User;
use App\Models\Vocabulary;
use App\Services\TeacherGraph;
use Database\Seeders\DemoContentSeeder;
use Database\Seeders\MongoSeeder;
use Database\Seeders\TestUserSeeder;
use Tests\TestCase;

class DemoContentSeederTest extends TestCase
{
    public function test_adds_learnable_content_and_is_rerunnable(): void
    {
        $this->mock(TeacherGraph::class)->shouldIgnoreMissing();
        $this->seed([TestUserSeeder::class, MongoSeeder::class]);
        $base = [Lesson::count(), Vocabulary::count(), User::count()];

        $this->seed(DemoContentSeeder::class);
        $first = [Lesson::count(), Vocabulary::count(), User::count(), Enrollment::count(), Assignment::count()];
        $this->seed(DemoContentSeeder::class);

        $this->assertSame($first, [Lesson::count(), Vocabulary::count(), User::count(), Enrollment::count(), Assignment::count()]);
        $this->assertSame([$base[0] + 12, $base[1] + 120, $base[2] + 20], array_slice($first, 0, 3));
        foreach (Lesson::whereIn('slug', ['kham-benh', 'o-san-bay', 'con-vat'])->get() as $lesson) {
            $this->assertSame(10, $lesson->vocabularies()->count());
        }
    }
}
