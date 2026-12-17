<?php

namespace Database\Seeders;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\Topic;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vocabulary;
use App\Models\VocabularyDeck;
use App\Services\LeaderboardService;
use App\Services\TeacherGraph;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Làm dày dữ liệu demo: thêm khoá học, bài học, từ vựng, người học và bài giao.
 * Chạy sau TestUserSeeder, MongoSeeder, RoleDemoSeeder (chạy lại được, không nhân đôi):
 *   php artisan db:seed --class=DemoContentSeeder
 * Seeder này tự gọi lại MongoSeeder để 5.000 sự kiện mẫu phủ cả người học và từ vựng mới.
 */
class DemoContentSeeder extends Seeder
{
    public function run(TeacherGraph $graph): void
    {
        abort_unless(app()->environment('local', 'testing'), 403);
        mt_srand(20261216);

        $lessons = $this->seedCatalog();
        $learners = $this->seedLearners($lessons);

        $this->call(MongoSeeder::class);

        // MongoSeeder đặt lại bảng xếp hạng tuần với điểm gần bằng nhau; cộng thêm để thứ hạng khác biệt.
        $leaderboard = app(LeaderboardService::class);
        foreach ($learners as $learner) {
            $leaderboard->trackActive($learner->id);
            for ($i = mt_rand(1, 30); $i > 0; $i--) {
                $leaderboard->increment($learner->id);
            }
        }

        $graph->prepare();
        $graph->sync();

        $this->command?->info('DemoContentSeeder: '.count($lessons).' lessons, '.Vocabulary::count().' vocabularies, '.count($learners).' learners.');
    }

    /** @return array<string, Lesson> */
    private function seedCatalog(): array
    {
        $topics = [];
        foreach (['food' => 'Food', 'travel' => 'Travel', 'business' => 'Business', 'animals' => 'Animals',
            'health' => 'Health', 'technology' => 'Technology', 'nature' => 'Nature'] as $slug => $name) {
            $topics[$slug] = Topic::updateOrCreate(['slug' => $slug], ['name' => $name]);
        }

        $category = CourseCategory::updateOrCreate(
            ['slug' => 'giao-tiep-thuc-te'],
            ['name' => 'Giao tiếp thực tế', 'description' => 'Ứng dụng tiếng Anh trong đời sống và công việc', 'sort_order' => 1, 'is_active' => true],
        );

        $lessons = [];
        foreach ($this->catalog() as $courseSlug => [$title, $description, $levelSlug, $units]) {
            $level = Level::where('slug', $levelSlug)->first()
                ?? Level::create(['slug' => $levelSlug, 'name' => ucfirst($levelSlug), 'sort_order' => 1]);
            $course = Course::where('slug', $courseSlug)->first() ?? Course::create([
                'slug' => $courseSlug, 'title' => $title, 'description' => $description, 'level_id' => $level->id,
                'category_id' => $category->id, 'status' => 'published', 'language' => 'en',
                'estimated_duration' => 90, 'total_xp' => 300,
            ]);

            $previous = null;
            foreach ($units as [$unitOrder, $unitTitle, $unitLessons]) {
                $unit = Unit::updateOrCreate(
                    ['course_id' => $course->id, 'sort_order' => $unitOrder],
                    ['title' => $unitTitle, 'description' => $unitTitle, 'status' => 'published'],
                );
                foreach ($unitLessons as [$slug, $order, $lessonTitle, $topic, $words]) {
                    $lesson = Lesson::updateOrCreate(
                        ['course_id' => $course->id, 'slug' => $slug],
                        ['unit_id' => $unit->id, 'title' => $lessonTitle, 'content' => 'Từ vựng và ví dụ: '.$lessonTitle.'.',
                            'sort_order' => $order, 'status' => 'published', 'estimated_minutes' => 15, 'xp_reward' => 30],
                    );
                    $lessons[$slug] = $lesson;
                    $this->seedWords($lesson, $topics[$topic]->id, $levelSlug, $words);

                    // Bài trước là tiên quyết của bài sau; bài đầu của Unit 3 (khoá có sẵn) nối vào Bài 3 cũ.
                    $previous ??= Lesson::where('course_id', $course->id)->where('slug', 'lich-trinh-va-cong-tac')->value('id');
                    if ($previous && ! DB::table('lesson_prerequisites')->where('lesson_id', $lesson->id)->where('prerequisite_lesson_id', $previous)->exists()) {
                        DB::table('lesson_prerequisites')->insert(['lesson_id' => $lesson->id, 'prerequisite_lesson_id' => $previous]);
                    }
                    $previous = $lesson->id;
                }
            }
        }

        foreach (['du-lich' => ['Từ vựng du lịch', 'tieng-anh-du-lich'], 'cong-so' => ['Từ vựng công sở', 'tieng-anh-cong-so']] as $slug => [$name, $courseSlug]) {
            $deck = VocabularyDeck::updateOrCreate(['slug' => $slug], ['name' => $name, 'description' => $name.' (dữ liệu demo)', 'is_public' => true]);
            $ids = Vocabulary::whereIn('lesson_id', Lesson::where('course_id', Course::where('slug', $courseSlug)->value('id'))->pluck('id'))->pluck('id');
            $deck->vocabularies()->sync($ids->values()->mapWithKeys(fn ($id, $i) => [$id => ['sort_order' => $i + 1]])->all());
        }

        return $lessons;
    }

