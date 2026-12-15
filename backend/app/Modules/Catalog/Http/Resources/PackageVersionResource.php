<?php

namespace App\Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Package version representation for version-creation responses
 * (C2-T1).
 */
class PackageVersionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->resource;

        return [
            'id' => $version->id,
            'package_id' => $version->package_id,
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
        ];
    }
}
