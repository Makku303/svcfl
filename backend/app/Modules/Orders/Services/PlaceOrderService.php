<?php

namespace App\Modules\Orders\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\OrderIdempotencyKeyConflictException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderOverlapDecision;
use App\Modules\Visits\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlaceOrderService
{
    private const MAX_DECIMAL_CENTS = 999999999999;

    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * @param  array{visit_id: int|string, idempotency_key: string, source?: string, items: array<int, array{line_type: string, examination_id?: int|string, package_id?: int|string, quantity: int|string}>, overlap_decisions?: array<int, array{examination_id: int|string, package_id: int|string, decision: string, reason: string}>}  $attributes
     */
    public function place(User $actor, array $attributes): Order
    {
        if (! $actor->hasPermissionTo(PermissionName::PlaceOrders)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! isset($attributes['idempotency_key']) || trim((string) $attributes['idempotency_key']) === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The idempotency key field is required.'],
            ]);
        }

        $idempotencyKey = trim((string) $attributes['idempotency_key']);
        $payloadHash = $this->payloadHash($attributes);

        $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            return $this->replayOrConflict($existing, $actor, $payloadHash);
        }

        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                return DB::transaction(function () use ($actor, $attributes, $idempotencyKey, $payloadHash): Order {
                    $raced = Order::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($raced !== null) {
                        return $this->replayOrConflict($raced, $actor, $payloadHash);
                    }

                    $placedAt = now();
                    $visit = Visit::query()->find($attributes['visit_id']);

                    if ($visit === null) {
                        throw ValidationException::withMessages([
                            'visit_id' => ['The selected visit no longer exists.'],
                        ]);
                    }

                    $lines = [];
                    $workItems = [];
                    $standaloneSelections = [];
                    $packageSelections = [];

                    foreach ($attributes['items'] as $index => $item) {
                        $catalogEntry = $item['line_type'] === 'examination'
                            ? Examination::query()->find($item['examination_id'])
                            : Package::query()->find($item['package_id']);

                        if ($catalogEntry === null) {
                            $key = $item['line_type'] === 'examination'
                                ? "items.{$index}.examination_id"
                                : "items.{$index}.package_id";

                            throw ValidationException::withMessages([
                                $key => ['The selected catalog entry no longer exists.'],
                            ]);
                        }

                        if (! $catalogEntry->isOrderableAt($placedAt)) {
                            $key = $item['line_type'] === 'examination'
                                ? "items.{$index}.examination_id"
                                : "items.{$index}.package_id";

                            throw ValidationException::withMessages([
                                $key => ['This catalog entry is not orderable at this time.'],
                            ]);
                        }

                        $unitPriceCents = $this->priceToCents($catalogEntry->priceAt($placedAt), $index);
                        $quantity = (int) $item['quantity'];

                        if ($unitPriceCents > 0 && $quantity > intdiv(self::MAX_DECIMAL_CENTS, $unitPriceCents)) {
                            throw ValidationException::withMessages([
                                "items.{$index}.quantity" => ['The line total exceeds the supported monetary range.'],
                            ]);
                        }

                        $lines[] = [
                            'index' => $index,
                            'line_type' => $item['line_type'],
                            'examination_id' => $item['line_type'] === 'examination' ? $catalogEntry->id : null,
                            'package_id' => $item['line_type'] === 'package' ? $catalogEntry->id : null,
                            'description_snapshot' => $catalogEntry->name,
                            'unit_price_snapshot' => $this->formatCents($unitPriceCents),
                            'quantity' => $quantity,
                            'line_total_snapshot' => $this->formatCents($unitPriceCents * $quantity),
                        ];

                        if ($item['line_type'] === 'examination') {
                            /** @var Examination $catalogEntry */
                            $standaloneSelections[$catalogEntry->id][] = $index;
                            $workItems[] = [
                                'line_index' => $index,
                                'examination_id' => $catalogEntry->id,
                                'package_id' => null,
                                'package_version_id' => null,
                                'package_item_id' => null,
                                'description_snapshot' => $catalogEntry->name,
                                'specimen_type_snapshot' => $catalogEntry->specimen_type,
                            ];

                            continue;
                        }

                        /** @var Package $catalogEntry */
                        $version = $catalogEntry->versions()->exists()
                            ? $catalogEntry->currentVersionAt($placedAt)
                            : null;

                        $components = $version !== null
                            ? $version->packageItems()->with('examination')->get()
                            : $catalogEntry->packageItems()
                                ->whereNull('package_version_id')
                                ->with('examination')
                                ->get();

                        $packageSelections[$catalogEntry->id][$index] = [
                            'package' => $catalogEntry,
                            'version' => $version,
                            'components' => $components,
                        ];

                        foreach ($components as $component) {
                            /** @var PackageItem $component */
                            $examination = $component->examination;

                            if (! $examination->isOrderableAt($placedAt)) {
                                throw ValidationException::withMessages([
                                    "items.{$index}.package_id" => ['A component examination in this package is not orderable at this time.'],
                                ]);
                            }

                            $workItems[] = [
                                'line_index' => $index,
                                'examination_id' => $examination->id,
                                'package_id' => $catalogEntry->id,
                                'package_version_id' => $version?->id,
                                'package_item_id' => $component->id,
                                'description_snapshot' => $examination->name,
                                'specimen_type_snapshot' => $examination->specimen_type,
                            ];
                        }
                    }

                    $overlapRecords = $this->resolveOverlapDecisions(
                        $standaloneSelections,
                        $packageSelections,
                        $attributes['overlap_decisions'] ?? [],
                    );

                    if ($overlapRecords['overlaps'] !== []) {
                        $workItems = array_values(array_filter(
                            $workItems,
                            fn (array $workItem): bool => ! $this->isOverriddenPackageWorkItem(
                                $workItem,
                                $overlapRecords['deduplicate'],
                            ),
                        ));
                    }

                    $order = Order::query()->create([
                        'visit_id' => $visit->id,
                        'order_number' => 'ORD-'.$placedAt->format('Ymd').'-'.Str::ulid(),
                        'idempotency_key' => $idempotencyKey,
                        'idempotency_payload_hash' => $payloadHash,
                        'ordered_by' => $actor->id,
                        'source' => $attributes['source'] ?? 'walk_in',
                        'status' => OrderStatus::Placed,
                        'created_at' => $placedAt,
                        'updated_at' => $placedAt,
                    ]);

                    foreach ($lines as $line) {
                        unset($line['index']);
                        $order->orderItems()->create($line);
                    }

                    $createdLines = $order->orderItems()->get()->values();

                    foreach ($overlapRecords['overlaps'] as &$overlap) {
                        $overlap['standalone_order_item_id'] = $createdLines
                            ->get($overlap['standalone_line_index'])
                            ?->id;
                        $overlap['package_order_item_id'] = $createdLines
                            ->get($overlap['package_line_index'])
                            ?->id;
                    }
                    unset($overlap);

                    foreach ($workItems as $workItem) {
                        $line = $createdLines->get($workItem['line_index']);

                        if ($line === null) {
                            continue;
                        }

                        OrderedExamination::query()->create([
                            'order_id' => $order->id,
                            'order_item_id' => $line->id,
                            'examination_id' => $workItem['examination_id'],
                            'package_id' => $workItem['package_id'],
                            'package_version_id' => $workItem['package_version_id'],
                            'package_item_id' => $workItem['package_item_id'],
                            'description_snapshot' => $workItem['description_snapshot'],
                            'specimen_type_snapshot' => $workItem['specimen_type_snapshot'],
                            'status' => 'pending',
                        ]);
                    }

                    foreach ($overlapRecords['overlaps'] as $overlap) {
                        $decision = OrderOverlapDecision::query()->create([
                            'order_id' => $order->id,
                            'standalone_order_item_id' => $overlap['standalone_order_item_id'],
                            'package_order_item_id' => $overlap['package_order_item_id'],
                            'examination_id' => $overlap['examination_id'],
                            'package_id' => $overlap['package_id'],
                            'package_version_id' => $overlap['package_version_id'],
                            'decision' => $overlap['decision'],
                            'reason' => $overlap['reason'],
                            'decided_by' => $actor->id,
                            'decided_at' => $placedAt,
                        ]);

                        $this->auditRecorder->record($actor, AuditAction::OrderOverlapDecisionRecorded, $decision, [
                            'order_id' => $order->id,
                            'examination_id' => $decision->examination_id,
                            'package_id' => $decision->package_id,
                            'package_version_id' => $decision->package_version_id,
                            'decision' => $decision->decision,
                            'reason' => $decision->reason,
                        ]);
                    }

                    $this->auditRecorder->record($actor, AuditAction::OrderPlaced, $order, [
                        'order_number' => $order->order_number,
                        'visit_id' => $visit->id,
                        'source' => $order->source,
                        'item_count' => count($lines),
                        'work_item_count' => count($workItems),
                        'overlap_decision_count' => count($overlapRecords['overlaps']),
                    ]);

                    return $order;
                });
            } catch (QueryException $exception) {
                $raced = Order::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($raced !== null) {
                    return $this->replayOrConflict($raced, $actor, $payloadHash);
                }

                if ($attempts >= 5 || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function payloadHash(array $attributes): string
    {
        $payload = [
            'visit_id' => (int) $attributes['visit_id'],
            'source' => (string) ($attributes['source'] ?? 'walk_in'),
            'items' => array_map(static fn (array $item): array => [
                'line_type' => (string) $item['line_type'],
                'examination_id' => isset($item['examination_id']) ? (int) $item['examination_id'] : null,
                'package_id' => isset($item['package_id']) ? (int) $item['package_id'] : null,
                'quantity' => (int) $item['quantity'],
            ], $attributes['items']),
            'overlap_decisions' => array_map(static fn (array $decision): array => [
                'examination_id' => (int) $decision['examination_id'],
                'package_id' => (int) $decision['package_id'],
                'decision' => (string) $decision['decision'],
                'reason' => trim((string) $decision['reason']),
            ], $attributes['overlap_decisions'] ?? []),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function replayOrConflict(Order $order, User $actor, string $payloadHash): Order
    {
        if ((int) $order->ordered_by === (int) $actor->id
            && hash_equals((string) $order->idempotency_payload_hash, $payloadHash)) {
            return $order;
        }

        throw new OrderIdempotencyKeyConflictException;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return $exception->getCode() === '23000'
            || str_contains($exception->getMessage(), 'UNIQUE constraint failed')
            || str_contains($exception->getMessage(), 'Duplicate entry');
    }

    private function priceToCents(string $price, int $lineIndex): int
    {
        if (! preg_match('/\A(\d{1,10})(?:\.(\d{1,2}))?\z/D', $price, $matches)) {
            throw ValidationException::withMessages([
                "items.{$lineIndex}" => ['The catalog price cannot be represented as a supported monetary amount.'],
            ]);
        }

        $fraction = str_pad($matches[2] ?? '', 2, '0');
        $cents = ((int) $matches[1] * 100) + (int) $fraction;

        if ($cents > self::MAX_DECIMAL_CENTS) {
            throw ValidationException::withMessages([
                "items.{$lineIndex}" => ['The catalog price exceeds the supported monetary range.'],
            ]);
        }

        return $cents;
    }

    private function formatCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<int, array<int>>  $standaloneSelections
     * @param  array<int, array<int, array{package: Package, version: ?PackageVersion, components: Collection<int, PackageItem>}>>  $packageSelections
     * @param  array<int, array{examination_id: int|string, decision: string, reason: string}>  $submittedDecisions
     * @return array{overlaps: array<int, array<string, mixed>>, deduplicate: array<string, bool>}
     */
    private function resolveOverlapDecisions(
        array $standaloneSelections,
        array $packageSelections,
        array $submittedDecisions,
    ): array {
        $overlaps = [];
        $deduplicate = [];
        $decisionByExamination = [];
        $handledDecisions = [];

        foreach ($submittedDecisions as $index => $decision) {
            $examinationId = (int) ($decision['examination_id'] ?? 0);
            $decisionByExamination[$examinationId][] = $decision;
        }

        foreach ($standaloneSelections as $examinationId => $standaloneLineIndexes) {
            foreach ($packageSelections as $packageId => $packageLines) {
                foreach ($packageLines as $packageLineIndex => $selection) {
                    /** @var Collection<int, PackageItem> $components */
                    $components = $selection['components'];
                    $component = $components->first(
                        fn (PackageItem $item): bool => $item->examination_id === $examinationId,
                    );

                    if ($component === null) {
                        continue;
                    }

                    $decisionSet = $decisionByExamination[$examinationId] ?? [];
                    $matchingDecision = null;

                    foreach ($decisionSet as $submitted) {
                        if (($submitted['package_id'] ?? null) === null
                            || (int) $submitted['package_id'] === $packageId) {
                            $matchingDecision = $submitted;
                            break;
                        }
                    }

                    if ($matchingDecision === null) {
                        throw ValidationException::withMessages([
                            'overlap_decisions' => ['An overlap was found for examination '.$examinationId.' and package '.$packageId.'. A staff decision and reason are required.'],
                        ]);
                    }

                    $decision = (string) ($matchingDecision['decision'] ?? '');
                    $reason = trim((string) ($matchingDecision['reason'] ?? ''));

                    if (! in_array($decision, ['deduplicate', 'keep_separate'], true)) {
                        throw ValidationException::withMessages([
                            'overlap_decisions' => ['The overlap decision must be either deduplicate or keep_separate.'],
                        ]);
                    }

                    if ($reason === '') {
                        throw ValidationException::withMessages([
                            'overlap_decisions' => ['A reason is required for every recorded overlap decision.'],
                        ]);
                    }

                    $standaloneLineIndex = $standaloneLineIndexes[0];
                    $overlaps[] = [
                        'examination_id' => $examinationId,
                        'package_id' => $packageId,
                        'package_version_id' => $selection['version']?->id,
                        'standalone_order_item_id' => null,
                        'package_order_item_id' => null,
                        'standalone_line_index' => $standaloneLineIndex,
                        'package_line_index' => $packageLineIndex,
                        'decision' => $decision,
                        'reason' => $reason,
                    ];

                    if ($decision === 'deduplicate') {
                        $deduplicate[$packageId.':'.$examinationId] = true;
                    }

                    $handledDecisions[$examinationId.':'.$packageId] = true;
                }
            }
        }

        foreach ($submittedDecisions as $submitted) {
            $examinationId = (int) ($submitted['examination_id'] ?? 0);
            $packageId = (int) ($submitted['package_id'] ?? 0);

            if (! isset($handledDecisions[$examinationId.':'.$packageId])) {
                throw ValidationException::withMessages([
                    'overlap_decisions' => ['A submitted overlap decision does not match an examination/package overlap in this order.'],
                ]);
            }
        }

        return [
            'overlaps' => $overlaps,
            'deduplicate' => $deduplicate,
        ];
    }

    /**
     * @param  array<string, mixed>  $workItem
     * @param  array<string, bool>  $deduplicate
     */
    private function isOverriddenPackageWorkItem(array $workItem, array $deduplicate): bool
    {
        if ($workItem['package_id'] === null) {
            return false;
        }

        return isset($deduplicate[$workItem['package_id'].':'.$workItem['examination_id']]);
    }
}
