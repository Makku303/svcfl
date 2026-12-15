<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationPriceRecord;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C2-T1: examination catalog CRUD, effective-dated price records,
 * deactivation, authorization, audit, and snapshot stability.
 */
class CatalogExaminationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_catalog_administrator_can_create_an_examination_with_an_initial_price_record(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'CBC-001',
                'name' => 'Complete Blood Count',
                'description' => 'Full blood count panel',
                'unit_price' => '450.00',
                'unit' => 'test',
            ])
            ->assertCreated()
            ->assertJsonPath('examination.code', 'CBC-001')
            ->assertJsonPath('examination.name', 'Complete Blood Count')
            ->assertJsonPath('examination.unit_price', '450.00')
            ->assertJsonPath('examination.price_at_now', '450.00')
            ->assertJsonPath('examination.is_orderable_now', true)
            ->assertJsonPath('examination.is_active', true)
            ->assertJsonPath('examination.reference_range', null)
            ->assertJsonPath('examination.critical_threshold', null)
            ->assertJsonCount(1, 'examination.price_records')
            ->assertJsonPath('examination.price_records.0.unit_price', '450.00');

        $this->assertDatabaseHas('examinations', [
            'id' => $response->json('examination.id'),
            'code' => 'CBC-001',
            'unit_price' => '450.00',
        ]);
        $this->assertDatabaseHas('examination_price_records', [
            'examination_id' => $response->json('examination.id'),
            'unit_price' => '450.00',
            'recorded_by' => $admin->id,
        ]);
    }

    public function test_examination_creation_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'AUD-001',
                'name' => 'Audited Examination',
                'unit_price' => '100.00',
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::ExaminationCreated->value)
            ->where('entity_type', Examination::class)
            ->where('entity_id', $response->json('examination.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('AUD-001', $event->details['code']);
        $this->assertSame('100.00', $event->details['unit_price']);
    }

    public function test_duplicate_examination_code_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        Examination::factory()->create(['code' => 'DUP-001']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'DUP-001',
                'name' => 'Duplicate',
                'unit_price' => '10.00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertSame(1, Examination::query()->where('code', 'DUP-001')->count());
    }

    public function test_negative_price_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'NEG-001',
                'name' => 'Negative Price',
                'unit_price' => '-5.00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');

        $this->assertSame(0, Examination::query()->count());
    }

    public function test_missing_required_fields_are_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', ['name' => 'No Code'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'unit_price']);
    }

    public function test_unauthorized_role_cannot_create_an_examination(): void
    {
        $cashier = $this->makeUser('cashier');

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'DENY-001',
                'name' => 'Denied',
                'unit_price' => '10.00',
            ])
            ->assertForbidden();

        $this->assertSame(0, Examination::query()->count());
    }

    public function test_unauthenticated_creation_is_denied(): void
    {
        $this->postJson('/api/v1/catalog/examinations', [
            'code' => 'ANON-001',
            'name' => 'Anonymous',
            'unit_price' => '10.00',
        ])->assertUnauthorized();

        $this->assertSame(0, Examination::query()->count());
    }

    public function test_ordering_staff_can_browse_but_not_administer_examinations(): void
    {
        $staff = $this->makeUser('registration_staff');
        Examination::factory()->create(['code' => 'BROWSE-001']);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/examinations')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'BROWSE-001');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'BROWSE-002',
                'name' => 'Cannot Create',
                'unit_price' => '10.00',
            ])
            ->assertForbidden();
    }

    public function test_cashier_cannot_browse_the_catalog(): void
    {
        $cashier = $this->makeUser('cashier');
        Examination::factory()->create();

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/catalog/examinations')
            ->assertForbidden();
    }

    public function test_update_changes_definition_fields_and_audits(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'UPD-001', 'name' => 'Old Name']);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'name' => 'New Name',
                'description' => 'Fasting 8 hours',
            ])
            ->assertOk()
            ->assertJsonPath('examination.name', 'New Name')
            ->assertJsonPath('examination.description', 'Fasting 8 hours');

        $this->assertDatabaseHas('examinations', [
            'id' => $examination->id,
            'name' => 'New Name',
            'description' => 'Fasting 8 hours',
        ]);
        $this->assertNotNull(AuditEvent::query()
            ->where('action', AuditAction::ExaminationUpdated->value)
            ->where('entity_id', $examination->id)
            ->first());
    }

    public function test_update_with_unit_price_appends_a_price_record_and_refreshes_the_cache(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'UPD-002', 'unit_price' => '100.00']);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'unit_price' => '150.00',
            ])
            ->assertOk()
            ->assertJsonPath('examination.unit_price', '150.00')
            ->assertJsonPath('examination.price_at_now', '150.00');

        $this->assertDatabaseHas('examinations', ['id' => $examination->id, 'unit_price' => '150.00']);
        $this->assertDatabaseHas('examination_price_records', [
            'examination_id' => $examination->id,
            'unit_price' => '150.00',
            'recorded_by' => $admin->id,
        ]);
    }

    public function test_recording_a_future_price_does_not_change_the_current_price(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'FUT-001', 'unit_price' => '100.00']);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '100.00',
            'effective_from' => now()->subDay(),
            // Bounded so the future record does not overlap (2026-12-15
            // overlap standard); the assertion under test is unchanged.
            'effective_to' => now()->addDays(7),
            'recorded_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '200.00',
                'effective_from' => now()->addDays(7)->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('price_record.unit_price', '200.00');

        $this->assertSame('100.00', (string) $examination->refresh()->unit_price);
        $this->assertSame('100.00', $examination->priceAt(now()));
        $this->assertSame('200.00', $examination->priceAt(now()->addDays(8)));
    }

    public function test_price_at_resolves_the_latest_covering_record(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'RES-001', 'unit_price' => '999.00']);

        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '100.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'recorded_by' => $admin->id,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '120.00',
            'effective_from' => now()->subDays(10),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $this->assertSame('100.00', $examination->priceAt(now()->subDays(20)));
        $this->assertSame('120.00', $examination->priceAt(now()));
        $this->assertSame('120.00', $examination->priceAt(now()->addDays(5)));
    }

    public function test_overlapping_price_window_is_rejected_but_touching_window_is_allowed(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'OVL-001', 'unit_price' => '100.00']);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '100.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'recorded_by' => $admin->id,
        ]);

        // Overlapping the existing window: rejected, nothing written.
        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '110.00',
                'effective_from' => now()->subDays(20)->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertSame(1, ExaminationPriceRecord::query()->where('examination_id', $examination->id)->count());

        // Touching boundary (starts exactly when the prior ends): allowed.
        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '110.00',
                'effective_from' => now()->subDays(10)->toDateTimeString(),
            ])
            ->assertCreated();
    }

    public function test_price_record_with_end_before_start_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'WIN-001']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '100.00',
                'effective_from' => now()->addDay()->toDateTimeString(),
                'effective_to' => now()->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_to');

        $this->assertSame(0, ExaminationPriceRecord::query()->where('examination_id', $examination->id)->count());
    }

    public function test_deactivation_makes_the_examination_not_orderable_and_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'DEA-001', 'is_active' => true]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('examination.is_active', false)
            ->assertJsonPath('examination.is_orderable_now', false);

        $this->assertFalse($examination->refresh()->isOrderableAt(now()));
        $this->assertNotNull(AuditEvent::query()
            ->where('action', AuditAction::ExaminationDeactivated->value)
            ->where('entity_id', $examination->id)
            ->first());
    }

    public function test_double_deactivation_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'DEA-002', 'is_active' => false]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/deactivate')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
    }

    public function test_reactivation_restores_orderability(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'REA-001', 'is_active' => false]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/reactivate')
            ->assertOk()
            ->assertJsonPath('examination.is_active', true)
            ->assertJsonPath('examination.is_orderable_now', true);

        $this->assertNotNull(AuditEvent::query()
            ->where('action', AuditAction::ExaminationReactivated->value)
            ->where('entity_id', $examination->id)
            ->first());
    }

    public function test_examination_without_price_history_falls_back_to_the_cache_price(): void
    {
        $examination = Examination::factory()->create(['code' => 'LEG-001', 'unit_price' => '0.00', 'is_active' => true]);

        $this->assertSame('0.00', $examination->priceAt(now()));
        $this->assertTrue($examination->isOrderableAt(now()));
    }

    public function test_examination_with_only_future_prices_is_not_orderable_now(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'FUT-002', 'is_active' => true]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '100.00',
            'effective_from' => now()->addDays(3),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $this->assertFalse($examination->isOrderableAt(now()));
        $this->assertTrue($examination->isOrderableAt(now()->addDays(4)));
    }
}
