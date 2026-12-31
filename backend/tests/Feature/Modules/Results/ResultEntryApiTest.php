<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Models\Result;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResultEntryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function makeBenchUser(): User
    {
        $role = Role::query()->where('name', RoleName::BenchStaff->value)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_authenticated_bench_staff_can_enter_a_structured_result(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $response = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
            'unit' => null,
            'flag' => 'H',
            'entered_by' => 999999,
            'entry_source' => 'instrument',
        ]);

        $response->assertCreated()
            ->assertJsonPath('result.value', '5.4')
            ->assertJsonPath('result.flag', 'H')
            ->assertJsonPath('result.entered_by', $actor->id)
            ->assertJsonPath('result.entry_source', 'manual')
            ->assertJsonPath('result.validation_status', 'missing_metadata');
    }

    public function test_duplicate_entry_api_request_is_rejected(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $payload = [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ];

        $this->postJson('/api/v1/results', $payload)->assertCreated();

        $auditCount = AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count();

        $this->postJson('/api/v1/results', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('ordered_examination_id');

        $this->assertSame($auditCount, AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count());
        $this->assertSame(1, Result::query()->where('ordered_examination_id', $workItem->id)->count());
    }

    public function test_unauthorized_actor_cannot_enter_a_result(): void
    {
        $role = Role::query()->where('name', RoleName::Cashier->value)->firstOrFail();
        $actor = User::factory()->create(['role_id' => $role->id]);
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ])->assertForbidden();

        $this->assertSame(0, Result::query()->where('ordered_examination_id', $workItem->id)->count());
        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count());
    }

    public function test_unauthenticated_actor_cannot_enter_a_result(): void
    {
        $workItem = OrderedExamination::factory()->create();

        $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ])->assertUnauthorized();

        $this->assertSame(0, Result::query()->where('ordered_examination_id', $workItem->id)->count());
    }

    public function test_successful_entry_is_attributed_to_the_authenticated_actor(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $response = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);

        $response->assertCreated();

        $resultId = $response->json('result.id');
        $event = AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->where('entity_type', Result::class)
            ->where('entity_id', $resultId)
            ->sole();

        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame($workItem->id, $event->details['ordered_examination_id']);
        $this->assertSame('manual', $event->details['entry_source']);
        $this->assertArrayNotHasKey('value', $event->details);
    }
}
