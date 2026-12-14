<?php

namespace Tests\Unit\Modules\Results;

use App\Modules\Results\Enums\ResultStatus;
use PHPUnit\Framework\TestCase;

class ResultStatusTest extends TestCase
{
    public function test_draft_can_only_be_entered(): void
    {
        $this->assertTrue(ResultStatus::Draft->canTransitionTo(ResultStatus::Entered));
        $this->assertFalse(ResultStatus::Draft->canTransitionTo(ResultStatus::Authorized));
        $this->assertFalse(ResultStatus::Draft->canTransitionTo(ResultStatus::Released));
    }

    public function test_entered_can_be_authorized_or_sent_back_for_changes(): void
    {
        $this->assertTrue(ResultStatus::Entered->canTransitionTo(ResultStatus::Authorized));
        $this->assertTrue(ResultStatus::Entered->canTransitionTo(ResultStatus::NeedsReview));
        $this->assertFalse(ResultStatus::Entered->canTransitionTo(ResultStatus::Released));
        $this->assertTrue(ResultStatus::NeedsReview->canTransitionTo(ResultStatus::Entered));
    }

    public function test_only_authorized_results_can_be_released(): void
    {
        $this->assertTrue(ResultStatus::Authorized->canTransitionTo(ResultStatus::Released));
        $this->assertFalse(ResultStatus::Authorized->canTransitionTo(ResultStatus::Amended));
        $this->assertFalse(ResultStatus::Released->canTransitionTo(ResultStatus::Authorized));
    }

    public function test_released_results_can_only_be_amended_and_amended_must_be_reauthorized(): void
    {
        $this->assertTrue(ResultStatus::Released->canTransitionTo(ResultStatus::Amended));
        $this->assertTrue(ResultStatus::Amended->canTransitionTo(ResultStatus::Authorized));
        $this->assertFalse(ResultStatus::Amended->canTransitionTo(ResultStatus::Released));
        $this->assertFalse(ResultStatus::Released->isTerminal());
    }
}
