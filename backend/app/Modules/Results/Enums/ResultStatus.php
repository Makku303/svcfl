<?php

namespace App\Modules\Results\Enums;

/**
 * Result lifecycle states (B2-T2, A1-D03/A1-D06; ARCHITECTURE section 7).
 *
 * - draft: result being entered; not yet submitted for review.
 * - entered: entry submitted; awaiting review.
 * - needs_review: reviewer requested changes or flagged the entry; the
 *   result returns to the entrant for correction before re-entry.
 * - authorized: an eligible authorizer (never the entrant, A1-D06) has
 *   authorized the complete result. Only authorized results may release.
 * - released: immutable report snapshot issued. Released values are
 *   never edited; corrections are amendments (ResultRevision).
 * - amended: a correction was recorded after release; the amended
 *   result requires re-authorization and a new delivery event (E4).
 *
 * Transitions are enforced by ManageResultWorkflowService. Review
 * criteria and authorization eligibility details are E2 (A1-D06 gated
 * checklist); the state machine and self-authorization prohibition are
 * enforced here.
 */
enum ResultStatus: string
{
    case Draft = 'draft';
    case Entered = 'entered';
    case NeedsReview = 'needs_review';
    case Authorized = 'authorized';
    case Released = 'released';
    case Amended = 'amended';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Entered => 'Entered',
            self::NeedsReview => 'Needs review',
            self::Authorized => 'Authorized',
            self::Released => 'Released',
            self::Amended => 'Amended',
        };
    }

    public function isTerminal(): bool
    {
        return false;
    }

    /**
     * States this state may transition to.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Entered],
            self::Entered => [self::NeedsReview, self::Authorized],
            self::NeedsReview => [self::Entered],
            self::Authorized => [self::Released],
            self::Released => [self::Amended],
            self::Amended => [self::Authorized],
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
