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

    private static function toSeoulMinute(string $dateTime): string
    {
        return Carbon::parse($dateTime)->timezone(config('app.timezone'))->format('Y-m-d H:i');
    }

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

        $todayNotice = $today[3];
        $lesson = Message::query()->findOrFail($todayNotice['id'])->lesson;
        $this->assertEquals([LessonStatus::COMPLETED, $this->getSeededTrainerNamed('김민수')->id, null, $lesson->round], [$lesson->status, $lesson->trainer_id, $lesson->satisfaction, $todayNotice['lesson_round']]);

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

        $this->assertEquals(0, Conversation::query()->where('type', ConversationType::OWNER_TRAINER)->count());
    }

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
