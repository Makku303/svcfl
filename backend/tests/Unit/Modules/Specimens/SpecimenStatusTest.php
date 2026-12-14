<?php

namespace Tests\Unit\Modules\Specimens;

use App\Modules\Specimens\Enums\SpecimenStatus;
use PHPUnit\Framework\TestCase;

class SpecimenStatusTest extends TestCase
{
    public function test_awaiting_collection_can_only_be_collected_or_rejected(): void
    {
        $this->assertTrue(SpecimenStatus::AwaitingCollection->canTransitionTo(SpecimenStatus::Collected));
        $this->assertTrue(SpecimenStatus::AwaitingCollection->canTransitionTo(SpecimenStatus::Rejected));
        $this->assertFalse(SpecimenStatus::AwaitingCollection->canTransitionTo(SpecimenStatus::Received));
        $this->assertFalse(SpecimenStatus::AwaitingCollection->canTransitionTo(SpecimenStatus::InProcess));
    }

    public function test_collected_can_be_received_rejected_or_require_recollection(): void
    {
        $this->assertTrue(SpecimenStatus::Collected->canTransitionTo(SpecimenStatus::Received));
        $this->assertTrue(SpecimenStatus::Collected->canTransitionTo(SpecimenStatus::Rejected));
        $this->assertTrue(SpecimenStatus::Collected->canTransitionTo(SpecimenStatus::RecollectionRequired));
        $this->assertFalse(SpecimenStatus::Collected->canTransitionTo(SpecimenStatus::Completed));
    }

    public function test_received_and_in_process_follow_the_forward_path(): void
    {
        $this->assertTrue(SpecimenStatus::Received->canTransitionTo(SpecimenStatus::InProcess));
        $this->assertTrue(SpecimenStatus::InProcess->canTransitionTo(SpecimenStatus::Completed));
        $this->assertTrue(SpecimenStatus::InProcess->canTransitionTo(SpecimenStatus::RecollectionRequired));
        $this->assertFalse(SpecimenStatus::Received->canTransitionTo(SpecimenStatus::Collected));
    }

    public function test_completed_and_rejected_are_terminal(): void
    {
        $this->assertTrue(SpecimenStatus::Completed->isTerminal());
        $this->assertTrue(SpecimenStatus::Rejected->isTerminal());
        $this->assertSame([], SpecimenStatus::Completed->allowedTransitions());
        $this->assertSame([], SpecimenStatus::Rejected->allowedTransitions());
        $this->assertFalse(SpecimenStatus::RecollectionRequired->isTerminal());
        $this->assertTrue(SpecimenStatus::RecollectionRequired->canTransitionTo(SpecimenStatus::Rejected));
    }
}
