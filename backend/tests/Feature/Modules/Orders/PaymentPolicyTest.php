<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Policies\PaymentPolicy;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class PaymentPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected PaymentPolicy $policy;

    protected Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->policy = app(PaymentPolicy::class);
        $this->payment = new Payment;
    }

    protected function makeUser(string $roleName, AccountStatus $status = AccountStatus::Active): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
        ]);
    }

    public function test_cashier_can_use_the_approved_payment_capabilities(): void
    {
        $cashier = $this->makeUser('cashier');

        $this->assertTrue($this->policy->viewAny($cashier));
        $this->assertTrue($this->policy->view($cashier, $this->payment));
        $this->assertTrue($this->policy->create($cashier));
        $this->assertTrue($this->policy->reverse($cashier, $this->payment));
        $this->assertTrue($this->policy->refund($cashier, $this->payment));
        $this->assertTrue($this->policy->adjust($cashier, $this->payment));
    }

    public function test_adjustment_requires_reverse_payments_permission(): void
    {
        $cashier = $this->makeUser('cashier');
        $registrationRole = Role::query()->where('name', 'registration_staff')->firstOrFail();
        $postPayments = Permission::query()->where('name', PermissionName::PostPayments->value)->firstOrFail();
        $registrationRole->permissions()->attach($postPayments);
        $postPaymentsOnly = $this->makeUser('registration_staff');

        $this->assertTrue($this->policy->adjust($cashier, $this->payment));
        $this->assertTrue($postPaymentsOnly->hasPermissionTo(PermissionName::PostPayments));
        $this->assertFalse($postPaymentsOnly->hasPermissionTo(PermissionName::ReversePayments));
        $this->assertFalse($this->policy->adjust($postPaymentsOnly, $this->payment));
    }

    public function test_payment_policy_is_registered_with_gate(): void
    {
        $this->assertInstanceOf(PaymentPolicy::class, Gate::getPolicyFor(Payment::class));
    }

    public function test_administrator_registration_and_collection_roles_are_denied(): void
    {
        foreach (['administrator', 'registration_staff', 'registration_lead', 'collection_staff'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->assertFalse($this->policy->viewAny($user), $roleName);
            $this->assertFalse($this->policy->view($user, $this->payment), $roleName);
            $this->assertFalse($this->policy->create($user), $roleName);
            $this->assertFalse($this->policy->reverse($user, $this->payment), $roleName);
            $this->assertFalse($this->policy->refund($user, $this->payment), $roleName);
            $this->assertFalse($this->policy->adjust($user, $this->payment), $roleName);
        }
    }

    public function test_inactive_cashier_is_denied(): void
    {
        $suspended = $this->makeUser('cashier', AccountStatus::Suspended);

        $this->assertDeniedAllPaymentCapabilities($suspended);
    }

    public function test_active_roleless_user_is_denied(): void
    {
        $roleless = User::factory()->create([
            'role_id' => null,
            'account_status' => AccountStatus::Active,
        ]);

        $this->assertDeniedAllPaymentCapabilities($roleless);
    }

    protected function assertDeniedAllPaymentCapabilities(User $user): void
    {
        $this->assertFalse($this->policy->viewAny($user));
        $this->assertFalse($this->policy->view($user, $this->payment));
        $this->assertFalse($this->policy->create($user));
        $this->assertFalse($this->policy->reverse($user, $this->payment));
        $this->assertFalse($this->policy->refund($user, $this->payment));
        $this->assertFalse($this->policy->adjust($user, $this->payment));
    }
}
