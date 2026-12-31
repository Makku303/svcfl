<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationPriceRecord;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackagePriceRecord;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderOverlapDecision;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PlaceOrderTest extends TestCase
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

    public function test_places_examination_and_package_lines_with_effective_price_snapshots(): void
    {
        $actor = $this->makeUser('registration_staff');
        $otherActor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $otherActor->id]);
        $examination = Examination::factory()->create([
            'name' => 'Current examination name',
            'unit_price' => '999.00',
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '123.45',
            'effective_from' => now()->subDay(),
            'recorded_by' => $actor->id,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '456.78',
            'effective_from' => now()->addDay(),
            'recorded_by' => $actor->id,
        ]);

        $package = Package::factory()->create([
            'name' => 'Current package name',
            'unit_price' => '888.00',
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'examination_id' => $examination->id,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '250.50',
            'effective_from' => now()->subDay(),
            'recorded_by' => $actor->id,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '350.50',
            'effective_from' => now()->addDay(),
            'recorded_by' => $actor->id,
        ]);

        $payload = [
            'visit_id' => $visit->id,
            'ordered_by' => $otherActor->id,
            'idempotency_key' => 'place-order-mixed-effective-snapshots',
            'items' => [
                [
                    'line_type' => 'examination',
                    'examination_id' => $examination->id,
                    'quantity' => 2,
                ],
                [
                    'line_type' => 'package',
                    'package_id' => $package->id,
                    'quantity' => 3,
                ],
            ],
            'overlap_decisions' => [[
                'examination_id' => $examination->id,
                'package_id' => $package->id,
                'decision' => 'deduplicate',
                'reason' => 'The standalone and package selections share one examination work item.',
            ]],
        ];
        $response = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $payload)->assertCreated();

        $order = Order::query()->with('orderItems')->findOrFail($response->json('order.id'));
        $this->assertSame($visit->id, $order->visit_id);
        $this->assertSame($actor->id, $order->ordered_by);
        $this->assertSame('walk_in', $order->source);
        $this->assertNotEmpty($order->order_number);
        $this->assertNotNull($order->created_at);
        $this->assertSame(AuditAction::OrderPlaced, AuditEvent::query()
            ->where('entity_type', Order::class)
            ->where('entity_id', $order->id)
            ->firstOrFail()
            ->action);

        $this->assertCount(2, $order->orderItems);
        $this->assertSame('examination', $order->orderItems[0]->line_type);
        $this->assertSame($examination->id, $order->orderItems[0]->examination_id);
        $this->assertNull($order->orderItems[0]->package_id);
        $this->assertSame('Current examination name', $order->orderItems[0]->description_snapshot);
        $this->assertSame('123.45', (string) $order->orderItems[0]->unit_price_snapshot);
        $this->assertSame(2, $order->orderItems[0]->quantity);
        $this->assertSame('246.90', (string) $order->orderItems[0]->line_total_snapshot);

        $this->assertSame('package', $order->orderItems[1]->line_type);
        $this->assertSame($package->id, $order->orderItems[1]->package_id);
        $this->assertNull($order->orderItems[1]->examination_id);
        $this->assertSame('Current package name', $order->orderItems[1]->description_snapshot);
        $this->assertSame('250.50', (string) $order->orderItems[1]->unit_price_snapshot);
        $this->assertSame('751.50', (string) $order->orderItems[1]->line_total_snapshot);

        $examination->update(['name' => 'Renamed examination', 'unit_price' => '999.99', 'is_active' => false]);
        $package->update(['name' => 'Renamed package', 'unit_price' => '777.77', 'is_active' => false]);
        ExaminationPriceRecord::query()
            ->where('examination_id', $examination->id)
            ->where('unit_price', '123.45')
            ->firstOrFail()
            ->update(['unit_price' => '999.99']);
        PackagePriceRecord::query()
            ->where('package_id', $package->id)
            ->where('unit_price', '250.50')
            ->firstOrFail()
            ->update(['unit_price' => '777.77']);

        $countsBeforeReplay = [
            Order::query()->count(),
            OrderItem::query()->count(),
            OrderedExamination::query()->count(),
            OrderOverlapDecision::query()->count(),
            AuditEvent::query()->count(),
        ];
        $replay = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $payload)->assertCreated();

        $this->assertSame($response->json('order'), $replay->json('order'));
        $this->assertSame($countsBeforeReplay, [
            Order::query()->count(),
            OrderItem::query()->count(),
            OrderedExamination::query()->count(),
            OrderOverlapDecision::query()->count(),
            AuditEvent::query()->count(),
        ]);
        $this->assertSame('Current examination name', $order->orderItems[0]->fresh()->description_snapshot);
        $this->assertSame('123.45', (string) $order->orderItems[0]->fresh()->unit_price_snapshot);
        $this->assertSame('Current package name', $order->orderItems[1]->fresh()->description_snapshot);
        $this->assertSame('250.50', (string) $order->orderItems[1]->fresh()->unit_price_snapshot);
    }

    public function test_rejects_inactive_or_not_yet_effective_catalog_entries_without_creating_an_order(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $inactive = Examination::factory()->create(['is_active' => false]);
        $futurePriced = Examination::factory()->create();
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $futurePriced->id,
            'effective_from' => now()->addDay(),
            'recorded_by' => $actor->id,
        ]);

        foreach ([$inactive, $futurePriced] as $entry) {
            $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
                'visit_id' => $visit->id,
                'idempotency_key' => 'place-order-inactive-catalog-'.$entry->id,
                'items' => [[
                    'line_type' => 'examination',
                    'examination_id' => $entry->id,
                    'quantity' => 1,
                ]],
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('items.0.examination_id');
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_rejects_invalid_line_shapes_and_missing_catalog_entries(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);

        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-invalid-line-shape',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => 999999,
                'package_id' => 999999,
                'quantity' => 1,
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.examination_id', 'items.0.package_id']);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_records_an_explicit_order_source(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();

        $response = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-referral-source',
            'source' => 'referral',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 1,
            ]],
        ])->assertCreated();

        $this->assertSame('referral', $response->json('order.source'));
    }

    public function test_conflicting_idempotency_key_reuse_does_not_create_records(): void
    {
        $actor = $this->makeUser('registration_staff');
        $otherActor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();
        $payload = [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-conflict-same-key',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $payload)->assertCreated();
        $countsAfterPlacement = [
            Order::query()->count(),
            OrderItem::query()->count(),
            OrderedExamination::query()->count(),
            OrderOverlapDecision::query()->count(),
            AuditEvent::query()->count(),
        ];

        $changedPayload = $payload;
        $changedPayload['items'][0]['quantity'] = 2;
        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $changedPayload)
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This idempotency key was already used for a different order submission. Use a new idempotency key for a new order.',
            );

        $this->actingAs($otherActor, 'sanctum')->postJson('/api/v1/orders', $payload)
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This idempotency key was already used for a different order submission. Use a new idempotency key for a new order.',
            );

        $this->assertSame($countsAfterPlacement, [
            Order::query()->count(),
            OrderItem::query()->count(),
            OrderedExamination::query()->count(),
            OrderOverlapDecision::query()->count(),
            AuditEvent::query()->count(),
        ]);
    }

    public function test_distinct_idempotency_key_accepts_a_distinct_valid_submission(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();
        $payload = [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-distinct-key-first',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 1,
            ]],
        ];

        $first = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $payload)->assertCreated();
        $payload['idempotency_key'] = 'place-order-distinct-key-second';
        $second = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', $payload)->assertCreated();

        $this->assertNotSame($first->json('order.id'), $second->json('order.id'));
        $this->assertSame(2, Order::query()->count());
        $this->assertSame(2, OrderItem::query()->count());
        $this->assertSame(2, OrderedExamination::query()->count());
        $this->assertSame(0, OrderOverlapDecision::query()->count());
        $this->assertSame(2, AuditEvent::query()->count());
    }

    public function test_requires_place_orders_permission(): void
    {
        $cashier = $this->makeUser('cashier');
        $visit = Visit::factory()->create();
        $examination = Examination::factory()->create();

        $this->actingAs($cashier, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-unauthorized-cashier',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 1,
            ]],
        ])->assertForbidden();

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_order_and_lines_roll_back_when_audit_recording_fails(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();

        $realAuditRecorder = $this->app->make(RecordAuditEventService::class);
        $auditCalls = 0;
        $auditRecorder = Mockery::mock(RecordAuditEventService::class);
        $auditRecorder->shouldReceive('record')
            ->twice()
            ->andReturnUsing(function (...$arguments) use (&$auditCalls, $realAuditRecorder) {
                $auditCalls++;

                if ($auditCalls === 1) {
                    throw new \RuntimeException('Audit storage unavailable.');
                }

                return $realAuditRecorder->record(...$arguments);
            });
        $this->app->instance(RecordAuditEventService::class, $auditRecorder);

        try {
            $this->withoutExceptionHandling();
            $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
                'visit_id' => $visit->id,
                'idempotency_key' => 'place-order-audit-failure-retry',
                'items' => [[
                    'line_type' => 'examination',
                    'examination_id' => $examination->id,
                    'quantity' => 1,
                ]],
            ]);
            $this->fail('Expected the audit failure to surface.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable.', $exception->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame(0, OrderedExamination::query()->count());
        $this->assertSame(0, OrderOverlapDecision::query()->count());
        $this->assertSame(0, AuditEvent::query()->count());

        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-audit-failure-retry',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 1,
            ]],
        ])->assertCreated();

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
        $this->assertSame(1, OrderedExamination::query()->count());
        $this->assertSame(0, OrderOverlapDecision::query()->count());
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_rejects_a_line_total_above_decimal_12_2_range(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create(['unit_price' => '6000000000.00']);

        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-overflow-quantity',
            'items' => [[
                'line_type' => 'examination',
                'examination_id' => $examination->id,
                'quantity' => 2,
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.quantity');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_package_order_resolves_component_work_items_with_package_version_provenance(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create([
            'name' => 'CBC',
            'specimen_type' => 'blood',
        ]);
        $package = Package::factory()->create(['name' => 'Executive panel']);
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDay(),
            'created_by' => $actor->id,
        ]);
        $packageItem = PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $response = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-package-provenance',
            'items' => [[
                'line_type' => 'package',
                'package_id' => $package->id,
                'quantity' => 1,
            ]],
        ])->assertCreated();

        $workItem = OrderedExamination::query()
            ->where('order_id', $response->json('order.id'))
            ->firstOrFail();

        $this->assertSame($examination->id, $workItem->examination_id);
        $this->assertSame($package->id, $workItem->package_id);
        $this->assertSame($version->id, $workItem->package_version_id);
        $this->assertSame($packageItem->id, $workItem->package_item_id);
        $this->assertSame('CBC', $workItem->description_snapshot);
        $this->assertSame('blood', $workItem->specimen_type_snapshot);
        $this->assertSame($version->id, $response->json('order.work_items.0.package_version_id'));
    }

    public function test_overlap_requires_a_recorded_staff_decision_and_reason(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();
        $package = Package::factory()->create();
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDay(),
            'created_by' => $actor->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-overlap-needs-decision',
            'items' => [
                [
                    'line_type' => 'examination',
                    'examination_id' => $examination->id,
                    'quantity' => 1,
                ],
                [
                    'line_type' => 'package',
                    'package_id' => $package->id,
                    'quantity' => 1,
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('overlap_decisions');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderedExamination::query()->count());
    }

    public function test_overlap_deduplicates_package_work_by_default_only_after_staff_confirmation(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();
        $package = Package::factory()->create();
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDay(),
            'created_by' => $actor->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $response = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-overlap-deduplicate',
            'items' => [
                [
                    'line_type' => 'examination',
                    'examination_id' => $examination->id,
                    'quantity' => 1,
                ],
                [
                    'line_type' => 'package',
                    'package_id' => $package->id,
                    'quantity' => 1,
                ],
            ],
            'overlap_decisions' => [[
                'examination_id' => $examination->id,
                'package_id' => $package->id,
                'decision' => 'deduplicate',
                'reason' => 'One examination work item is required for this combined order.',
            ]],
        ])->assertCreated();

        $order = Order::query()->findOrFail($response->json('order.id'));
        $this->assertCount(1, $order->orderedExaminations);
        $this->assertSame($examination->id, $order->orderedExaminations->first()->examination_id);
        $this->assertNull($order->orderedExaminations->first()->package_id);

        $decision = OrderOverlapDecision::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('deduplicate', $decision->decision);
        $this->assertSame($actor->id, $decision->decided_by);
        $this->assertSame($version->id, $decision->package_version_id);

        $this->assertSame(AuditAction::OrderOverlapDecisionRecorded, AuditEvent::query()
            ->where('entity_type', OrderOverlapDecision::class)
            ->where('entity_id', $decision->id)
            ->firstOrFail()
            ->action);
    }

    public function test_overlap_keep_separate_creates_provenance_for_both_selections(): void
    {
        $actor = $this->makeUser('registration_staff');
        $visit = Visit::factory()->create(['registered_by' => $actor->id]);
        $examination = Examination::factory()->create();
        $package = Package::factory()->create();
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDay(),
            'created_by' => $actor->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $response = $this->actingAs($actor, 'web')->postJson('/api/v1/orders', [
            'visit_id' => $visit->id,
            'idempotency_key' => 'place-order-overlap-keep-separate',
            'items' => [
                [
                    'line_type' => 'examination',
                    'examination_id' => $examination->id,
                    'quantity' => 1,
                ],
                [
                    'line_type' => 'package',
                    'package_id' => $package->id,
                    'quantity' => 1,
                ],
            ],
            'overlap_decisions' => [[
                'examination_id' => $examination->id,
                'package_id' => $package->id,
                'decision' => 'keep_separate',
                'reason' => 'Staff confirmed separate laboratory work for this order.',
            ]],
        ])->assertCreated();

        $workItems = OrderedExamination::query()
            ->where('order_id', $response->json('order.id'))
            ->get();

        $this->assertCount(2, $workItems);
        $this->assertTrue($workItems->contains(fn (OrderedExamination $item): bool => $item->package_id === null));
        $this->assertTrue($workItems->contains(fn (OrderedExamination $item): bool => $item->package_id === $package->id && $item->package_version_id === $version->id));
    }
}
