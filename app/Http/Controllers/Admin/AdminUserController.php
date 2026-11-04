<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUserMembership;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminUserController extends Controller
{
    /**
     * Resolve the active administrator from request, guards, or session.
     */
    protected function getAdmin(Request $request): ?Admin
    {
        $admin = $request->user('admin')
            ?: auth('admin')->user()
            ?: auth('sanctum')->user()
            ?: $request->user();

        if ($admin instanceof Admin) {
            return $admin;
        }

        if (session()->has('impersonator_admin_id')) {
            $impersonator = Admin::find(session('impersonator_admin_id'));
            if ($impersonator) {
                return $impersonator;
            }
        }

        if (session()->has('admin_id')) {
            $sessionAdmin = Admin::find(session('admin_id'));
            if ($sessionAdmin) {
                return $sessionAdmin;
            }
        }

        return Admin::first();
    }

    /**
     * Display a listing of the tenant users with pagination, search, and filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['tenant', 'role']);

        // Search name or email or company workspace name
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhereHas('tenant', function ($tQuery) use ($search) {
                      $tQuery->where('company_name', 'like', "%{$search}%");
                  });
            });
        }

        // Filter by Status (ignoring 'all' or empty)
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        // Filter by Tenant ID (ignoring 'all' or empty)
        if ($request->filled('tenant_id') && $request->tenant_id !== 'all') {
            $query->where('tenant_id', $request->tenant_id);
        }

        $perPage = (int) $request->input('per_page', 10);
        if ($perPage <= 0 || $perPage > 100) {
            $perPage = 10;
        }

        $users = $query->orderBy('created_at', 'desc')->paginate($perPage);

        // Load roles and non-deleted tenants lists for select options
        $roles = Role::whereNull('tenant_id')->orWhereIn('tenant_id', function($q) {
            $q->select('id')->from('tenants')->whereNull('deleted_at');
        })->get();
        
        $tenants = Tenant::withoutTrashed()->orderBy('company_name', 'asc')->get(['id', 'company_name']);

        return response()->json([
            'users' => $users,
            'roles' => $roles,
            'tenants' => $tenants,
        ]);
    }

    /**
     * Display the specified tenant user details.
     */
    public function show($id): JsonResponse
    {
        $user = User::with(['tenant', 'role'])->findOrFail($id);

        return response()->json([
            'user' => $user,
        ]);
    }

    /**
     * Store a newly created tenant user in database.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => ['required', Rule::exists('tenants', 'id')->whereNull('deleted_at')],
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:tenant_users,email'],
            'password' => ['required', Password::defaults()],
            'role_id' => ['required', 'exists:roles,id'],
            'status' => ['required', 'string', 'in:active,pending,suspended'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }

        // Validate role belongs to this tenant or is a global/system role
        $role = Role::find($request->role_id);
        if ($role && $role->tenant_id !== null && (int)$role->tenant_id !== (int)$request->tenant_id) {
            return response()->json([
                'errors' => ['role_id' => ['The selected role does not belong to this workspace.']]
            ], 422);
        }

        try {
            $user = User::create([
                'tenant_id' => $request->tenant_id,
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role_id' => $request->role_id,
                'status' => $request->status,
                'email_verified_at' => ($request->status === 'active') ? now() : null,
            ]);

            // Synchronize workspace membership
            TenantUserMembership::updateOrCreate(
                [
                    'tenant_id' => $user->tenant_id,
                    'user_id' => $user->id,
                ],
                [
                    'role_id' => $user->role_id,
                    'is_owner' => $user->isOwner(),
                ]
            );

            // Audit log
            $admin = $this->getAdmin($request);
            $adminId = $admin?->id ?? 1;

            AuditLog::create([
                'actor_type' => 'App\Models\Admin',
                'actor_id' => $adminId,
                'action' => 'create_user',
                'subject_type' => 'App\Models\User',
                'subject_id' => $user->id,
                'meta' => [
                    'email' => $user->email,
                    'tenant_id' => $user->tenant_id,
                    'role_id' => $user->role_id,
                    'status' => $user->status,
                ],
                'ip_address' => $request->ip(),
            ]);

            // Dispatch verification email if pending
            if ($request->status === 'pending') {
                try {
                    $user->sendEmailVerificationNotification();
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Admin failed to send user verification mail: ' . $e->getMessage());
                }
            }

            return response()->json([
                'message' => 'User created successfully.',
                'user' => $user->load(['tenant', 'role']),
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to create user: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified tenant user details in database.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = User::findOrFail($id);

        $input = $request->all();
        if (isset($input['password']) && ($input['password'] === '' || $input['password'] === null)) {
            unset($input['password']);
        }

        $validator = Validator::make($input, [
            'tenant_id' => ['required', Rule::exists('tenants', 'id')->whereNull('deleted_at')],
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:tenant_users,email,' . $id],
            'password' => ['sometimes', 'nullable', Password::defaults()],
            'role_id' => ['required', 'exists:roles,id'],
            'status' => ['required', 'string', 'in:active,pending,suspended'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }

        // Validate role belongs to this tenant or is a global/system role
        $role = Role::find($input['role_id']);
        if ($role && $role->tenant_id !== null && (int)$role->tenant_id !== (int)$input['tenant_id']) {
            return response()->json([
                'errors' => ['role_id' => ['The selected role does not belong to this workspace.']]
            ], 422);
        }

        try {
            $user->tenant_id = $input['tenant_id'];
            $user->first_name = $input['first_name'];
            $user->last_name = $input['last_name'];
            $user->email = $input['email'];
            $user->role_id = $input['role_id'];
            $user->status = $input['status'];

            if (!empty($input['password'])) {
                $user->password = Hash::make($input['password']);
            }

            if ($input['status'] === 'active' && is_null($user->email_verified_at)) {
                $user->email_verified_at = now();
            }

            $user->save();

            // Synchronize workspace membership
            TenantUserMembership::updateOrCreate(
                [
                    'tenant_id' => $user->tenant_id,
                    'user_id' => $user->id,
                ],
                [
                    'role_id' => $user->role_id,
                    'is_owner' => $user->isOwner(),
                ]
            );

            // Audit log
            $admin = $this->getAdmin($request);
            $adminId = $admin?->id ?? 1;

            AuditLog::create([
                'actor_type' => 'App\Models\Admin',
                'actor_id' => $adminId,
                'action' => 'update_user',
                'subject_type' => 'App\Models\User',
                'subject_id' => $user->id,
                'meta' => [
                    'email' => $user->email,
                    'tenant_id' => $user->tenant_id,
                    'role_id' => $user->role_id,
                    'status' => $user->status,
                ],
                'ip_address' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'User details updated successfully.',
                'user' => $user->load(['tenant', 'role']),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to update user: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified tenant user from database.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $user = User::findOrFail($id);

        try {
            // Delete personal access tokens, active sessions, and memberships
            $user->tokens()->delete();
            if (Schema::hasTable('user_sessions')) {
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
            }
            TenantUserMembership::where('user_id', $user->id)->delete();
            
            // If this user is the owner of any tenant(s), reassign owner or clear
            $ownedTenants = Tenant::where('owner_id', $user->id)->get();
            foreach ($ownedTenants as $ownedTenant) {
                $nextOwner = User::where('tenant_id', $ownedTenant->id)
                    ->where('id', '!=', $user->id)
                    ->orderBy('created_at', 'asc')
                    ->first();

                if ($nextOwner) {
                    $ownedTenant->owner_id = $nextOwner->id;
                    $ownedTenant->save();

                    TenantUserMembership::where('tenant_id', $ownedTenant->id)
                        ->where('user_id', $nextOwner->id)
                        ->update(['is_owner' => true]);
                } else {
                    $ownedTenant->owner_id = null;
                    $ownedTenant->save();
                }
            }

            $userEmail = $user->email;
            $userTenantId = $user->tenant_id;

            // Soft delete user
            $user->delete();

            // Audit log
            $admin = $this->getAdmin($request);
            $adminId = $admin?->id ?? 1;

            AuditLog::create([
                'actor_type' => 'App\Models\Admin',
                'actor_id' => $adminId,
                'action' => 'delete_user',
                'subject_type' => 'App\Models\User',
                'subject_id' => $id,
                'meta' => [
                    'email' => $userEmail,
                    'tenant_id' => $userTenantId,
                ],
                'ip_address' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'User deleted successfully.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to delete user: ' . $e->getMessage()
            ], 500);
        }
    }
}
