<?php

namespace App\Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Examination representation for catalog responses (C2-T1).
 *
 * Includes the current price (unit_price cache), the price
 * applicable now (price_at_now, resolved from effective-dated
 * records), orderability at now, the per-field clinical metadata
 * approval status (C2-T3, A1-D07), and the full price/approval
 * history when the relations are loaded.
 */
class ExaminationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $examination = $this->resource;
        $now = now();

        return [
            'id' => $examination->id,
            'code' => $examination->code,
            'name' => $examination->name,
            'description' => $examination->description,
            'specimen_type' => $examination->specimen_type,
            'preparation_instructions' => $examination->preparation_instructions,
            'unit_price' => (string) $examination->unit_price,
            'price_at_now' => $examination->priceAt($now),
            'is_orderable_now' => $examination->isOrderableAt($now),
            'unit' => $examination->unit,
            'reference_range' => $examination->reference_range,
            'critical_threshold' => $examination->critical_threshold,
            'clinical_metadata_status' => $examination->clinicalMetadataStatus($now),
            'is_active' => (bool) $examination->is_active,
            'created_at' => $examination->created_at?->toISOString(),
            'updated_at' => $examination->updated_at?->toISOString(),
            'price_records' => $this->whenLoaded('priceRecords', function () use ($examination) {
                return $examination->priceRecords
                    ->sortBy('effective_from')
                    ->map(fn ($record) => [
                        'id' => $record->id,
                        'unit_price' => (string) $record->unit_price,
                        'effective_from' => $record->effective_from?->toISOString(),
                        'effective_to' => $record->effective_to?->toISOString(),
                        'recorded_by' => $record->recorded_by,
                    ])
                    ->values()
                    ->all();
            }),
            'clinical_metadata_approvals' => $this->whenLoaded('clinicalMetadataApprovals', function () use ($examination) {
                return $examination->clinicalMetadataApprovals
                    ->sortBy('effective_from')
                    ->map(fn ($approval) => [
                        'id' => $approval->id,
                        'field_name' => $approval->field_name,
                        'source' => $approval->source,
                        'approver_id' => $approval->approver_id,
                        'approver_name' => $approval->approver?->name,
                        'approver_role_label' => $approval->approver_role_label,
                        'effective_from' => $approval->effective_from?->toISOString(),
                        'effective_to' => $approval->effective_to?->toISOString(),
                        'created_at' => $approval->created_at?->toISOString(),
                    ])
                    ->values()
                    ->all();
            }),
        ];
    }
}
