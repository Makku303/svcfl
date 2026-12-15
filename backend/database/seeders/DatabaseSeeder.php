<?php

namespace Database\Seeders;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Demo sign-ins for local/manual testing (all passwords are
     * hashed on save by the User model cast):
     * - test@example.com / password — administrator (account
     *   administration only; no clinical permissions by design).
     * - frontdesk@example.com / password — registration_staff
     *   (patient search/registration and visit check-in).
     *
     * Also seeds one sample patient so the check-in flow can be
     * exercised immediately: Maria Santos, DOB 1990-05-12
     * (searchable by patient ID, visit number after check-in, or
     * exact name + DOB). All records use updateOrCreate, so
     * re-running the seeder is safe and idempotent.
     */
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        $administratorRole = Role::query()
            ->where('name', RoleName::Administrator->value)
            ->firstOrFail();

        User::query()->updateOrCreate(
            ['email' => 'test@example.com'],
            [
                'name' => 'Test User',
                'password' => 'password',
                'role_id' => $administratorRole->id,
                'account_status' => AccountStatus::Active,
                'activated_at' => now(),
            ],
        );

        $registrationStaffRole = Role::query()
            ->where('name', RoleName::RegistrationStaff->value)
            ->firstOrFail();

        User::query()->updateOrCreate(
            ['email' => 'frontdesk@example.com'],
            [
                'name' => 'Front Desk Staff',
                'password' => 'password',
                'role_id' => $registrationStaffRole->id,
                'account_status' => AccountStatus::Active,
                'activated_at' => now(),
            ],
        );

        // Match on name + email (plain strings): date_of_birth is
        // date-cast, so a string match would miss on re-runs and
        // duplicate the sample patient.
        Patient::query()->updateOrCreate(
            [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
            ],
            [
                'date_of_birth' => '1990-05-12',
                'sex' => 'Female',
                'contact_phone' => '09171234567',
                'address' => '123 Rizal St, Manila',
            ],
        );
    }
}
