<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C1-T1 (A1-D01): patient search uses only approved identifiers,
 * returns minimized candidates, and denies unauthorized roles.
 */
class PatientSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName, AccountStatus $status = AccountStatus::Active): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
        ]);
    }

    public function test_search_by_patient_id_returns_minimized_candidate(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
            'contact_phone' => '09171234567',
            'email' => 'maria@example.com',
            'address' => '123 Secret Street',
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $patient->id)
            ->assertJsonPath('data.0.first_name', 'Maria')
            ->assertJsonPath('data.0.last_name', 'Santos')
            ->assertJsonPath('data.0.date_of_birth', '1990-05-12')
            ->assertJsonPath('data.0.contact_phone_last4', '4567')
            ->assertJsonMissingPath('data.0.contact_phone')
            ->assertJsonMissingPath('data.0.email')
            ->assertJsonMissingPath('data.0.address');
    }

    public function test_search_by_visit_number_returns_that_patient(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create();
        Visit::factory()->create([
            'patient_id' => $patient->id,
            'visit_number' => '20261215-0001',
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?visit_number=20261215-0001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $patient->id);
    }

    public function test_search_by_exact_name_and_date_of_birth_returns_candidates(): void
    {
        $staff = $this->makeUser('registration_staff');
        Patient::factory()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-01-01',
        ]);
        Patient::factory()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '1985-06-06',
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?first_name=Juan&last_name=Dela%20Cruz&date_of_birth=2000-01-01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date_of_birth', '2000-01-01');
    }

    public function test_search_without_approved_identifier_is_rejected(): void
    {
        $staff = $this->makeUser('registration_staff');
        Patient::factory()->create(['contact_phone' => '09171234567']);

        // Phone alone is not an approved identifier (A1-D01).
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?contact_phone=09171234567')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');

        // Name without DOB is not an approved identifier either.
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?first_name=Juan&last_name=Dela%20Cruz')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');
    }

    public function test_unauthorized_roles_cannot_search_patients(): void
    {
        $patient = Patient::factory()->create();

        foreach (['cashier', 'collection_staff', 'bench_staff', 'auditor', 'administrator'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->actingAs($user, 'web')
                ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
                ->assertForbidden();
        }
    }

    public function test_unauthenticated_search_is_denied(): void
    {
        $patient = Patient::factory()->create();

        $this->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertUnauthorized();
    }

    public function test_inactive_registration_user_cannot_search(): void
    {
        $suspended = $this->makeUser('registration_staff', AccountStatus::Suspended);
        $patient = Patient::factory()->create();

        $this->actingAs($suspended, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertForbidden();
    }

    public function test_merged_duplicate_is_excluded_from_search(): void
    {
        $staff = $this->makeUser('registration_staff');
        $target = Patient::factory()->create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'date_of_birth' => '1995-03-03',
        ]);
        $source = Patient::factory()->create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'date_of_birth' => '1995-03-03',
            'merged_into_patient_id' => $target->id,
            'merged_at' => now(),
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?first_name=Ana&last_name=Reyes&date_of_birth=1995-03-03')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonMissing(['id' => $source->id]);
    }
}
