<?php

namespace Tests\Feature\Modules\Visits;

use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisitModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_visit_belongs_to_patient_and_patient_has_many_visits(): void
    {
        $visit = Visit::factory()->create();

        $this->assertInstanceOf(Patient::class, $visit->patient);
        $this->assertTrue($visit->patient->visits->contains($visit));
        $this->assertNotNull($visit->registeredBy);
    }

    public function test_visit_with_nonexistent_patient_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        Visit::factory()->create(['patient_id' => 999999]);
    }

    public function test_patient_with_visits_cannot_be_deleted(): void
    {
        $patient = Patient::factory()->create();
        Visit::factory()->create(['patient_id' => $patient->id]);

        $this->expectException(QueryException::class);

        $patient->delete();
    }

    public function test_duplicate_visit_number_is_rejected(): void
    {
        Visit::factory()->create(['visit_number' => '20261214-0001']);

        $this->expectException(QueryException::class);

        Visit::factory()->create(['visit_number' => '20261214-0001']);
    }
}
