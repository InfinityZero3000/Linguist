<?php

namespace Tests\Feature\NoSql;

use App\Models\LearningAssistanceResult;
use App\Models\LearningEvent;
use App\Models\MediaListeningSession;
use App\Models\OperationsAudit;
use App\Models\Unit;
use App\Models\Vocabulary;
use Database\Seeders\MongoSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MongoSeederTest extends TestCase
{
    public function test_seeder_fills_collections_and_is_rerunnable(): void
    {
        $this->seed(MongoSeeder::class);
        $this->seed(MongoSeeder::class);

        $this->assertSame(5000, LearningEvent::count());
        $this->assertSame(0, LearningEvent::whereNotNull('learning_session_id')->count());
        $this->assertGreaterThan(0, LearningAssistanceResult::count());
        $this->assertSame(300, OperationsAudit::count());
        $this->assertSame(150, MediaListeningSession::count());
        $this->assertGreaterThanOrEqual(16, Vocabulary::count());
        $this->assertGreaterThanOrEqual(2, Unit::count());
        $this->assertGreaterThanOrEqual(2, DB::table('lesson_prerequisites')->count());
        $this->assertGreaterThan(0, LearningEvent::where('event_type', 'answer')->where('is_correct', true)->count());
    }
}
