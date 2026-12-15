<?php

namespace App\Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Price-record representation for price-recording responses
 * (C2-T1). Used for both examination and package price records.
 */
class PriceRecordResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $record = $this->resource;

        return [
            'id' => $record->id,
            'unit_price' => (string) $record->unit_price,
            'effective_from' => $record->effective_from?->toISOString(),
            'effective_to' => $record->effective_to?->toISOString(),
            'recorded_by' => $record->recorded_by,
        ];
    }
}
