<?php

namespace App\Modules\Specimens\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SpecimenLabelService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * @return array{0: string, 1: string}
     */
    public function generateUniqueIdentifiers(): array
    {
        for ($attempt = 0; $attempt < 32; $attempt++) {
            $suffix = strtolower(bin2hex(random_bytes(12)));
            $accessionNumber = 'ACC-'.$suffix;
            $barcodeIdentifier = 'BC-'.$suffix;

            if (! Specimen::query()->where('accession_number', $accessionNumber)->exists()
                && ! Specimen::query()->where('barcode_identifier', $barcodeIdentifier)->exists()) {
                return [$accessionNumber, $barcodeIdentifier];
            }
        }

        throw ValidationException::withMessages([
            'specimen' => ['Unable to allocate a unique accession/barcode after 32 attempts.'],
        ]);
    }

    /**
     * @return array{accession_number: string, barcode_identifier: string, specimen_type: string}
     */
    public function labelData(User $actor, Specimen $specimen): array
    {
        $this->authorizePrint($actor);

        return [
            'accession_number' => $specimen->accession_number,
            'barcode_identifier' => $specimen->barcode_identifier,
            'specimen_type' => $specimen->specimen_type,
        ];
    }

    public function recordPrintOutcome(User $actor, Specimen $specimen, bool $succeeded, ?string $reason = null): void
    {
        $this->authorizePrint($actor);
        $reason = $reason === null ? null : trim($reason);

        if (! $succeeded && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages([
                'reason' => ['A printer failure reason is required.'],
            ]);
        }

        DB::transaction(function () use ($actor, $specimen, $succeeded, $reason) {
            $eventType = $succeeded ? 'label_print_succeeded' : 'label_print_failed';
            SpecimenEvent::query()->create([
                'specimen_id' => $specimen->id,
                'event_type' => $eventType,
                'actor_id' => $actor->id,
                'occurred_at' => now(),
                'details' => [
                    'outcome' => $succeeded ? 'succeeded' : 'failed',
                    'reason' => $succeeded ? null : $reason,
                ],
            ]);

            $this->auditRecorder->record(
                $actor,
                $succeeded ? AuditAction::SpecimenLabelPrinted : AuditAction::SpecimenLabelPrintFailed,
                $specimen,
                [
                    'barcode_identifier' => $specimen->barcode_identifier,
                    'outcome' => $succeeded ? 'succeeded' : 'failed',
                    'reason' => $succeeded ? null : $reason,
                ],
            );
        });
    }

    protected function authorizePrint(User $actor): void
    {
        if (! $actor->hasPermissionTo(PermissionName::CollectSpecimens)
            && ! $actor->hasPermissionTo(PermissionName::ReceiveSpecimens)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
