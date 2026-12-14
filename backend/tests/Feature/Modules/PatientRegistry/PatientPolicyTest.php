<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Policies\PatientPolicy;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatientPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected PatientPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->policy = app(PatientPolicy::class);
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

    public function test_registration_roles_can_search_view_create_and_update_patients(): void
    {
        $patient = Patient::factory()->create();

        foreach (['registration_staff', 'registration_lead'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->assertTrue($this->policy->viewAny($user), $roleName);
            $this->assertTrue($this->policy->view($user, $patient), $roleName);
            $this->assertTrue($this->policy->create($user), $roleName);
            $this->assertTrue($this->policy->update($user, $patient), $roleName);
        }
    }

    public function test_non_registration_roles_cannot_access_patients(): void
    {
        $patient = Patient::factory()->create();

        foreach (['cashier', 'collection_staff', 'bench_staff', 'result_reviewer', 'result_authorizer', 'result_release_staff', 'catalog_administrator', 'auditor', 'administrator'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->assertFalse($this->policy->viewAny($user), $roleName);
            $this->assertFalse($this->policy->view($user, $patient), $roleName);
            $this->assertFalse($this->policy->create($user), $roleName);
            $this->assertFalse($this->policy->update($user, $patient), $roleName);
        }
    }

    public function test_patient_deletion_is_never_permitted(): void
    {
        $patient = Patient::factory()->create();
        $lead = $this->makeUser('registration_lead');
        $admin = $this->makeUser('administrator');

        $this->assertFalse($this->policy->delete($lead, $patient));
        $this->assertFalse($this->policy->restore($lead, $patient));
        $this->assertFalse($this->policy->forceDelete($lead, $patient));
        $this->assertFalse($this->policy->delete($admin, $patient));
    }

    public function test_inactive_registration_user_is_denied(): void
    {
        $patient = Patient::factory()->create();
        $suspended = $this->makeUser('registration_staff', AccountStatus::Suspended);

        $this->assertFalse($this->policy->viewAny($suspended));
        $this->assertFalse($this->policy->create($suspended));
        $this->assertFalse($this->policy->update($suspended, $patient));
    }

    public function test_role_less_user_is_denied(): void
    {
        $user = User::factory()->create([
            'role_id' => null,
            'account_status' => AccountStatus::Active,
        ]);

        $this->assertFalse($this->policy->viewAny($user));
        $this->assertFalse($this->policy->create($user));
    }
}
