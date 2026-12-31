<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\OrderedExamination;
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
        $this->postJson('/api/v1/results', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('ordered_examination_id');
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
    }
}
