<?php

namespace App\Modules\IdentityAccess\Http\Requests;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Support\PasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaffAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization is enforced by UserPolicy via the service layer
        // (ManageStaffAccountService::createStaffAccount). Returning true
        // here lets the service produce the canonical 403.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', PasswordPolicy::rule()],
            'role' => ['required', 'string', Rule::enum(RoleName::class)],
        ];
    }
}
