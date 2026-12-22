<?php

namespace Tests\Concerns;

use App\Enums\ConversationType;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\LessonJournal;
use App\Models\Message;
use App\Models\Review;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

/*
 * TestSeeder 가 만든 12 메시지 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 새벽, 대화 시각 사이, 자정 직후, 밤)가 같이 쓴다.
 * 오늘 대화는 14:01 ~ 14:14(대표 패널은 14:14 ~ 14:33)이고, 시더를 그 전에 돌리면 마지막 메시지가 1분 전이 되게 앞당긴다 (TestSeeder::getTodayMessageAt)
 */
trait AssertsSeededMessageScreens
{
    private function getSeededUserOf(string $userName): User
    {
        return User::query()->findOrFail(CenterUser::query()->where('name', $userName)->firstOrFail()->user_id);
    }

    private function getSeededTrainerNamed(string $name): Trainer
    {
        return Trainer::query()->where('name', $name)->firstOrFail();
    }

    // 응답의 시각(UTC ISO 8601)을 서울 시각 'Y-m-d H:i' 로
    private static function toSeoulMinute(string $dateTime): string
    {
        return Carbon::parse($dateTime)->timezone(config('app.timezone'))->format('Y-m-d H:i');
    }

    // 회원앱 대화 목록 (이지훈): 김민수 트레이너 "다음 수업 때 뵙겠습니다!" 오후 2:14 읽지 않은 2, 최서연 트레이너 "네 그때 뵙겠습니다 😊" 어제 읽지 않은 1
    protected function assertLeeJihoonConversations(): void
    {
        $rows = $this->actingAs($this->getSeededUserOf('이지훈'))->json('get', '/api/conversations')->assertStatus(200)->assertJsonPath('meta.total', 2)->json('data');

        $this->assertEquals(
            [[ConversationType::USER_TRAINER, '김민수', '다음 수업 때 뵙겠습니다!', 2, null], [ConversationType::USER_TRAINER, '최서연', TestSeeder::CHOI_SEOYEON_REPLY, 1, null]],
            collect($rows)->map(fn (array $row) => [$row['type'], $row['trainer']['name'], $row['latest_message']['body'], $row['unread_count'], $row['block_id']])->all()
        );
        $this->assertEquals(TestSeeder::getTodayMessageAt('14:14', '14:14')->format('Y-m-d H:i'), self::toSeoulMinute($rows[0]['latest_message']['created_at']));
        $this->assertEquals(today()->subDay()->toDateString(), substr(self::toSeoulMinute($rows[1]['latest_message']['created_at']), 0, 10));
    }

    /*
     * 트레이너앱 대화 목록 (김민수): 이지훈 "다음 수업 때 뵙겠습니다!", 정태호 "첫 PT였는데 재밌어요. 감사합니다 😊" 어제. 둘 다 읽음이고 메시지 없이 연 박지영 대화는 빠진다.
     * 셋째 행은 03 트레이너 홈 문의 카드 "1 응답" 을 채우는 이수민 대화(그제, 읽지 않은 2). 짐무드 선릉점 대화는 지금 센터가 아니라 빠진다
     */
    protected function assertKimMinsuConversations(): void
    {
        $kimMinsu = $this->getSeededTrainerNamed('김민수');
        $rows = $this->actingAs($kimMinsu)->json('get', '/api/trainer/conversations')->assertStatus(200)->json('data');

        $this->assertEquals(
            [['이지훈', '다음 수업 때 뵙겠습니다!', 0], ['정태호', TestSeeder::JUNG_TAEHO_MESSAGE, 0], ['이수민', collect(TestSeeder::LEE_SUMIN_UNREAD_MESSAGES)->last()[1], count(TestSeeder::LEE_SUMIN_UNREAD_MESSAGES)]],
            collect($rows)->map(fn (array $row) => [$row['center_user']['name'], $row['latest_message']['body'], $row['unread_count']])->all()
        );
        $this->assertEquals(today()->subDay()->toDateString(), substr(self::toSeoulMinute($rows[1]['latest_message']['created_at']), 0, 10));

        $parkJiyoungId = CenterUser::query()->where('name', '박지영')->firstOrFail()->id;
        $this->assertEquals(0, Conversation::query()->where('trainer_id', $kimMinsu->id)->where('center_user_id', $parkJiyoungId)->sole()->messages()->count());
    }

