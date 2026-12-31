<?php

namespace App\Modules\Specimens\Enums;

enum SpecimenRejectionReason: string
{
    case InsufficientQuantity = 'insufficient_quantity';
    case Hemolyzed = 'hemolyzed';
    case Clotted = 'clotted';
    case WrongContainer = 'wrong_container';
    case MislabeledOrUnlabeled = 'mislabeled_or_unlabeled';
    case Contaminated = 'contaminated';
    case ExpiredOrImproperTransport = 'expired_or_improper_transport';
    case PatientMismatch = 'patient_mismatch';
    case Other = 'other';

    public function requiresDetail(): bool
    {
        return $this === self::Other;
    }
}
