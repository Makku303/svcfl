<?php

namespace Tests\Feature\Modules\Specimens;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpecimenWorklistQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_default_worklist_uses_status_membership_and_stable_status_fifo_order(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $oldAwaiting = $this->makeSpecimen(
            SpecimenStatus::AwaitingCollection,
            'ACC-WORKLIST-001',
            'BC-WORKLIST-001',
            CarbonImmutable::parse('2026-12-30 08:00:00'),
            collectedAt: now(),
        );
        $newAwaiting = $this->makeSpecimen(
            SpecimenStatus::AwaitingCollection,
            'ACC-WORKLIST-002',
            'BC-WORKLIST-002',
            CarbonImmutable::parse('2026-12-31 08:00:00'),
        );
        $collected = $this->makeSpecimen(
            SpecimenStatus::Collected,
            'ACC-WORKLIST-003',
            'BC-WORKLIST-003',
            CarbonImmutable::parse('2026-12-29 08:00:00'),
        );
        $received = $this->makeSpecimen(
            SpecimenStatus::Received,
            'ACC-WORKLIST-004',
            'BC-WORKLIST-004',
            CarbonImmutable::parse('2026-12-28 08:00:00'),
        );

        $response = $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist')
            ->assertOk();

        $this->assertSame(
            [$oldAwaiting->id, $newAwaiting->id, $collected->id],
            array_column($response->json('specimens'), 'id'),
        );
        $this->assertNotContains($received->id, array_column($response->json('specimens'), 'id'));
        $this->assertSame(['specimens'], array_keys($response->json()));
    }

    public function test_bench_staff_can_view_status_specific_received_worklist(): void
    {
        $benchStaff = $this->makeUser(RoleName::BenchStaff);
        $received = $this->makeSpecimen(
            SpecimenStatus::Received,
            'ACC-BENCH-001',
            'BC-BENCH-001',
            CarbonImmutable::parse('2026-12-31 08:00:00'),
            visitNumber: 'VIS-BENCH-001',
        );

        $this->actingAs($benchStaff, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=received')
            ->assertOk()
            ->assertJsonPath('specimens.0.id', $received->id)
            ->assertJsonCount(1, 'specimens');
    }

    public function test_explicit_status_and_exact_operational_identifier_search_are_supported(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $specimen = $this->makeSpecimen(
            SpecimenStatus::Received,
            'ACC-EXACT-001',
            'BC-EXACT-001',
            CarbonImmutable::parse('2026-12-31 08:00:00'),
            orderNumber: 'ORD-EXACT-001',
            visitNumber: 'VIS-EXACT-001',
            patientName: 'PatientSearchMustNotMatch',
        );
        $otherStatus = $this->makeSpecimen(
            SpecimenStatus::Collected,
            'ACC-EXACT-002',
            'BC-EXACT-002',
            CarbonImmutable::parse('2026-12-31 09:00:00'),
        );

        foreach (['ACC-EXACT-001', 'BC-EXACT-001', 'ORD-EXACT-001', 'VIS-EXACT-001'] as $identifier) {
            $this->actingAs($collector, 'sanctum')
                ->getJson('/api/v1/specimens/worklist?status=received&search='.urlencode($identifier))
                ->assertOk()
                ->assertJsonPath('specimens.0.id', $specimen->id)
                ->assertJsonCount(1, 'specimens');
        }

        $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=received&search=ACC-EXACT')
            ->assertOk()
            ->assertJsonCount(0, 'specimens');

        $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=received&search=PatientSearchMustNotMatch')
            ->assertOk()
            ->assertJsonCount(0, 'specimens');

        $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=received')
            ->assertOk()
            ->assertJsonPath('specimens.0.id', $specimen->id)
            ->assertJsonCount(1, 'specimens')
            ->assertJsonMissing(['id' => $otherStatus->id]);
    }

    public function test_worklist_preserves_response_fields_status_validation_and_authorization(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = $this->makeSpecimen(
            SpecimenStatus::AwaitingCollection,
            'ACC-API-001',
            'BC-API-001',
            CarbonImmutable::parse('2026-12-31 08:00:00'),
            visitNumber: 'VIS-API-001',
        );

        $response = $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=%20awaiting_collection%20')
            ->assertOk()
            ->assertJsonStructure([
                'specimens' => [[
                    'id',
                    'accession_number',
                    'barcode_identifier',
                    'specimen_type',
                    'status',
                    'status_label',
                    'collected_at',
                    'received_at',
                    'events',
                    'patient' => ['id', 'first_name', 'last_name', 'date_of_birth'],
                    'visit' => ['id', 'visit_number'],
                    'examination' => ['id', 'description', 'specimen_type'],
                ]],
            ]);
        $this->assertSame($specimen->id, $response->json('specimens.0.id'));
        $this->assertSame('VIS-API-001', $response->json('specimens.0.visit.visit_number'));

        $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=not_a_specimen_status')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/specimens/worklist')
            ->assertForbidden();
    }

    private function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    private function makeSpecimen(
        SpecimenStatus $status,
        string $accessionNumber,
        string $barcode,
        CarbonImmutable $createdAt,
        ?string $orderNumber = null,
        ?string $visitNumber = null,
        ?string $patientName = null,
        ?DateTimeInterface $collectedAt = null,
    ): Specimen {
        $specimen = Specimen::factory()->create([
            'status' => $status,
            'accession_number' => $accessionNumber,
            'barcode_identifier' => $barcode,
            'created_at' => $createdAt,
            'collected_at' => $collectedAt,
        ]);

        $order = $specimen->orderedExamination->order;
        if ($orderNumber !== null) {
            $order->forceFill(['order_number' => $orderNumber])->save();
        }

        $visit = $order->visit;
        if ($visitNumber !== null) {
            $visit->forceFill(['visit_number' => $visitNumber])->save();
        }
        if ($patientName !== null) {
            $visit->patient->forceFill(['first_name' => $patientName])->save();
        }

        return $specimen;
    }
}