    /*
     * 이지훈과 김민수 대화 (회원앱 대화, 트레이너 대화 상세): 오늘 5건의 순서, 시각, 보낸 쪽. 14:10 PT 수업 종료 카드는 만족도를 응답하지 않은 이지훈 완료 수업이다.
     * 그 전에 리뷰 관리 이지훈 예시 리뷰를 받은 수업의 PT 수업 종료 카드, 어제 수업일지 도착 카드(수업일지 도착 알림과 같은 일지), 어제 김민수가 보낸 사진과 파일이 있다
     */
    protected function assertLeeJihoonKimMinsuMessages(): void
    {
        $leeJihoon = $this->getSeededUserOf('이지훈');
        $conversationId = $this->actingAs($leeJihoon)->json('get', '/api/conversations')->json('data.0.id');
        $rows = collect($this->json('get', "/api/conversations/{$conversationId}/messages", ['per_page' => 50])->assertStatus(200)->assertJsonPath('meta.total', 9)->json('data'))->reverse()->values();

        $today = $rows->slice(4)->values();
        $this->assertEquals(
            collect(TestSeeder::LEE_JIHOON_TODAY_MESSAGES)->map(fn (array $message) => [
                (int) ($message[0] === User::class), $message[2], $message[3], TestSeeder::getTodayMessageAt($message[1], '14:14')->format('Y-m-d H:i'),
            ])->all(),
            $today->map(fn (array $row) => [$row['is_mine'], $row['type'], $row['body'], self::toSeoulMinute($row['created_at'])])->all()
        );

        // 오늘 PT 수업 종료 카드: 만족도를 응답하지 않은 이지훈의 김민수 완료 수업, 카드보다 먼저 끝났다. 카드 위 "PT N회차" 는 그 수업 회차다
        $todayNotice = $today[3];
        $lesson = Message::query()->findOrFail($todayNotice['id'])->lesson;
        $this->assertEquals([LessonStatus::COMPLETED, $this->getSeededTrainerNamed('김민수')->id, null, $lesson->round], [$lesson->status, $lesson->trainer_id, $lesson->satisfaction, $todayNotice['lesson_round']]);

        // 그 전 PT 수업 종료 카드는 리뷰 관리 이지훈 예시 리뷰를 받은 수업이고, 어제 수업일지 도착 카드는 수업일지 도착 알림과 같은 일지의 수업이다. 사진과 파일은 어제 김민수가 보냈다
        $repliedLessonId = Review::query()->where('content', TestSeeder::LEE_JIHOON_REPLIED_REVIEW)->sole()->lesson_id;
        $this->assertEquals([MessageType::LESSON_ENDED, $repliedLessonId], [$rows[0]['type'], $rows[0]['lesson_id']]);
        $arrivedJournal = LessonJournal::query()->where('lesson_id', $rows[1]['lesson_id'])->sole();
        $this->assertEquals([MessageType::JOURNAL_ARRIVED, $leeJihoon->id], [$rows[1]['type'], $arrivedJournal->lesson->centerUser->user_id]);
        $this->assertNotNull($arrivedJournal->written_at);
        $this->assertEquals([MessageType::PHOTO, 'trainer_photo.png', null], [$rows[2]['type'], $rows[2]['photo_img']['name'], $rows[2]['attachment_file']]);
        $this->assertEquals([MessageType::FILE, 'trainer_photo_1.png', null], [$rows[3]['type'], $rows[3]['attachment_file']['name'], $rows[3]['photo_img']]);
        $this->assertEquals(today()->subDay()->toDateString(), substr(self::toSeoulMinute($rows[1]['created_at']), 0, 10));
        $this->assertEquals(today()->subDay()->toDateString(), substr(self::toSeoulMinute($rows[2]['created_at']), 0, 10));
    }

    // 대표 회원 메시지 패널: 박서연, 부제 "담당 트레이너 · 김민수", 5건의 순서와 보낸 사람 "박지훈 대표"
    protected function assertParkSeoyeonOwnerMessages(): void
    {
        $owner = Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
        $parkSeoyeon = CenterUser::query()->where('name', '박서연')->firstOrFail();

        $conversation = $this->actingAs($owner)->json('post', '/api/owner/conversations', ['center_user_id' => $parkSeoyeon->id])->assertStatus(200)->json('data');
        $this->assertEquals(['박서연', '김민수'], [$conversation['center_user']['name'], $conversation['center_user']['pt_ticket']['trainer']['name']]);
        $this->assertEquals(1, Conversation::query()->where('type', ConversationType::OWNER_USER)->count());

        $rows = collect($this->json('get', "/api/owner/conversations/{$conversation['id']}/messages")->assertStatus(200)->json('data'))->reverse()->values();
        $this->assertEquals(
            collect(TestSeeder::PARK_SEOYEON_OWNER_MESSAGES)->map(fn (array $message) => [
                $message[0] === Owner::class ? '박지훈' : '박서연', (new $message[0]())->getMorphClass(), $message[2], TestSeeder::getTodayMessageAt($message[1], '14:33')->format('Y-m-d H:i'),
            ])->all(),
            $rows->map(fn (array $row) => [$row['sender']['name'], $row['sender_type'], $row['body'], self::toSeoulMinute($row['created_at'])])->all()
        );

        // 대표와 트레이너 대화는 없다 (트레이너와 대화 패널의 빈 상태)
        $this->assertEquals(0, Conversation::query()->where('type', ConversationType::OWNER_TRAINER)->count());
    }

