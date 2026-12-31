<?php

namespace Tests\Feature\Modules\Shared;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Results\Models\Result;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Visits\Models\Visit;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * B2-T3: query performance and integrity safeguards.
 *
 * Verifies the composite (status, timestamp) queue indexes and the
 * database-level backstops added by
 * 2026_12_14_000300_add_query_performance_and_integrity_safeguards:
 * status value domains, status/timestamp/reason consistency,
 * self-reference guards, and quantity/amount guards. Relationship,
 * uniqueness, and service-transition coverage from B2-T1/B2-T2 is not
 * duplicated here.
 *
 * Status columns are enum-cast on the models, so invalid raw values
 * are exercised through DB::table() inserts/updates built from
 * factory-made attributes (the database constraint is the boundary
 * under test, not the cast).
 */
class QueryPerformanceAndIntegritySafeguardsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Raw insert attributes for a factory-made model, with enum-cast
     * and datetime-cast values normalized to their stored forms.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function rawAttributes(Model $model, array $overrides = []): array
    {
        $attributes = array_merge($model->getAttributes(), $overrides);

        foreach ($attributes as $key => $value) {
            if ($value instanceof BackedEnum) {
                $attributes[$key] = $value->value;
            } elseif ($value instanceof DateTimeInterface) {
                $attributes[$key] = $value->format('Y-m-d H:i:s');
            }
        }

        unset($attributes['id']);

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertRaw(string $table, Model $model, array $overrides = []): void
    {
        DB::table($table)->insert($this->rawAttributes($model, $overrides));
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function assertIndexExists(string $table, string $name, array $columns): void
    {
        $indexes = collect(Schema::getIndexes($table))->keyBy('name');

        $this->assertArrayHasKey($name, $indexes, "Missing index {$name} on {$table}.");
        $this->assertSame($columns, $indexes[$name]['columns'], "Index {$name} on {$table} has unexpected columns.");
    }

    public function test_queue_indexes_cover_status_and_timestamp_predicates(): void
    {
        $this->assertIndexExists('visits', 'visits_status_checked_in_at_index', ['status', 'checked_in_at']);
        $this->assertIndexExists('orders', 'orders_status_created_at_index', ['status', 'created_at']);
        $this->assertIndexExists('ordered_examinations', 'ordered_examinations_status_created_at_index', ['status', 'created_at']);
        $this->assertIndexExists('specimens', 'specimens_status_collected_at_index', ['status', 'collected_at']);
        $this->assertIndexExists('specimens', 'specimens_status_received_at_index', ['status', 'received_at']);
        $this->assertIndexExists('results', 'results_status_entered_at_index', ['status', 'entered_at']);
        $this->assertIndexExists('payments', 'payments_status_received_at_index', ['status', 'received_at']);
    }

    public function test_patient_search_indexes_cover_approved_identifiers(): void
    {
        // A1-D01: exact name + DOB candidate search and contact phone.
        $this->assertIndexExists('patients', 'patients_last_name_first_name_date_of_birth_index', ['last_name', 'first_name', 'date_of_birth']);
        $this->assertIndexExists('patients', 'patients_contact_phone_index', ['contact_phone']);
    }

    public function test_operational_identifiers_are_searchable(): void
    {
        $visit = Visit::factory()->create(['visit_number' => '20261214-9001']);
        $order = Order::factory()->create(['order_number' => 'ORD-20261214-9001']);
        $specimen = Specimen::factory()->create([
            'accession_number' => 'ACC-20261214-9001',
            'barcode_identifier' => 'BC-20261214-9001',
        ]);
        $payment = Payment::factory()->create(['receipt_number' => 'RCPT-20261214-9001']);
        $examination = Examination::factory()->create(['code' => 'EXAM-9001']);
        $package = Package::factory()->create(['code' => 'PKG-9001']);

        $this->assertSame($visit->id, Visit::query()->where('visit_number', '20261214-9001')->value('id'));
        $this->assertSame($order->id, Order::query()->where('order_number', 'ORD-20261214-9001')->value('id'));
        $this->assertSame($specimen->id, Specimen::query()->where('accession_number', 'ACC-20261214-9001')->value('id'));
        $this->assertSame($specimen->id, Specimen::query()->where('barcode_identifier', 'BC-20261214-9001')->value('id'));
        $this->assertSame($payment->id, Payment::query()->where('receipt_number', 'RCPT-20261214-9001')->value('id'));
        $this->assertSame($examination->id, Examination::query()->where('code', 'EXAM-9001')->value('id'));
        $this->assertSame($package->id, Package::query()->where('code', 'PKG-9001')->value('id'));
    }

    public function test_invalid_status_values_are_rejected_on_insert(): void
    {
        $cases = [
            ['visits', Visit::factory()->make()],
            ['orders', Order::factory()->make()],
            ['ordered_examinations', OrderedExamination::factory()->make()],
            ['payments', Payment::factory()->make()],
            ['specimens', Specimen::factory()->make()],
            ['results', Result::factory()->make()],
        ];

        foreach ($cases as [$table, $model]) {
            try {
                $this->insertRaw($table, $model, ['status' => 'bogus_status']);
                $this->fail("Expected QueryException for bogus status on {$table}.");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_invalid_status_value_is_rejected_on_update(): void
    {
        $visit = Visit::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('visits')->where('id', $visit->id)->update(['status' => 'bogus_status']);
    }

    public function test_cancelled_visit_without_stamp_and_reason_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('visits', Visit::factory()->make(), [
            'status' => 'cancelled',
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ]);
    }

    public function test_cancelled_visit_with_blank_reason_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('visits', Visit::factory()->make(), [
            'status' => 'cancelled',
            'cancelled_at' => now()->format('Y-m-d H:i:s'),
            'cancellation_reason' => '   ',
        ]);
    }

    public function test_cancelled_order_without_stamp_and_reason_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('orders', Order::factory()->make(), [
            'status' => 'cancelled',
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ]);
    }

    public function test_cancelled_work_item_without_stamp_and_reason_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('ordered_examinations', OrderedExamination::factory()->make(), [
            'status' => 'cancelled',
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ]);
    }

    public function test_flipping_a_visit_to_cancelled_without_stamps_is_rejected_on_update(): void
    {
        $visit = Visit::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('visits')->where('id', $visit->id)->update(['status' => 'cancelled']);
    }

    public function test_cancelled_visit_with_stamp_and_reason_is_accepted(): void
    {
        $visit = Visit::factory()->create([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => 'Patient left before being seen',
        ]);

        $this->assertDatabaseHas('visits', [
            'id' => $visit->id,
            'cancellation_reason' => 'Patient left before being seen',
        ]);
    }

    public function test_recollection_required_specimen_without_stamps_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('specimens', Specimen::factory()->make(), [
            'status' => 'recollection_required',
            'recollection_required_at' => null,
            'rejection_reason_code' => null,
            'rejection_reason_detail' => null,
        ]);
    }

    public function test_needs_review_result_without_reviewed_at_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('results', Result::factory()->make(), [
            'status' => 'needs_review',
            'reviewed_at' => null,
        ]);
    }

    public function test_authorized_result_without_authorizer_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('results', Result::factory()->make(), [
            'status' => 'authorized',
            'authorized_by' => null,
            'authorized_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_authorized_result_without_authorized_at_is_rejected(): void
    {
        $authorizer = User::factory()->create();

        $this->expectException(QueryException::class);

        $this->insertRaw('results', Result::factory()->make(), [
            'status' => 'authorized',
            'authorized_by' => $authorizer->id,
            'authorized_at' => null,
        ]);
    }

    public function test_amended_result_without_amended_at_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertRaw('results', Result::factory()->make(), [
            'status' => 'amended',
            'amended_at' => null,
        ]);
    }

    public function test_authorized_result_with_authorizer_and_timestamp_is_accepted(): void
    {
        $authorizer = User::factory()->create();
        $result = Result::factory()->create([
            'status' => 'authorized',
            'authorized_by' => $authorizer->id,
            'authorized_at' => now(),
        ]);

        $this->assertDatabaseHas('results', [
            'id' => $result->id,
            'authorized_by' => $authorizer->id,
        ]);
    }

    public function test_specimen_cannot_replace_itself(): void
    {
        $specimen = Specimen::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('specimens')->where('id', $specimen->id)
            ->update(['replaces_specimen_id' => $specimen->id]);
    }

    public function test_payment_cannot_reverse_itself(): void
    {
        $payment = Payment::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('payments')->where('id', $payment->id)
            ->update(['reverses_payment_id' => $payment->id]);
    }

    public function test_zero_quantity_order_item_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        OrderItem::factory()->create(['quantity' => 0]);
    }

    public function test_zero_quantity_package_item_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        PackageItem::factory()->create(['quantity' => 0]);
    }

    public function test_zero_amount_payment_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        Payment::factory()->create(['amount' => 0]);
    }

    public function test_negative_amount_payment_is_accepted_for_reversals(): void
    {
        $payment = Payment::factory()->create(['amount' => -100.00]);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'amount' => '-100.00',
        ]);
    }

    public function test_patient_search_by_exact_name_and_date_of_birth_still_works(): void
    {
        Patient::factory()->create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'date_of_birth' => '1995-03-04',
        ]);

        $candidates = Patient::query()
            ->where('last_name', 'Reyes')
            ->where('first_name', 'Ana')
            ->whereDate('date_of_birth', '1995-03-04')
            ->get();

        $this->assertCount(1, $candidates);
    }
}
