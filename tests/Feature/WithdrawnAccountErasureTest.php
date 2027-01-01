<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationReportReason;
use App\Enums\ConversationType;
use App\Enums\LessonSatisfaction;
use App\Enums\MemberTitle;
use App\Enums\MessageType;
use App\Enums\SatisfactionKeyword;
use App\Enums\WithdrawReason;
use App\Enums\XpReason;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\CheckInRetention;
use App\Models\CheckIn;
use App\Models\ClientError;
use App\Models\Consultation;
use App\Models\ContactVerification;
use App\Models\Conversation;
use App\Models\ConversationReport;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Message;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\Trainer;
use App\Models\TrainerBlock;
use App\Models\TrainerCertificate;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 16 마이와 탈퇴: 탈퇴하고 7일(계정 복구 기간)이 지난 회원, 트레이너 계정의 개인정보 삭제 (accounts:erase-withdrawn, 사용자 지시 12-14, 정해야할것 16-7).
 * 계정 행은 이름, 연락처를 지운 채 남고, 본인이 쓴 글과 올린 파일은 지운다. 센터 명부, 회원권, 이용권, 예약, 수업, 결제는 센터의 기록이라 그대로다.
 * 지금은 2026-05-12 15:00 이고, 로그인한 회원 이지훈(강남점)과 트레이너 김민수로 본다 (CreatesConversations)
 */
