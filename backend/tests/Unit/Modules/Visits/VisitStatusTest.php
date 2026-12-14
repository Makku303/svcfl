<?php

namespace Tests\Unit\Modules\Visits;

use App\Modules\Visits\Enums\VisitStatus;
use PHPUnit\Framework\TestCase;

class VisitStatusTest extends TestCase
{
    public function test_checked_in_can_move_to_in_progress_completed_or_cancelled(): void
    {
        $this->assertTrue(VisitStatus::CheckedIn->canTransitionTo(VisitStatus::InProgress));
        $this->assertTrue(VisitStatus::CheckedIn->canTransitionTo(VisitStatus::Completed));
        $this->assertTrue(VisitStatus::CheckedIn->canTransitionTo(VisitStatus::Cancelled));
        $this->assertFalse(VisitStatus::CheckedIn->canTransitionTo(VisitStatus::CheckedIn));
    }

    public function test_in_progress_cannot_return_to_checked_in(): void
    {
        $this->assertTrue(VisitStatus::InProgress->canTransitionTo(VisitStatus::Completed));
        $this->assertTrue(VisitStatus::InProgress->canTransitionTo(VisitStatus::Cancelled));
        $this->assertFalse(VisitStatus::InProgress->canTransitionTo(VisitStatus::CheckedIn));
    }

    public function test_completed_and_cancelled_are_terminal(): void
    {
        $this->assertTrue(VisitStatus::Completed->isTerminal());
        $this->assertTrue(VisitStatus::Cancelled->isTerminal());
        $this->assertSame([], VisitStatus::Completed->allowedTransitions());
        $this->assertSame([], VisitStatus::Cancelled->allowedTransitions());
        $this->assertFalse(VisitStatus::CheckedIn->isTerminal());
        $this->assertFalse(VisitStatus::InProgress->isTerminal());
    }
}