    /** Mỗi dòng: từ|phiên âm|nghĩa|câu ví dụ|loại từ (mặc định noun). */
    private function seedWords(Lesson $lesson, int $topicId, string $level, string $words): void
    {
        foreach (preg_split('/\R/u', trim($words)) as $line) {
            [$word, $ipa, $meaning, $example, $pos] = array_pad(explode('|', trim($line)), 5, 'noun');
            Vocabulary::updateOrCreate(
                ['source_system' => 'local', 'external_id' => 'demo2-'.str_replace(' ', '-', $word)],
                ['lesson_id' => $lesson->id, 'topic_id' => $topicId, 'word' => $word, 'meaning' => $meaning,
                    'pronunciation' => "/$ipa/", 'part_of_speech' => $pos, 'difficulty_level' => $level,
                    'example' => $example, 'translation' => ['vi' => $meaning]],
            );
        }
    }

    /**
     * @param  array<string, Lesson>  $lessons
     * @return list<User>
     */
    private function seedLearners(array $lessons): array
    {
        $roleId = Role::where('slug', 'learner')->value('id');
        abort_unless($roleId, 409, 'Chưa có vai trò learner.');
        $password = Hash::make('password123');
        $courseIds = collect($lessons)->pluck('course_id')->unique()->values()->all();
        $names = ['Nguyễn Minh Anh', 'Trần Quốc Bảo', 'Lê Thị Cẩm', 'Phạm Đức Duy', 'Hoàng Gia Hân',
            'Vũ Anh Khoa', 'Đặng Thu Lan', 'Bùi Hải Long', 'Đỗ Khánh Linh', 'Hồ Nhật Nam',
            'Ngô Bảo Ngọc', 'Dương Tấn Phát', 'Lý Mỹ Quyên', 'Phan Thanh Sơn', 'Trịnh Kim Thảo',
            'Mai Xuân Trường', 'Đinh Phương Uyên', 'Cao Hữu Việt', 'Tô Yến Vy', 'Châu Hoàng Yến'];

        $teacher = User::where('email', 'teacher@example.com')->first();
        $learners = [];
        foreach ($names as $i => $name) {
            $user = User::firstOrCreate(['email' => sprintf('learner%02d@example.com', $i + 1)], [
                'name' => $name, 'password' => $password, 'role_id' => $roleId,
            ]);
            if (! $user->email_verified_at) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }
            $learners[] = $user;

            foreach ([$courseIds[$i % count($courseIds)], $courseIds[($i + 1) % count($courseIds)]] as $courseId) {
                Enrollment::firstOrCreate(['user_id' => $user->id, 'course_id' => $courseId], ['status' => 'active', 'enrolled_at' => now()->subDays($i)]);
            }

            if ($teacher && $i < 6) {
                $scope = ['teacher_id' => $teacher->id, 'learner_id' => $user->id];
                TeacherAssignment::firstOrCreate($scope, ['assigned_at' => now()->subDays($i)]);
                $lesson = array_values($lessons)[$i];
                Assignment::firstOrCreate($scope + ['lesson_id' => $lesson->id], [
                    'status' => $i < 4 ? 'pending' : 'completed',
                    'completed_at' => $i < 4 ? null : now()->subDays(1),
                    'instructions' => 'Ôn lại: '.$lesson->title,
                ]);
            }
        }