class WithdrawnAccountErasureTest extends BaseTestCase
{
    use CreatesConversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
        $this->user->update(['nickname' => '지훈', 'nickname_changed_at' => now()->subMonth()]);
    }

    // 며칠 전에 탈퇴한 계정으로 바꾼다
    private function withdraw(User|Trainer $account, int $daysAgo): void
    {
        $account->delete();
        $account->newQueryWithoutScopes()->whereKey($account->id)->update(['deleted_at' => now()->subDays($daysAgo)]);
    }

    private function eraseWithdrawn(): void
    {
        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);
    }

    private function findUser(): User
    {
        return User::withTrashed()->findOrFail($this->user->id);
    }

    private function findTrainer(): Trainer
    {
        return Trainer::withTrashed()->findOrFail($this->kimMinsu->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하고_7일이_지난_회원은_이름과_연락처와_닉네임과_사진을_지운다()
    {
        $media = $this->user->addMediaFile(UploadedFile::fake()->image('me.jpg'), 'img');
        $photoPath = $media->getPathRelativeToRoot();
        Storage::disk('s3')->assertExists($photoPath);
        $this->user->update(['withdraw_reason' => WithdrawReason::PRICE]);
        $this->withdraw($this->user, 7);

        $this->eraseWithdrawn();

        $user = $this->findUser();
        $this->assertEquals(['알 수 없음', null, null, null], [$user->name, $user->contact, $user->nickname, $user->nickname_changed_at]);
        $this->assertEquals(now()->format('Y-m-d H:i:s'), $user->personal_info_erased_at);
        $this->assertEquals(0, $user->media()->count());
        Storage::disk('s3')->assertMissing($photoPath);

        // 탈퇴 시각은 남고, 개인별 사유는 익명 통계로 옮겨 지운다 (개발 수정요청서 v2)
        $this->assertNotNull($user->deleted_at);
        $this->assertNull($user->withdraw_reason);
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::table('withdraw_stats')->where('reason', WithdrawReason::PRICE)->value('count'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 복구할_수_있는_7일_안의_계정과_탈퇴하지_않은_계정은_그대로다()
    {
        $message = $this->createMessage($this->createConversation($this->leeJihoon, $this->kimMinsu), $this->user);
        $contact = $this->user->contact;
        $otherName = $this->other->name;
        $this->withdraw($this->user, 6);

        $this->eraseWithdrawn();

        $user = $this->findUser();
        $this->assertEquals(['이지훈', $contact, '지훈', null], [$user->name, $user->contact, $user->nickname, $user->personal_info_erased_at]);
        $this->assertModelExists($message);
        $this->assertEquals([$otherName, null], [$this->other->fresh()->name, $this->other->fresh()->personal_info_erased_at]);
        $this->assertEquals('김민수', $this->kimMinsu->fresh()->name);
    }

    // 헬스장 출석 기록 하나와 그 출석으로 받은 경험치를 만든다
    private function createGrowth(): CheckIn
    {
        $checkIn = CheckIn::query()->create([
            'center_id' => $this->leeJihoon->center_id,
            'center_user_id' => $this->leeJihoon->id,
            'checked_in_at' => now()->subDays(20)->format('Y-m-d H:i:s'),
            'checked_in_on' => now()->subDays(20)->toDateString(),
        ]);
        $this->user->xpHistories()->create(['reason' => XpReason::CHECK_IN, 'xp' => 10, 'check_in_id' => $checkIn->id, 'earned_on' => $checkIn->checked_in_on]);
        $this->user->forceFill(['xp' => 10, 'attendance_count' => 1, 'representative_title' => MemberTitle::STARTER, 'kept_title' => MemberTitle::STARTER])->save();

        return $checkIn;
    }

    private function assertGrowth(array $expected, int $historyCount): void
    {
        $user = $this->findUser();
        $this->assertEquals($expected, [(int) $user->xp, (int) $user->attendance_count, $user->representative_title]);
        $this->assertSame($historyCount, $user->xpHistories()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하고_7일이_지나면_출석_횟수와_경험치를_지우고_헬스장_출석은_분리_보관한다()
    {
        $checkIn = $this->createGrowth();
        $this->withdraw($this->user, 6);
        $this->eraseWithdrawn();
        $this->assertGrowth([10, 1, MemberTitle::STARTER], 1);
        $this->assertNotNull($this->findUser()->kept_title);

        $this->travel(2)->days();
        $this->eraseWithdrawn();

        $this->assertGrowth([0, 0, null], 0);
        $this->assertNull($this->findUser()->kept_title);
        $this->assertModelMissing($checkIn);
        $this->assertEquals(1, CheckInRetention::query()->count());

        // 관리자가 출석 기록을 고치거나 지워 다시 세어도 지운 계정에는 남기지 않는다
        $this->findUser()->refreshGrowth();
        $this->assertGrowth([0, 0, null], 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_개인정보를_지운_회원의_출석_횟수와_경험치도_지운다()
    {
        $this->createGrowth();
        $this->withdraw($this->user, 30);
        $this->findUser()->forceFill(['name' => '알 수 없음', 'personal_info_erased_at' => now()->subDays(20)->format('Y-m-d H:i:s')])->save();

        $this->eraseWithdrawn();

        $this->assertGrowth([0, 0, null], 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_쓴_메시지와_문의와_리뷰와_운동_기록을_지운다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $myText = $this->createMessage($conversation, $this->user, ['body' => '제 번호는 010-1234-5678 이에요']);
        $myPhoto = $this->createMessage($conversation, $this->user, ['type' => MessageType::PHOTO, 'body' => null]);
        $myFile = $this->createMessage($conversation, $this->user, ['type' => MessageType::FILE, 'body' => null]);
        $filePaths = [
            $myPhoto->addMediaFile(UploadedFile::fake()->image('body.jpg'), 'photo_img')->getPathRelativeToRoot(),
            $myFile->addMediaFile(UploadedFile::fake()->create('인바디.pdf', 10), 'attachment_file')->getPathRelativeToRoot(),
        ];
        $trainerMessage = $this->createMessage($conversation, $this->kimMinsu);

        $inquiry = Inquiry::factory()->for($this->leeJihoon)->create();
        $filePaths[] = $inquiry->addMediaFile(UploadedFile::fake()->image('machine.jpg'), 'photo_imgs')->getPathRelativeToRoot();

        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create();
        $review = Review::factory()->for($lesson)->create();
        $workout = Workout::factory()->for($this->leeJihoon)->create();
        WorkoutSet::factory()->for($workout)->create();

        // 다른 회원이 쓴 것은 그대로다
        $otherCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $otherMessage = $this->createMessage($this->createConversation($otherCenterUser, $this->kimMinsu), $this->other);
        $otherInquiry = Inquiry::factory()->for($otherCenterUser)->create();
        $otherWorkout = Workout::factory()->for($otherCenterUser)->create();

        $this->withdraw($this->user, 8);
        $this->eraseWithdrawn();

        foreach ([$myText, $myPhoto, $myFile, $inquiry, $review, $workout] as $row) {
            $this->assertModelMissing($row);
        }
        $this->assertEquals(0, WorkoutSet::query()->where('workout_id', $workout->id)->count());
        foreach ($filePaths as $filePath) {
            Storage::disk('s3')->assertMissing($filePath);
        }

        foreach ([$trainerMessage, $otherMessage, $otherInquiry, $otherWorkout, $lesson] as $row) {
            $this->assertModelExists($row);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_제공_동의를_철회해_연결이_끊긴_명부의_후기도_지운다()
    {
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $review = Review::factory()->for(Lesson::factory()->for($ptTicket)->completed()->create())->create();
        $checkIn = CheckIn::factory()->create(['center_user_id' => $this->leeJihoon->id]);
        $this->leeJihoon->forceFill(['user_id' => null, 'withdrawn_user_id' => $this->user->id])->save();
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        $this->assertModelMissing($review);
        $this->assertModelMissing($checkIn);
        $this->assertTrue(CheckInRetention::query()->where('name', $this->leeJihoon->name)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_남긴_후기는_지우고_수업의_만족도와_키워드는_남긴다()
    {
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-01 12:00:00']);
        $lesson->syncKeywords([SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE]);
        $review = Review::factory()->for($lesson)->create();
        ReviewReport::query()->create(['review_id' => $review->id, 'user_id' => $this->other->id]);
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        $this->assertModelMissing($review);
        // 신고 기록은 지운 후기와 끊고 남긴다
        $this->assertEquals([null], ReviewReport::query()->pluck('review_id')->all());
        $lesson->refresh();
        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-01 12:00:00', [SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE]], [
            $lesson->satisfaction, $lesson->satisfaction_responded_at, $lesson->getKeywordValues(),
        ]);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', 1)
            ->assertJsonPath('data.keyword_counts', [
                ['keyword' => SatisfactionKeyword::KIND, 'count' => 1],
                ['keyword' => SatisfactionKeyword::POSTURE_CARE, 'count' => 1],
                ['keyword' => SatisfactionKeyword::PROFESSIONAL, 'count' => 0],
                ['keyword' => SatisfactionKeyword::CLEAR_EXPLANATION, 'count' => 0],
                ['keyword' => SatisfactionKeyword::FITS_MY_LEVEL, 'count' => 0],
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터를_옮기기_전_명부_행과_대표가_지운_명부_행으로_남긴_글도_지운다()
    {
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $inquiry = Inquiry::factory()->for($seolleungCenterUser)->create();
        $seolleungCenterUser->delete();
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        $this->assertModelMissing($inquiry);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 명부와_회원권과_이용권과_예약과_결제는_남기고_요청_사항_글만_지운다()
    {
        $membership = Membership::factory()->for($this->leeJihoon)->create();
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $payment = Payment::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'pt_ticket_id' => $ptTicket->id]);
        $ptBooking = PtBooking::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'description' => '허리 디스크가 있어요']);
        $consultation = Consultation::factory()->for($this->leeJihoon)->create(['description' => '무릎이 아파요']);
        DB::table('consultations')->where('id', $consultation->id)->update(['result' => '무릎 때문에 상담만 했어요']);
        $rosterValues = [$this->leeJihoon->fresh()->name, $this->leeJihoon->fresh()->contact, $this->user->id];
        $this->createLessonRequests();
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        foreach ([$this->leeJihoon, $membership, $ptTicket] as $row) {
            $this->assertNotSoftDeleted($row);
        }
        $this->assertModelExists($payment);
        // 명부 행은 센터가 관리하는 회원 명부라 이름, 연락처와 계정 연결이 남는다 (다시 가입하면 연결된 예전 행을 지우고 새 행을 만든다, 01-F)
        $centerUser = $this->leeJihoon->fresh();
        $this->assertEquals($rosterValues, [$centerUser->name, $centerUser->contact, $centerUser->user_id]);
        $this->assertNull($ptBooking->fresh()->description);
        $this->assertNull($consultation->fresh()->description);
        $this->assertNull($consultation->fresh()->result);
        $this->assertSame(['RESTORE' => '복구 사유'], $this->lessonRequestReasons());
    }

    private function createLessonRequests(): void
    {
        foreach (['CANCEL' => '회원 사유', 'RESTORE' => '복구 사유'] as $type => $reason) {
            DB::table('lesson_requests')->insert(['center_id' => $this->leeJihoon->center_id, 'type' => $type, 'lesson_id' => 1, 'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'reason' => $reason]);
        }
    }

    // 남아 있는 요청 사유
    private function lessonRequestReasons(): array
    {
        return DB::table('lesson_requests')->whereNotNull('reason')->pluck('reason', 'type')->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 알림과_알림설정과_차단과_오류_기록과_인증번호_기록을_지운다()
    {
        Notification::factory()->for($this->user, 'account')->create();
        NotificationSetting::factory()->for($this->user, 'account')->create();
        $otherNotification = Notification::factory()->for($this->other, 'account')->create();
        ClientError::query()->create(['account_type' => $this->user->getMorphClass(), 'account_id' => $this->user->id, 'ip' => '127.0.0.1', 'message' => '오류']);
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);
        $verification = ContactVerification::factory()->create(['contact' => $this->user->contact, 'account_type' => 'user', 'updated_at' => now()->subDays(8)]);
        // 같은 번호의 트레이너 계정이 쓰는 인증은 그대로다
        $trainerVerification = ContactVerification::factory()->create(['contact' => $this->user->contact, 'account_type' => 'trainer', 'updated_at' => now()->subDays(8)]);
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        $user = $this->findUser();
        $this->assertEquals([0, 0], [$user->notifications()->count(), $user->notificationSettings()->count()]);
        $this->assertEquals([0, 0, 0], [ClientError::query()->count(), Block::query()->count(), TrainerBlock::query()->count()]);
        $this->assertModelMissing($verification);
        $this->assertModelExists($trainerVerification);
        $this->assertModelExists($otherNotification);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_번호로_새로_가입하는_중이면_방금_받은_인증은_지우지_않는다()
    {
        $verification = ContactVerification::factory()->create(['contact' => $this->user->contact, 'account_type' => 'user', 'verified_at' => now()->subMinute()]);
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        $this->assertModelExists($verification);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_프로필과_자격증과_쓴_메시지를_지우고_수업_안내_카드와_소속은_남긴다()
    {
        $profile = $this->kimMinsu->trainerProfile;
        $profile->update(['career_started_year' => 2018, 'specialties' => ['DIET'], 'introduction' => '안녕하세요 김민수입니다', 'one_line_introduction' => '꾸준함']);
        $certificate = TrainerCertificate::factory()->create(['trainer_profile_id' => $profile->id]);
        $filePaths = [
            $this->kimMinsu->addMediaFile(UploadedFile::fake()->image('face.jpg'), 'img')->getPathRelativeToRoot(),
            $profile->addMediaFile(UploadedFile::fake()->image('gym.jpg'), 'photo_imgs')->getPathRelativeToRoot(),
        ];

        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $trainerMessage = $this->createMessage($conversation, $this->kimMinsu);
        $userMessage = $this->createMessage($conversation, $this->user);
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create();
        // 수업 안내 카드는 서버가 만든 메시지라 회원이 수업일지를 계속 열 수 있게 남긴다
        $lessonNotice = $this->createMessage($conversation, $this->kimMinsu, ['type' => MessageType::JOURNAL_ARRIVED, 'body' => null, 'lesson_id' => $lesson->id]);
        $review = Review::factory()->for($lesson)->create(['reply' => '감사합니다', 'replied_at' => now()]);
        $trainerCode = $this->kimMinsu->trainer_code;
        $this->withdraw($this->kimMinsu, 8);

        $this->createLessonRequests();
        $this->eraseWithdrawn();

        $trainer = $this->findTrainer();
        $this->assertEquals(['알 수 없음', null, $trainerCode], [$trainer->name, $trainer->contact, $trainer->trainer_code]);
        $this->assertNotNull($trainer->personal_info_erased_at);
        $profile->refresh();
        $this->assertEquals([null, null, null, null], [$profile->career_started_year, $profile->specialties, $profile->introduction, $profile->one_line_introduction]);
        $this->assertModelMissing($certificate);
        $this->assertModelMissing($trainerMessage);
        foreach ($filePaths as $filePath) {
            Storage::disk('s3')->assertMissing($filePath);
        }

        $this->assertModelExists($userMessage);
        $this->assertModelExists($lessonNotice);
        $this->assertModelExists($lesson);
        $this->assertEquals([null, null], [$review->fresh()->reply, $review->fresh()->replied_at]);
        $this->assertEquals(2, $trainer->centerTrainers()->count());

        // 회원앱 대화 화면은 그대로 열린다
        $this->actingAs($this->user)
            ->json('get', "/api/conversations/{$conversation->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.trainer.name', '알 수 없음');
        $this->assertSame(['CANCEL' => '회원 사유'], $this->lessonRequestReasons());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 신고를_처리하지_않은_대화의_메시지는_처리한_뒤에_지운다()
    {
        $reportedConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $reportedMessage = $this->createMessage($reportedConversation, $this->user);
        $otherMessage = $this->createMessage($this->createOwnerUserConversation($this->leeJihoon), $this->user);
        $report = ConversationReport::factory()->for($reportedConversation)->create(['trainer_id' => $this->kimMinsu->id, 'reason' => ConversationReportReason::ABUSE]);
        $this->withdraw($this->user, 8);

        $this->eraseWithdrawn();

        // 계정 개인정보와 다른 대화의 메시지는 먼저 지우고, 신고된 대화의 메시지가 남아 다 지운 것으로 보지 않는다
        $this->assertModelExists($reportedMessage);
        $this->assertModelMissing($otherMessage);
        $this->assertEquals(['알 수 없음', null], [$this->findUser()->name, $this->findUser()->personal_info_erased_at]);

        $report->update(['handled_at' => now()]);
        $this->eraseWithdrawn();

        $this->assertModelMissing($reportedMessage);
        $this->assertNotNull($this->findUser()->personal_info_erased_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_계정에서_오류가_나도_다른_계정은_지우고_오류가_난_계정은_다음에_다시_지운다()
    {
        $this->createMessage($this->createConversation($this->leeJihoon, $this->kimMinsu), $this->user);
        $this->withdraw($this->user, 8);
        $this->withdraw($this->other, 8);
        $isBroken = true;
        Message::deleting(function () use (&$isBroken) {
            throw_if($isBroken, new \RuntimeException('저장소에 연결하지 못했습니다.'));
        });

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(1);

        $this->assertNull($this->findUser()->personal_info_erased_at);
        $this->assertNotNull(User::withTrashed()->findOrFail($this->other->id)->personal_info_erased_at);

        $isBroken = false;
        $this->eraseWithdrawn();

        $this->assertNotNull($this->findUser()->personal_info_erased_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 저장소에서_파일을_지우지_못하면_미디어_행을_남기고_다음에_다시_지운다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $inquiry = Inquiry::factory()->for($this->leeJihoon)->create();
        $message = $this->createMessage($conversation, $this->user);
        $textMessage = $this->createMessage($conversation, $this->user);
        $trainerProfile = $this->kimMinsu->trainerProfile;
        $medias = collect([
            $this->user->addMediaFile(UploadedFile::fake()->image('me.jpg'), 'img'),
            $inquiry->addMediaFile(UploadedFile::fake()->image('inquiry.jpg'), 'photo_imgs'),
            $message->addMediaFile(UploadedFile::fake()->image('photo.jpg'), 'photo_img'),
            $trainerProfile->addMediaFile(UploadedFile::fake()->image('profile.jpg'), 'photo_imgs'),
        ]);
        $filePaths = $medias->map(fn (Media $media) => $media->getPathRelativeToRoot());
        $this->withdraw($this->user, 8);
        $this->withdraw($this->kimMinsu, 8);

        // s3 디스크는 지우지 못하면 예외 없이 false 를 돌려준다 (config/filesystems.php 에 throw 가 없다)
        $disk = Storage::disk('s3');
        $brokenDisk = \Mockery::mock($disk);
        $brokenDisk->shouldReceive('delete')->andReturn(false);
        $brokenDisk->shouldReceive('deleteDirectory')->andReturn(false);
        Storage::set('s3', $brokenDisk);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(1);

        $this->assertNull($this->findUser()->personal_info_erased_at);
        $this->assertNull($this->findTrainer()->personal_info_erased_at);
        $medias->each(fn (Media $media) => $this->assertModelExists($media));
        // 파일과 상관없는 개인정보는 먼저 지운다
        $this->assertEquals(['알 수 없음', '알 수 없음'], [$this->findUser()->name, $this->findTrainer()->name]);
        $this->assertModelMissing($textMessage);

        Storage::set('s3', $disk);
        $this->eraseWithdrawn();

        $this->assertNotNull($this->findUser()->personal_info_erased_at);
        $this->assertNotNull($this->findTrainer()->personal_info_erased_at);
        $medias->each(fn (Media $media) => $this->assertModelMissing($media));
        $this->assertModelMissing($inquiry);
        $this->assertModelMissing($message);
        $filePaths->each(fn (string $filePath) => Storage::disk('s3')->assertMissing($filePath));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_개인정보를_지운_트레이너의_이름을_되돌릴_수_없고_상태는_바꿀_수_있다()
    {
        $centerTrainer = $this->kimMinsu->centerTrainers()->firstOrFail();
        $owner = $centerTrainer->center->owner;
        $this->withdraw($this->kimMinsu, 8);
        $this->eraseWithdrawn();

        // 지우기 전에 열어둔 수정 모달은 예전 이름을 그대로 보낸다
        $this->actingAs($owner)
            ->json('patch', "/api/owner/center-trainers/{$centerTrainer->id}", ['name' => '김민수', 'status' => CenterTrainerStatus::RESIGNED])
            ->assertStatus(403)
            ->assertJsonPath('message', '탈퇴하고 7일이 지난 트레이너의 이름은 바꿀 수 없습니다.');
        $this->assertEquals('알 수 없음', $this->findTrainer()->name);
        $this->assertEquals(CenterTrainerStatus::ACTIVE, $centerTrainer->fresh()->status);

        $this->actingAs($owner)
            ->json('patch', "/api/owner/center-trainers/{$centerTrainer->id}", ['name' => '알 수 없음', 'status' => CenterTrainerStatus::RESIGNED])
            ->assertStatus(200);
        $this->assertEquals(CenterTrainerStatus::RESIGNED, $centerTrainer->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 개인정보를_지운_뒤_같은_번호로_새로_가입할_수_있다()
    {
        $contact = $this->user->contact;
        $this->withdraw($this->user, 8);
        $this->eraseWithdrawn();

        $this->assertNull(User::getJoinBlockedMessage($contact));
        $this->assertNull(User::getJoinBlockedMessage('01099998888'));
    }
}
