<?php

namespace Tests\Unit\Modules\Orders;

use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\PaymentStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    public function test_order_placed_can_move_forward_but_not_backwards(): void
    {
        $this->assertTrue(OrderStatus::Placed->canTransitionTo(OrderStatus::InProgress));
        $this->assertTrue(OrderStatus::Placed->canTransitionTo(OrderStatus::Completed));
        $this->assertTrue(OrderStatus::Placed->canTransitionTo(OrderStatus::Cancelled));
        $this->assertFalse(OrderStatus::InProgress->canTransitionTo(OrderStatus::Placed));
    }

    public function test_order_completed_and_cancelled_are_terminal(): void
    {
        $this->assertTrue(OrderStatus::Completed->isTerminal());
        $this->assertTrue(OrderStatus::Cancelled->isTerminal());
        $this->assertSame([], OrderStatus::Completed->allowedTransitions());
        $this->assertSame([], OrderStatus::Cancelled->allowedTransitions());
    }

    public function test_work_item_pending_can_move_to_any_forward_state(): void
    {
        $this->assertTrue(OrderedExaminationStatus::Pending->canTransitionTo(OrderedExaminationStatus::InProgress));
        $this->assertTrue(OrderedExaminationStatus::Pending->canTransitionTo(OrderedExaminationStatus::Completed));
        $this->assertTrue(OrderedExaminationStatus::Pending->canTransitionTo(OrderedExaminationStatus::Cancelled));
        $this->assertTrue(OrderedExaminationStatus::Completed->isTerminal());
        $this->assertTrue(OrderedExaminationStatus::Cancelled->isTerminal());
    }

    public function test_payment_posted_can_only_be_reversed(): void
    {
        $this->assertTrue(PaymentStatus::Posted->canTransitionTo(PaymentStatus::Reversed));
        $this->assertFalse(PaymentStatus::Posted->canTransitionTo(PaymentStatus::Posted));
        $this->assertTrue(PaymentStatus::Reversed->isTerminal());
        $this->assertSame([], PaymentStatus::Reversed->allowedTransitions());
    }
}
