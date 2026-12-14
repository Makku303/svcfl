<?php

namespace Tests\Feature\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Services\ManagePaymentWorkflowService;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManagePaymentWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManagePaymentWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManagePaymentWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    public function test_reversal_creates_a_linked_negated_transaction_and_marks_the_original_reversed(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $payment = Payment::factory()->create([
            'amount' => 250.00,
            'status' => PaymentStatus::Posted,
            'received_by' => $cashier->id,
        ]);

        $reversal = $this->service->reverse($cashier, $payment, 'Charged twice');

        $this->assertSame($payment->id, $reversal->reverses_payment_id);
        $this->assertSame($payment->order_id, $reversal->order_id);
        $this->assertSame('-250.00', $reversal->amount);
        $this->assertSame(PaymentStatus::Posted, $reversal->status);
        $this->assertSame($cashier->id, $reversal->received_by);
        $this->assertNull($reversal->receipt_number);

        $fresh = $payment->fresh();
        $this->assertSame(PaymentStatus::Reversed, $fresh->status);
        $this->assertNotNull($fresh->reversed_at);
        $this->assertSame('Charged twice', $fresh->reversal_reason);
        $this->assertSame('250.00', $fresh->amount);
    }

    public function test_reversal_requires_a_reason(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $payment = Payment::factory()->create(['status' => PaymentStatus::Posted]);

        $this->expectException(ValidationException::class);

        $this->service->reverse($cashier, $payment, ' ');
    }

    public function test_already_reversed_payment_cannot_be_reversed_again(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $payment = Payment::factory()->create(['status' => PaymentStatus::Reversed]);

        try {
            $this->service->reverse($cashier, $payment, 'Again');
            $this->fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException $exception) {
            $this->assertSame(409, $exception->status());
        }

        $this->assertSame(1, Payment::query()->count());
    }

    public function test_non_cashier_cannot_reverse_a_payment(): void
    {
        $registration = $this->makeUser(RoleName::RegistrationStaff);
        $payment = Payment::factory()->create(['status' => PaymentStatus::Posted]);

        $this->expectException(AuthorizationException::class);

        $this->service->reverse($registration, $payment, 'Charged twice');
    }
}
