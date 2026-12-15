<?php

namespace App\Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Package representation for catalog responses (C2-T1).
 *
 * Includes the current price (unit_price cache), the price
 * applicable now (price_at_now, resolved from effective-dated
 * records), orderability at now, the saleable window, and — when
 * loaded — the price history and composition versions with their
 * component examinations.
 */
class PackageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $package = $this->resource;
        $now = now();

        return [
            'id' => $package->id,
            'code' => $package->code,
            'name' => $package->name,
            'description' => $package->description,
            'unit_price' => (string) $package->unit_price,
            'price_at_now' => $package->priceAt($now),
            'is_orderable_now' => $package->isOrderableAt($now),
            'is_active' => (bool) $package->is_active,
            'effective_from' => $package->effective_from?->toISOString(),
            'effective_to' => $package->effective_to?->toISOString(),
            'created_at' => $package->created_at?->toISOString(),
            'updated_at' => $package->updated_at?->toISOString(),
            'price_records' => $this->whenLoaded('priceRecords', function () use ($package) {
                return $package->priceRecords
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
            'versions' => $this->whenLoaded('versions', function () use ($package) {
                return $package->versions
                    ->sortBy('version_number')
                    ->map(fn ($version) => [
                        'id' => $version->id,
                        'version_number' => $version->version_number,
                        'effective_from' => $version->effective_from?->toISOString(),
                        'effective_to' => $version->effective_to?->toISOString(),
                        'created_by' => $version->created_by,
                        'components' => $version->relationLoaded('packageItems')
                            ? $version->packageItems->map(fn ($item) => [
                                'examination_id' => $item->examination_id,
                                'examination_code' => $item->examination?->code,
                                'examination_name' => $item->examination?->name,
                                'quantity' => $item->quantity,
                            ])->values()->all()
                            : [],
                    ])
                    ->values()
                    ->all();
            }),
        ];
    }
}
