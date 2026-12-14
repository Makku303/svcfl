<?php

namespace App\Modules\Specimens\Enums;

/**
 * Specimen lifecycle states (B2-T2, A1-D03/A1-D05; ARCHITECTURE section 7).
 *
 * - awaiting_collection: specimen record created; not yet collected.
 * - collected: collection event recorded (collector + time).
 * - received: receipt event recorded (receiver + time); routed to bench.
 * - in_process: testing has started on the received specimen.
 * - completed: processing finished; the specimen is no longer active.
 * - rejected: specimen rejected with a required reason; it can never be
 *   treated as valid (A1-D05). Terminal for this specimen record.
 * - recollection_required: a replacement specimen must be collected; the
 *   recollection links back via replaces_specimen_id (A1-D05).
 *
 * Collection and receipt are separate attributable events recorded in
 * specimen_events. Transitions are enforced by
 * ManageSpecimenWorkflowService.
 */
enum SpecimenStatus: string
{
    case AwaitingCollection = 'awaiting_collection';
    case Collected = 'collected';
    case Received = 'received';
    case InProcess = 'in_process';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case RecollectionRequired = 'recollection_required';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingCollection => 'Awaiting collection',
            self::Collected => 'Collected',
            self::Received => 'Received',
            self::InProcess => 'In process',
            self::Completed => 'Completed',
            self::Rejected => 'Rejected',
            self::RecollectionRequired => 'Recollection required',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Rejected], true);
    }

    /**
     * States this state may transition to.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::AwaitingCollection => [self::Collected, self::Rejected],
            self::Collected => [self::Received, self::Rejected, self::RecollectionRequired],
            self::Received => [self::InProcess, self::Rejected, self::RecollectionRequired],
            self::InProcess => [self::Completed, self::Rejected, self::RecollectionRequired],
            self::Completed, self::Rejected => [],
            self::RecollectionRequired => [self::Rejected],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
