<?php

namespace App\Modules\Orders\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource;

        return [
            'id' => $order->id,
            'visit_id' => $order->visit_id,
            'order_number' => $order->order_number,
            'ordered_by' => $order->ordered_by,
            'source' => $order->source,
            'status' => $order->status->value,
            'created_at' => $order->created_at?->toISOString(),
            'updated_at' => $order->updated_at?->toISOString(),
            'items' => $order->orderItems->map(fn ($item) => [
                'id' => $item->id,
                'line_type' => $item->line_type,
                'examination_id' => $item->examination_id,
                'package_id' => $item->package_id,
                'description_snapshot' => $item->description_snapshot,
                'unit_price_snapshot' => (string) $item->unit_price_snapshot,
                'quantity' => $item->quantity,
                'line_total_snapshot' => (string) $item->line_total_snapshot,
            ])->values(),
            'work_items' => $order->orderedExaminations
                ->map(fn ($workItem) => [
                    'id' => $workItem->id,
                    'order_item_id' => $workItem->order_item_id,
                    'examination_id' => $workItem->examination_id,
                    'package_id' => $workItem->package_id,
                    'package_version_id' => $workItem->package_version_id,
                    'package_item_id' => $workItem->package_item_id,
                    'description_snapshot' => $workItem->description_snapshot,
                    'specimen_type_snapshot' => $workItem->specimen_type_snapshot,
                    'status' => $workItem->status->value,
                ])->values(),
            'overlap_decisions' => $order->overlapDecisions
                ->map(fn ($decision) => [
                    'id' => $decision->id,
                    'examination_id' => $decision->examination_id,
                    'package_id' => $decision->package_id,
                    'package_version_id' => $decision->package_version_id,
                    'decision' => $decision->decision,
                    'reason' => $decision->reason,
                    'decided_by' => $decision->decided_by,
                    'decided_at' => $decision->decided_at?->toISOString(),
                ])->values(),
        ];
    }
}
