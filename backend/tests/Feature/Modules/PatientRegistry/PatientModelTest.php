<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\PatientRegistry\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PatientModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_has_demographic_columns_for_candidate_search(): void
    {
        foreach (['first_name', 'last_name', 'date_of_birth', 'sex', 'contact_phone', 'email', 'address'] as $column) {
            $this->assertTrue(Schema::hasColumn('patients', $column), $column);
        }
    }

    public function test_patient_can_be_found_by_exact_name_and_date_of_birth(): void
    {
        Patient::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
        ]);
        Patient::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1985-01-01',
        ]);

        $candidates = Patient::query()
            ->where('first_name', 'Maria')
            ->where('last_name', 'Santos')
            ->whereDate('date_of_birth', '1990-05-12')
            ->get();

        $this->assertCount(1, $candidates);
        $this->assertSame('Maria', $candidates->first()->first_name);
    }

    public function test_duplicate_name_and_date_of_birth_are_allowed_for_review(): void
    {
        Patient::factory()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-01-01',
            'contact_phone' => '09170000000',
        ]);

        $duplicate = Patient::factory()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-01-01',
            'contact_phone' => '09170000000',
        ]);

        $this->assertDatabaseHas('patients', ['id' => $duplicate->id]);
        $this->assertSame(2, Patient::query()->count());
    }

    public function test_patient_without_date_of_birth_or_sex_can_be_registered(): void
    {
        $patient = Patient::factory()->create([
            'date_of_birth' => null,
            'sex' => null,
        ]);

        $this->assertNull($patient->date_of_birth);
        $this->assertNull($patient->sex);
    }
}
