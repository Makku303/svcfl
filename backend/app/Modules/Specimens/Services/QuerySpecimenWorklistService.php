<?php

namespace App\Modules\Specimens\Services;

use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class QuerySpecimenWorklistService
{
    /**
     * @return Collection<int, Specimen>
     */
    public function query(?SpecimenStatus $status = null, ?string $search = null): Collection
    {
        $statuses = $status === null
            ? [SpecimenStatus::AwaitingCollection, SpecimenStatus::Collected]
            : [$status];

        $query = Specimen::query()
            ->with([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'collectedBy',
                'receivedBy',
                'events',
                'replacesSpecimen.events',
                'replacements.events',
            ])
            ->whereIn('status', array_map(
                static fn (SpecimenStatus $status): string => $status->value,
                $statuses,
            ));

        $search = trim((string) $search);
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->where('accession_number', $search)
                    ->orWhere('barcode_identifier', $search)
                    ->orWhereHas('orderedExamination.order', function (Builder $query) use ($search): void {
                        $query->where('order_number', $search);
                    })
                    ->orWhereHas('orderedExamination.order.visit', function (Builder $query) use ($search): void {
                        $query->where('visit_number', $search);
                    });
            });
        }

        return $query
            ->orderBy('status')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
