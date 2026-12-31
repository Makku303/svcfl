<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_belongs_to_visit_and_visit_has_many_orders(): void
    {
        $order = Order::factory()->create(['source' => 'walk_in']);

        $this->assertInstanceOf(Visit::class, $order->visit);
        $this->assertTrue($order->visit->orders->contains($order));
        $this->assertSame($order->ordered_by, $order->orderedBy->id);
        $this->assertSame('walk_in', $order->source);
        $this->assertNotNull($order->created_at);
    }

    public function test_order_with_nonexistent_visit_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        Order::factory()->create(['visit_id' => 999999]);
    }

    public function test_visit_with_orders_cannot_be_deleted(): void
    {
        $visit = Visit::factory()->create();
        Order::factory()->create(['visit_id' => $visit->id]);

        $this->expectException(QueryException::class);

        $visit->delete();
    }

    public function test_duplicate_order_number_is_rejected(): void
    {
        Order::factory()->create(['order_number' => 'ORD-20261214-0001']);

        $this->expectException(QueryException::class);

        Order::factory()->create(['order_number' => 'ORD-20261214-0001']);
    }

    public function test_order_item_with_both_examination_and_package_is_rejected(): void
    {
        $examination = Examination::factory()->create();
        $package = Package::factory()->create();

        $this->expectException(QueryException::class);

        OrderItem::factory()->create([
            'line_type' => 'examination',
            'examination_id' => $examination->id,
            'package_id' => $package->id,
        ]);
    }

    public function test_order_item_with_neither_examination_nor_package_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        OrderItem::factory()->create([
            'line_type' => 'examination',
            'examination_id' => null,
            'package_id' => null,
        ]);
    }

    public function test_order_item_line_type_must_match_selected_catalog_item(): void
    {
        $package = Package::factory()->create();

        $this->expectException(QueryException::class);

        OrderItem::factory()->create([
            'line_type' => 'examination',
            'examination_id' => null,
            'package_id' => $package->id,
        ]);
    }

    public function test_order_item_requires_a_line_total_snapshot(): void
    {
        $item = OrderItem::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('order_items')
            ->where('id', $item->id)
            ->update(['line_total_snapshot' => null]);
    }

    public function test_package_order_item_is_valid(): void
    {
        $item = OrderItem::factory()->forPackage()->create();

        $this->assertSame('package', $item->line_type);
        $this->assertNotNull($item->package);
        $this->assertNull($item->examination);
    }

    public function test_order_item_snapshots_survive_catalog_edits(): void
    {
        $examination = Examination::factory()->create([
            'name' => 'Original CBC',
            'unit_price' => 250.00,
        ]);
        $item = OrderItem::factory()->create([
            'examination_id' => $examination->id,
            'description_snapshot' => 'Original CBC',
            'unit_price_snapshot' => 250.00,
            'line_total_snapshot' => 250.00,
        ]);

        $examination->update(['name' => 'Renamed CBC', 'unit_price' => 999.00]);

        $fresh = $item->fresh();
        $this->assertSame('Original CBC', $fresh->description_snapshot);
        $this->assertSame('250.00', $fresh->unit_price_snapshot);
    }

    public function test_order_and_items_roll_back_together_when_order_creation_fails(): void
    {
        $orderNumber = 'ORD-ROLLBACK-0001';
        $orderId = null;

        try {
            DB::transaction(function () use ($orderNumber, &$orderId): void {
                $order = Order::factory()->create(['order_number' => $orderNumber]);
                $orderId = $order->id;
                OrderItem::factory()->create(['order_id' => $order->id]);

                throw new \RuntimeException('Simulated order creation failure.');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated order creation failure.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('orders', ['order_number' => $orderNumber]);
        $this->assertDatabaseMissing('order_items', ['order_id' => $orderId]);
    }

    public function test_ordered_examination_snapshots_survive_catalog_edits(): void
    {
        $examination = Examination::factory()->create([
            'name' => 'Original Panel',
            'specimen_type' => 'blood',
        ]);
        $ordered = OrderedExamination::factory()->create([
            'examination_id' => $examination->id,
            'description_snapshot' => 'Original Panel',
            'specimen_type_snapshot' => 'blood',
        ]);

        $examination->update(['name' => 'Renamed Panel', 'specimen_type' => 'serum']);

        $fresh = $ordered->fresh();
        $this->assertSame('Original Panel', $fresh->description_snapshot);
        $this->assertSame('blood', $fresh->specimen_type_snapshot);
    }

    public function test_duplicate_work_item_for_same_line_and_examination_is_rejected(): void
    {
        $ordered = OrderedExamination::factory()->create();

        $this->expectException(QueryException::class);

        OrderedExamination::factory()->create([
            'order_id' => $ordered->order_id,
            'order_item_id' => $ordered->order_item_id,
            'examination_id' => $ordered->examination_id,
        ]);
    }

    public function test_order_with_items_cannot_be_deleted(): void
    {
        $order = Order::factory()->create();
        OrderItem::factory()->create(['order_id' => $order->id]);

        $this->expectException(QueryException::class);

        $order->delete();
    }

    public function test_payment_allocates_to_order_items_and_receipt_number_is_unique(): void
    {
        $payment = Payment::factory()->create(['receipt_number' => 'RCPT-0001']);
        $item = OrderItem::factory()->create();
        $allocation = PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $item->id,
            'amount' => 100.00,
        ]);

        $this->assertTrue($payment->fresh()->paymentItems->contains($allocation));
        $this->assertSame($payment->id, $allocation->payment->id);

        $this->expectException(QueryException::class);

        Payment::factory()->create(['receipt_number' => 'RCPT-0001']);
    }

    public function test_duplicate_payment_allocation_is_rejected(): void
    {
        $allocation = PaymentItem::factory()->create();

        $this->expectException(QueryException::class);

        PaymentItem::factory()->create([
            'payment_id' => $allocation->payment_id,
            'order_item_id' => $allocation->order_item_id,
        ]);
    }
}
