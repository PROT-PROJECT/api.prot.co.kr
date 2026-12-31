<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\PtHealthRecord;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\BaseTestCase;

class PtHealthRecordsTest extends BaseTestCase
{
    #[Test]
    public function 동의한_지정_트레이너만_쓰고_담당이_바뀌면_막히며_거절하면_지운다()
    {
        $center = Center::factory()->create(['owner_id' => Owner::factory()->create()->id]);
        [$first, $second] = Trainer::factory()->count(2)->create(['center_id' => $center->id]);
        foreach ([$first, $second] as $trainer) {
            CenterTrainer::query()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => today()->toDateString()]);
        }
        $member = User::factory()->create(['center_id' => $center->id]);
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $member->id]);
        $ticket = PtTicket::factory()->create(['center_id' => $center->id, 'center_user_id' => $centerUser->id, 'trainer_id' => $first->id]);
        $body = ['pain_parts' => '왼쪽 무릎', 'avoid_moves' => '점프', 'intensity_notes' => null];
        $write = fn (Trainer $trainer) => $this->actingAs($trainer)->withHeader(Center::REQUEST_HEADER, $center->id)->json('put', "/api/trainer/pt-tickets/{$ticket->id}/health-record", $body);
        $read = fn (Trainer $trainer) => $this->actingAs($trainer)->json('get', "/api/trainer/center-users/{$centerUser->id}/health-records")->assertStatus(200);
        $consent = fn (User $user, bool $isAgreed) => $this->actingAs($user)->json('patch', "/api/pt-tickets/{$ticket->id}/health-consent", ['is_agreed' => $isAgreed]);

        $write($first)->assertStatus(403);
        $consent(User::factory()->create(), true)->assertStatus(403);
        $consent($member, true)->assertStatus(200);
        $consent($member, true)->assertStatus(200);
        $this->assertSame(1, $member->consentRecords()->where('document', 'PT_HEALTH')->count());
        $write($first)->assertStatus(200);
        $this->assertNotSame('왼쪽 무릎', DB::table('pt_health_records')->value('pain_parts'));
        $read($first)->assertJsonPath('data.0.pain_parts', '왼쪽 무릎');
        $write($second)->assertStatus(403);

        $ticket->update(['trainer_id' => $second->id]);
        $read($first)->assertJsonCount(0, 'data');
        $read($second)->assertJsonCount(0, 'data');
        $this->actingAs($member)->json('get', '/api/health-consents')->assertJsonPath('data.0.status', 'HANDOVER');

        $consent($member, true)->assertStatus(200);
        $read($second)->assertJsonPath('data.0.avoid_moves', '점프');

        $consent($member, false)->assertStatus(200);
        $this->assertSame(0, PtHealthRecord::query()->count());
        $this->assertNotNull($member->consentRecords()->where('document', 'PT_HEALTH')->first()->withdrawn_at);
    }

    #[Test]
    public function 계약이_끝난_건강정보는_지운다()
    {
        $member = User::factory()->create();
        $centerUser = CenterUser::factory()->create(['user_id' => $member->id]);
        $ticket = PtTicket::factory()->expired()->create(['center_user_id' => $centerUser->id]);
        PtHealthRecord::query()->create(['pt_ticket_id' => $ticket->id, 'user_id' => $member->id, 'center_id' => $ticket->center_id, 'trainer_id' => $ticket->trainer_id, 'consented_at' => now()]);

        $this->artisan('pt-health:purge')->assertSuccessful();

        $this->assertSame(0, PtHealthRecord::query()->count());
    }

    #[Test]
    public function 탈퇴하면_트레이너에게_막히고_개인정보를_지울_때_건강정보도_지운다()
    {
        $member = User::factory()->create();
        $centerUser = CenterUser::factory()->create(['user_id' => $member->id]);
        $ticket = PtTicket::factory()->create(['center_user_id' => $centerUser->id]);
        CenterTrainer::query()->create(['center_id' => $ticket->center_id, 'trainer_id' => $ticket->trainer_id, 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => today()->toDateString()]);
        $this->actingAs($member)->json('patch', "/api/pt-tickets/{$ticket->id}/health-consent", ['is_agreed' => true])->assertStatus(200);
        $member->withdraw(null);

        $this->actingAs($ticket->trainer)->json('get', "/api/trainer/center-users/{$centerUser->id}/health-records")->assertStatus(200)->assertJsonCount(0, 'data');

        $member->erasePersonalInfo();

        $this->assertSame(0, PtHealthRecord::query()->count());
        $this->assertNotNull($member->consentRecords()->where('document', 'PT_HEALTH')->first()->withdrawn_at);
    }


    #[Test]
    public function 명부_행이_지워지거나_회원_연결이_바뀌면_트레이너는_건강정보를_보거나_쓰지_않는다()
    {
        $member = User::factory()->create();
        $centerUser = CenterUser::factory()->create(['user_id' => $member->id]);
        $ticket = PtTicket::factory()->create(['center_user_id' => $centerUser->id]);
        CenterTrainer::query()->create(['center_id' => $ticket->center_id, 'trainer_id' => $ticket->trainer_id, 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => today()->toDateString()]);
        $this->actingAs($member)->json('patch', "/api/pt-tickets/{$ticket->id}/health-consent", ['is_agreed' => true])->assertStatus(200);
        $read = fn () => $this->actingAs($ticket->trainer)->json('get', "/api/trainer/center-users/{$centerUser->id}/health-records")->assertStatus(200);
        $write = fn () => $this->actingAs($ticket->trainer)->json('put', "/api/trainer/pt-tickets/{$ticket->id}/health-record", ['pain_parts' => '허리', 'avoid_moves' => null, 'intensity_notes' => null]);

        foreach ([['deleted_at' => now()], ['user_id' => null], ['user_id' => User::factory()->create()->id]] as $change) {
            $centerUser->forceFill($change)->save();
            $read()->assertJsonCount(0, 'data');
            $write()->assertStatus(403);
            $centerUser->forceFill(['deleted_at' => null, 'user_id' => $member->id])->save();
        }

        $write()->assertStatus(200);
        $read()->assertJsonPath('data.0.pain_parts', '허리');
    }
}
