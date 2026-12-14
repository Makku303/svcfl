<?php

namespace App\Modules\IdentityAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Http\Requests\ChangeRoleRequest;
use App\Modules\IdentityAccess\Http\Requests\ReasonRequest;
use App\Modules\IdentityAccess\Http\Requests\StoreStaffAccountRequest;
use App\Modules\IdentityAccess\Http\Resources\UserResource;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\ManageStaffAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Password;

/**
 * HTTP surface for staff-account administration (B1-T2).
 *
 * Authorization is enforced server-side by UserPolicy through
 * ManageStaffAccountService; this controller only validates input,
 * delegates, and maps results to responses. AuthorizationException
 * surfaces as 403 and ValidationException as 422 via Laravel's
 * exception handling.
 */
class StaffAccountController extends Controller
{
    public function __construct(
        protected ManageStaffAccountService $service,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $request->user()->can('viewAny', User::class)
            || abort(403);

        $users = User::query()
            ->with('role.permissions')
            ->orderBy('id')
            ->paginate(50);

        return UserResource::collection($users);
    }

    public function store(StoreStaffAccountRequest $request): JsonResponse
    {
        $created = $this->service->createStaffAccount($request->user(), $request->validated());

        return response()->json([
            'user' => new UserResource($created->load('role.permissions')),
        ], 201);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $request->user()->can('view', $user)
            || abort(403);

        return response()->json([
            'user' => new UserResource($user->load('role.permissions')),
        ]);
    }

    public function activate(Request $request, User $user): JsonResponse
    {
        $activated = $this->service->activate($request->user(), $user);

        return response()->json([
            'user' => new UserResource($activated->load('role.permissions')),
        ]);
    }

    public function deactivate(ReasonRequest $request, User $user): JsonResponse
    {
        $deactivated = $this->service->deactivate($request->user(), $user, $request->validated()['reason']);

        return response()->json([
            'user' => new UserResource($deactivated->load('role.permissions')),
        ]);
    }

    public function suspend(ReasonRequest $request, User $user): JsonResponse
    {
        $suspended = $this->service->suspend($request->user(), $user, $request->validated()['reason']);

        return response()->json([
            'user' => new UserResource($suspended->load('role.permissions')),
        ]);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        $reactivated = $this->service->reactivate($request->user(), $user);

        return response()->json([
            'user' => new UserResource($reactivated->load('role.permissions')),
        ]);
    }

    public function changeRole(ChangeRoleRequest $request, User $user): JsonResponse
    {
        $updated = $this->service->assignRole(
            $request->user(),
            $user,
            RoleName::from($request->validated()['role']),
        );

        return response()->json([
            'user' => new UserResource($updated->load('role.permissions')),
        ]);
    }

    public function initiatePasswordRecovery(Request $request, User $user): JsonResponse
    {
        $status = $this->service->initiatePasswordRecovery($request->user(), $user);

        return response()->json([
            'message' => $status === Password::RESET_LINK_SENT
                ? 'Password recovery initiated.'
                : __($status),
        ]);
    }
}