    // 채팅 설정 (박지영): "트레이너 2명" 장인범, 김민수. 차단한 김민수는 박지영에게 보낼 수 없다. 이지훈은 차단이 없다
    protected function assertParkJiyoungBlocks(): void
    {
        $parkJiyoung = $this->getSeededUserOf('박지영');

        $response = $this->actingAs($parkJiyoung)->json('get', '/api/blocks')->assertStatus(200)->assertJsonPath('meta.total', 2);
        $this->assertEquals(['장인범', '김민수'], collect($response->json('data'))->pluck('trainer.name')->all());
        $this->assertEquals(0, Block::query()->where('user_id', $this->getSeededUserOf('이지훈')->id)->count());

        $kimMinsu = $this->getSeededTrainerNamed('김민수');
        $conversation = Conversation::query()->where('trainer_id', $kimMinsu->id)->where('center_user_id', CenterUser::query()->where('name', '박지영')->firstOrFail()->id)->sole();
        $this->actingAs($kimMinsu)->json('post', "/api/trainer/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '메시지를 보낼 수 없는 회원입니다.');
    }

    /*
     * 보낸 메시지, 읽은 시각, 대화를 연 시각, 차단한 시각은 시더를 돌린 시각보다 앞이고, 읽은 시각은 보낸 시각보다 앞서지 않는다.
     * 보낸 사람은 그 대화에 참여한 사람이고, PT 수업 종료 카드는 그 대화 회원의 끝난 수업 뒤에, 수업일지 도착 카드는 그 수업 일지를 작성한 뒤에 수업 트레이너가 보냈다.
     * 회원, 트레이너, 대표는 id 가 겹칠 수 있어 보낸 사람은 종류와 id 를 같이 본다
     */
    protected function assertSeededMessageTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $messages = Message::query()->with(['conversation.centerUser', 'conversation.center', 'lesson.journal'])->get();

        $this->assertNotEmpty($messages);
        $invalid = $messages->reject(function (Message $message) use ($now) {
            $createdAt = $message->created_at->format('Y-m-d H:i:s');
            $conversation = $message->conversation;
            $userType = (new User())->getMorphClass();
            $trainerType = (new Trainer())->getMorphClass();
            $participants = [
                [$userType, $conversation->centerUser?->user_id],
                [$trainerType, $conversation->trainer_id],
                [(new Owner())->getMorphClass(), in_array($conversation->type, ConversationType::forOwner(), true) ? $conversation->center->owner_id : null],
            ];
            $sender = [$message->sender_type, $message->sender_id];
            $isLessonNotice = in_array($message->type, MessageType::getLessonNoticeTypes(), true);
            $noticeAfter = $message->type === MessageType::JOURNAL_ARRIVED ? $message->lesson?->journal?->written_at : $message->lesson?->ended_at;
            $isValidRequest = !$isLessonNotice || ($message->lesson->status === LessonStatus::COMPLETED
                && [$trainerType, $message->lesson->trainer_id] === $sender
                && $message->lesson->center_user_id === $conversation->center_user_id
                && $noticeAfter !== null
                && $noticeAfter <= $createdAt);

            return $createdAt < $now
                && ($message->read_at === null || ($message->read_at >= $createdAt && $message->read_at < $now))
                && in_array($sender, $participants, true)
                && $conversation->created_at->format('Y-m-d H:i:s') <= $createdAt
                && $isValidRequest;
        });
        $this->assertCount(0, $invalid, $invalid->pluck('id')->toJson());

        $this->assertEquals(0, Conversation::query()->where('created_at', '>=', $now)->count());
        $this->assertEquals(0, Block::query()->where('created_at', '>=', $now)->count());
    }
}