        return $learners;
    }

    /** slug khoá => [tên, mô tả, trình độ, [[thứ tự unit, tên unit, [[slug bài, thứ tự, tên bài, chủ đề, từ]]]]] */
    private function catalog(): array
    {
        return [
            'tieng-anh-giao-tiep' => ['Tiếng Anh Giao Tiếp', 'Giao tiếp hằng ngày.', 'intermediate', [
                [3, 'Unit 3: Sức khoẻ & Đời sống (Health & Daily Life)', [
                    ['kham-benh', 4, 'Bài 4: Đi khám bệnh (At the Clinic)', 'health', '
                        doctor|ˈdɒktə|bác sĩ|The doctor will see you now.
                        nurse|nɜːs|y tá|The nurse took my temperature.
                        fever|ˈfiːvə|cơn sốt|She has a high fever.
                        cough|kɒf|cơn ho|A dry cough kept him awake.
                        headache|ˈhedeɪk|đau đầu|I have a terrible headache.
                        medicine|ˈmedsɪn|thuốc|Take this medicine after meals.
                        prescription|prɪˈskrɪpʃn|đơn thuốc|You need a prescription for this.
                        appointment|əˈpɔɪntmənt|cuộc hẹn khám|I made an appointment for Monday.
                        allergy|ˈælədʒi|dị ứng|He has a peanut allergy.
                        pharmacy|ˈfɑːməsi|hiệu thuốc|The pharmacy closes at ten.'],
                    ['van-dong', 5, 'Bài 5: Vận động và thói quen (Exercise & Habits)', 'health', '
                        exercise|ˈeksəsaɪz|tập thể dục|Regular exercise improves sleep.
                        jogging|ˈdʒɒɡɪŋ|chạy bộ chậm|She goes jogging every morning.
                        muscle|ˈmʌsl|cơ bắp|Swimming uses every muscle.
                        diet|ˈdaɪət|chế độ ăn|A balanced diet keeps you healthy.
                        sleep|sliːp|giấc ngủ|Adults need seven hours of sleep.
                        stretch|stretʃ|giãn cơ|Stretch before you run.|verb
                        breathe|briːð|hít thở|Breathe slowly and relax.|verb
                        energy|ˈenədʒi|năng lượng|Breakfast gives you energy.
                        stress|stres|căng thẳng|Walking helps reduce stress.
                        habit|ˈhæbɪt|thói quen|Reading is a good habit.'],
                ]],
            ]],
            'tieng-anh-du-lich' => ['Tiếng Anh Du Lịch', 'Sân bay, khách sạn, hỏi đường và tham quan.', 'beginner', [
                [1, 'Unit 1: Sân bay & Khách sạn', [
                    ['o-san-bay', 1, 'Bài 1: Ở sân bay (At the Airport)', 'travel', '
                        airport|ˈeəpɔːt|sân bay|We arrived at the airport early.
                        passport|ˈpɑːspɔːt|hộ chiếu|Please show your passport.
                        luggage|ˈlʌɡɪdʒ|hành lý|My luggage is very heavy.
                        flight|flaɪt|chuyến bay|The flight was delayed.
                        gate|ɡeɪt|cổng lên máy bay|Go to gate twelve.
                        departure|dɪˈpɑːtʃə|khởi hành|Check the departure time.
                        arrival|əˈraɪvl|đến nơi|The arrival hall is downstairs.
                        customs|ˈkʌstəmz|hải quan|We went through customs quickly.
                        suitcase|ˈsuːtkeɪs|va li|She packed a small suitcase.
                        delay|dɪˈleɪ|sự trì hoãn|There is a two-hour delay.'],
                    ['nhan-phong', 2, 'Bài 2: Nhận phòng khách sạn (Hotel Check-in)', 'travel', '
                        hotel|həʊˈtel|khách sạn|The hotel is near the beach.
                        reception|rɪˈsepʃn|quầy lễ tân|Ask at the reception desk.
                        key card|ˈkiː kɑːd|thẻ khoá phòng|Your key card opens the lift.
                        single room|ˌsɪŋɡl ˈruːm|phòng đơn|I booked a single room.
                        double room|ˌdʌbl ˈruːm|phòng đôi|A double room costs more.
                        breakfast|ˈbrekfəst|bữa sáng|Breakfast is served at seven.
                        towel|ˈtaʊəl|khăn tắm|Could I have another towel?
                        elevator|ˈelɪveɪtə|thang máy|The elevator is on the left.
                        check out|ˌtʃek ˈaʊt|trả phòng|We check out at noon.|verb
                        deposit|dɪˈpɒzɪt|tiền đặt cọc|The hotel requires a deposit.'],
                ]],
                [2, 'Unit 2: Đi lại & Tham quan', [
                    ['hoi-duong', 3, 'Bài 3: Hỏi đường và phương tiện (Directions)', 'travel', '
                        map|mæp|bản đồ|Can you show me on the map?
                        station|ˈsteɪʃn|nhà ga|The station is ten minutes away.
                        bus stop|ˈbʌs stɒp|trạm xe buýt|Wait at the bus stop.
                        ticket|ˈtɪkɪt|vé|I bought a return ticket.
                        crossroads|ˈkrɒsrəʊdz|ngã tư|Turn left at the crossroads.
                        traffic light|ˈtræfɪk laɪt|đèn giao thông|Stop at the traffic light.
                        taxi|ˈtæksi|xe taxi|Let us take a taxi.
                        subway|ˈsʌbweɪ|tàu điện ngầm|The subway is faster than the bus.
                        straight|streɪt|thẳng|Go straight for two blocks.|adverb
                        nearby|ˌnɪəˈbaɪ|ở gần|Is there a bank nearby?|adjective'],
                    ['tham-quan', 4, 'Bài 4: Tham quan (Sightseeing)', 'travel', '
                        museum|mjuˈziːəm|bảo tàng|The museum opens at nine.
                        temple|ˈtempl|ngôi đền, chùa|The temple is very old.
                        beach|biːtʃ|bãi biển|We spent the day on the beach.
                        souvenir|ˌsuːvəˈnɪə|quà lưu niệm|I bought a souvenir for mum.
                        guide|ɡaɪd|hướng dẫn viên|Our guide speaks English well.
                        landmark|ˈlændmɑːk|địa danh nổi bật|The tower is a famous landmark.
                        camera|ˈkæmərə|máy ảnh|Do not forget your camera.
                        entrance|ˈentrəns|lối vào|Meet me at the main entrance.
                        sunset|ˈsʌnset|hoàng hôn|The sunset here is beautiful.
                        explore|ɪkˈsplɔː|khám phá|We want to explore the old town.|verb'],
                ]],
            ]],
            'tieng-anh-cong-so' => ['Tiếng Anh Công Sở', 'Văn phòng, họp, email và phỏng vấn.', 'intermediate', [
                [1, 'Unit 1: Văn phòng & Họp', [
                    ['van-phong', 1, 'Bài 1: Trong văn phòng (At the Office)', 'business', '
                        office|ˈɒfɪs|văn phòng|Our office is on the third floor.
                        colleague|ˈkɒliːɡ|đồng nghiệp|My colleague helped me.
                        manager|ˈmænɪdʒə|quản lý|The manager approved the plan.
                        deadline|ˈdedlaɪn|hạn chót|The deadline is Friday.
                        report|rɪˈpɔːt|báo cáo|Please send me the report.
                        schedule|ˈʃedjuːl|lịch làm việc|My schedule is full today.
                        printer|ˈprɪntə|máy in|The printer is out of paper.
                        salary|ˈsæləri|tiền lương|The salary is paid monthly.
                        overtime|ˈəʊvətaɪm|làm thêm giờ|He worked overtime last night.
                        department|dɪˈpɑːtmənt|phòng ban|She works in the sales department.'],
                    ['cuoc-hop', 2, 'Bài 2: Cuộc họp (Meetings)', 'business', '
                        meeting|ˈmiːtɪŋ|cuộc họp|The meeting starts at two.
                        agenda|əˈdʒendə|chương trình họp|What is on the agenda?
                        minutes|ˈmɪnɪts|biên bản họp|She took the minutes.
                        presentation|ˌpreznˈteɪʃn|bài thuyết trình|His presentation was clear.
                        proposal|prəˈpəʊzl|bản đề xuất|We reviewed the proposal.
                        budget|ˈbʌdʒɪt|ngân sách|The budget is limited.
                        client|ˈklaɪənt|khách hàng|The client arrives tomorrow.
                        contract|ˈkɒntrækt|hợp đồng|Both sides signed the contract.
                        postpone|pəʊstˈpəʊn|hoãn lại|Let us postpone the meeting.|verb
                        confirm|kənˈfɜːm|xác nhận|Please confirm your attendance.|verb'],
                ]],
                [2, 'Unit 2: Công nghệ & Tuyển dụng', [
                    ['email-cong-nghe', 3, 'Bài 3: Email và công nghệ (Email & Technology)', 'technology', '
                        attachment|əˈtætʃmənt|tệp đính kèm|The attachment is too large.
                        inbox|ˈɪnbɒks|hộp thư đến|Check your inbox.
                        password|ˈpɑːswɜːd|mật khẩu|Never share your password.
                        download|ˌdaʊnˈləʊd|tải xuống|You can download the file.|verb
                        upload|ˌʌpˈləʊd|tải lên|Upload your photo here.|verb
                        software|ˈsɒftweə|phần mềm|This software is free.
                        network|ˈnetwɜːk|mạng|The network is down.
                        database|ˈdeɪtəbeɪs|cơ sở dữ liệu|The database stores user records.
                        server|ˈsɜːvə|máy chủ|The server restarts at night.
                        backup|ˈbækʌp|bản sao lưu|Make a backup every week.'],
                    ['phong-van', 4, 'Bài 4: Phỏng vấn xin việc (Job Interview)', 'business', '
                        interview|ˈɪntəvjuː|buổi phỏng vấn|I have an interview today.
                        resume|ˈrezjuːmeɪ|sơ yếu lý lịch|Attach your resume.
                        candidate|ˈkændɪdət|ứng viên|She is a strong candidate.
                        experience|ɪkˈspɪəriəns|kinh nghiệm|Do you have any experience?
                        skill|skɪl|kỹ năng|Communication is a key skill.
                        position|pəˈzɪʃn|vị trí công việc|He applied for the position.
                        hire|ˈhaɪə|tuyển dụng|They plan to hire ten people.|verb
                        strength|streŋθ|điểm mạnh|What is your main strength?
                        weakness|ˈwiːknəs|điểm yếu|Name one weakness.
                        promotion|prəˈməʊʃn|sự thăng chức|She got a promotion.'],
                ]],
            ]],
            'dong-vat-va-thien-nhien' => ['Động Vật và Thiên Nhiên', 'Con vật, thời tiết và cảnh quan.', 'beginner', [
                [1, 'Unit 1: Thế giới tự nhiên', [
                    ['con-vat', 1, 'Bài 1: Con vật quen thuộc (Common Animals)', 'animals', '
                        tiger|ˈtaɪɡə|con hổ|The tiger is endangered.
                        lion|ˈlaɪən|sư tử|The lion sleeps all afternoon.
                        monkey|ˈmʌŋki|con khỉ|A monkey stole my banana.
                        dolphin|ˈdɒlfɪn|cá heo|Dolphins are very clever.
                        giraffe|dʒəˈrɑːf|hươu cao cổ|A giraffe has a long neck.
                        rabbit|ˈræbɪt|con thỏ|The rabbit eats carrots.
                        horse|hɔːs|con ngựa|She can ride a horse.
                        buffalo|ˈbʌfələʊ|con trâu|The buffalo works in the field.
                        parrot|ˈpærət|con vẹt|The parrot can say hello.
                        turtle|ˈtɜːtl|con rùa|Turtles live a long time.'],
                    ['thoi-tiet', 2, 'Bài 2: Thời tiết và cảnh quan (Weather & Landscape)', 'nature', '
                        rain|reɪn|mưa|The rain stopped at noon.
                        storm|stɔːm|cơn bão|A storm is coming.
                        cloud|klaʊd|đám mây|There is not a cloud in the sky.
                        wind|wɪnd|gió|The wind is very strong.
                        mountain|ˈmaʊntən|ngọn núi|We climbed the mountain.
                        river|ˈrɪvə|dòng sông|The river flows to the sea.
                        forest|ˈfɒrɪst|khu rừng|Many animals live in the forest.
                        island|ˈaɪlənd|hòn đảo|Phu Quoc is a large island.
                        waterfall|ˈwɔːtəfɔːl|thác nước|The waterfall is amazing.
                        sunny|ˈsʌni|nắng đẹp|It is sunny today.|adjective'],
                ]],
            ]],
        ];
    }
}
