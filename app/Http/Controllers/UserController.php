<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Models\User;
use App\Models\DeploymentManager;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Support\RoleNames;
use Illuminate\Validation\ValidationException;
use App\Support\PartnerLocationRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    private function scopedUsersQuery()
    {
        $query = User::query();
        $actor = Auth::user();

        if ($this->isCentralAdmin($actor)) {
            return $query;
        }

        $companyId = (int) ($actor?->company_id ?? session('current_tenant_id') ?? 0);
        $userId = (int) ($actor?->id ?? 0);

        if ($companyId > 0 && Schema::hasColumn('users', 'company_id')) {
            $query->where(function ($sub) use ($companyId, $userId) {
                $sub->where('company_id', $companyId);

                if ($userId > 0 && Schema::hasColumn('users', 'user_id')) {
                    $sub->orWhere(function ($fallback) use ($userId) {
                        $fallback->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
                }
            });
        } elseif ($userId > 0 && Schema::hasColumn('users', 'user_id')) {
            $query->where('user_id', $userId);
        } elseif ($userId > 0) {
            $query->where('id', $userId);
        }

        return $query;
    }

    private function findScopedUser($id): User
    {
        return $this->scopedUsersQuery()->findOrFail($id);
    }

    /**
     * Display a listing of users FOR SUPER ADMIN
     */
    public function userIndex()
    {
        $companyIds = $this->scopedUsersQuery()->whereNotNull('company_id')->distinct()->pluck('company_id');
        $companies = \App\Models\Company::withoutGlobalScopes()->whereIn('id', $companyIds)
            ->get(['id', 'user_id', 'owner_id']);
        $ownerPairs = $companies->flatMap(fn ($company) => collect([$company->user_id, $company->owner_id])
            ->filter()->unique()->map(fn ($id) => ['company_id' => $company->id, 'user_id' => $id]));
        $owners = $ownerPairs->isEmpty() ? collect() : $this->scopedUsersQuery()
            ->where(function ($query) use ($ownerPairs) {
                foreach ($ownerPairs as $pair) {
                    $query->orWhere(fn ($query) => $query->where('company_id', $pair['company_id'])->where('id', $pair['user_id']));
                }
            })->get(['id', 'company_id', 'role_id', 'role']);
        $groups = $this->scopedUsersQuery()->whereNotIn('id', $owners->pluck('id'))
            ->select('company_id', 'role_id', 'role')
            ->selectRaw('COUNT(*) as user_count')->groupBy('company_id', 'role_id', 'role')->get();
        foreach ($owners as $owner) {
            $owner->user_count = 1;
            $owner->category_owner_id = $owner->id;
            $groups->push($owner);
        }
        $roleModels = Role::query()->whereIn('id', $groups->pluck('role_id')->filter()->unique())->get()->keyBy('id');
        $categories = [];
        foreach ($groups as $group) {
            $assigned = $roleModels->get($group->role_id);
            $name = $assigned && $assigned->isAvailableTo((int) $group->company_id)
                ? $assigned->name : (string) ($group->role ?: 'User');
            $key = RoleNames::key($name) ?: 'user';
            // These business-specific sales roles are grouped together in the
            // user list; their underlying assignments and permissions stay intact.
            if (in_array($key, ['bilga_sales', 'blinqit_sales'], true)) {
                $key = 'administrator';
            }
            if (isset($group->category_owner_id) && $key !== 'super_admin') {
                $key = 'administrator';
            }
            $label = match ($key) {
                'administrator' => 'Administrators', 'super_admin' => 'Super administrators',
                'cashier' => 'Cashiers', 'agent' => 'Agents', 'state_manager' => 'State managers',
                default => Str::title(str_replace('_', ' ', $name)),
            };
            $categories[$key] ??= ['label' => $label, 'count' => 0, 'groups' => []];
            $categories[$key]['count'] += (int) $group->user_count;
            $categories[$key]['groups'][] = $group;
        }
        uasort($categories, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        $requestedCategory = request()->query('category');
        $category = is_string($requestedCategory) && ($requestedCategory === 'all' || isset($categories[$requestedCategory]))
            ? $requestedCategory : (isset($categories['administrator']) ? 'administrator' : (array_key_first($categories) ?? 'all'));
        $searchInput = request()->query('search', '');
        $search = is_string($searchInput) ? trim($searchInput) : '';
        $query = $this->scopedUsersQuery();
        if ($category !== 'all') {
            $query->where(function ($query) use ($categories, $category, $owners) {
                foreach ($categories[$category]['groups'] as $group) {
                    $query->orWhere(function ($query) use ($group, $owners) {
                        if (isset($group->category_owner_id)) {
                            $query->where('id', $group->category_owner_id);
                        } else {
                            $query->whereNotIn('id', $owners->pluck('id'));
                        }
                        $query->where('company_id', $group->company_id)
                            ->where('role_id', $group->role_id)->where('role', $group->role);
                    });
                }
            });
        }
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('username', 'like', '%'.$search.'%');
            });
        }
        $users = $query
            ->with('roleModel')
            ->orderBy('created_at', 'desc')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $roles = $this->getRoles();

        // Tenant-based username suffix = company_id of the logged-in user
        $actor = Auth::user();
        $companySuffix = $this->workspaceCompanyIdForActor($actor);

        // Branches for access locations checkboxes
        // Keys are scoped as "branches_json_company_{id}" (same pattern as SettingController)
        $companyId = $this->workspaceCompanyIdForActor($actor);
        $settingKey = $companyId > 0 ? "branches_json_company_{$companyId}" : 'branches_json';
        $branches = collect(json_decode(
            \App\Models\Setting::where('key', $settingKey)->value('value') ?? '[]',
            true
        ) ?: [])->filter(fn($b) => !empty($b['id']) && !empty($b['name']))->values();

        return view('UserManagement.users', compact('users', 'roles', 'companySuffix', 'branches', 'categories', 'category', 'search'));
    }

    /**
     * Display a listing of users (alias)
     */
    public function index()
    {
        return $this->userIndex();
    }

    /**
     * Show the form for creating a new user
     */
    public function create()
    {
        $roles  = collect($this->getRoles())
            ->reject(fn ($role) => RoleNames::key((string) $role) === 'administrator')
            ->values()
            ->all();
        $actor  = Auth::user();
        $suffix = $this->workspaceCompanyIdForActor($actor);

        $companyId  = $this->workspaceCompanyIdForActor($actor);
        $settingKey = $companyId > 0 ? "branches_json_company_{$companyId}" : 'branches_json';
        $branches   = collect(json_decode(
            \App\Models\Setting::where('key', $settingKey)->value('value') ?? '[]', true
        ) ?: [])->filter(fn($b) => !empty($b['id']) && !empty($b['name']))->values();

        $countryOptions = PartnerLocationRepository::countryOptions();

        return view('UserManagement.create', compact('roles', 'suffix', 'branches', 'countryOptions'));
    }

    /**
     * Store a newly created user
     */
    public function store(Request $request)
    {
        $request->validate([
            'first_name'     => 'required|string|max:255',
            'last_name'      => 'nullable|string|max:255',
            'email'          => ['required', 'email', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'role'           => 'required|string|max:255',
            'permissions' => 'nullable|array',
            'permission_mode' => 'nullable|in:role,custom',
            'permissions.*' => 'string|max:255',
            'perm_radio' => 'nullable|array',
            'perm_radio.*' => 'nullable|string|max:255',
            'password'       => 'required|min:6|same:confirm_password',
            'confirm_password' => 'required',
            'username_base'  => 'nullable|string|max:100|alpha_dash',
            'profile_photo'  => 'nullable|file|mimetypes:image/*|max:2048',
            'phone'          => 'nullable|string|max:40',
            'country'        => 'nullable|string|max:100',
            'state_region'   => 'nullable|string|max:100',
            'local_council'  => 'nullable|string|max:120',
            'state_revenue_target' => 'nullable|numeric|min:0',
            'state_customer_target' => 'nullable|integer|min:0',
        ]);

        $actor = Auth::user();
        $companyId = $this->workspaceCompanyIdForActor($actor);

        if ($companyId && !$this->isCentralAdmin($actor)) {
            $subscription = Subscription::resolveCurrentForUser($actor);
            $userLimit = $subscription?->resolvedUserLimit();
            $currentUsers = User::query()
                ->where('company_id', $companyId)
                ->count();

            if ($userLimit !== null && $currentUsers >= $userLimit) {
                $planLabel = $subscription ? $subscription->planLabel() : 'current';

                return redirect()->back()
                    ->withInput()
                    ->with('error', "Your {$planLabel} plan allows {$userLimit} users only. Renew or upgrade to add more users.");
            }
        }

        $roleCompanyId = $this->shouldCreatePlatformUser($actor, RoleNames::key($request->role)) ? 0 : $companyId;
        $selectedRole = $this->resolveSelectedRole($request->role, $roleCompanyId);
        $legacyRole = $selectedRole['legacy'];
        if ($legacyRole === 'administrator') {
            throw ValidationException::withMessages([
                'role' => 'Administrator access is reserved for the business owner. Assign staff a job-specific role instead.',
            ]);
        }
        $creatingPlatformUser = $this->shouldCreatePlatformUser($actor, $legacyRole);

        if (!$creatingPlatformUser && $companyId <= 0) {
            return back()
                ->withInput()
                ->with('error', 'Select or enter the business workspace before creating a workspace user.');
        }

        if ($legacyRole === 'state_manager') {
            if (!$this->isCentralAdmin($actor)) {
                return back()
                    ->withInput()
                    ->with('error', 'Only super admin can create state managers.');
            }

            $request->validate([
                'country' => 'required|string|max:100',
                'state_region' => 'required|string|max:100',
                'local_council' => 'required|string|max:120',
                'state_revenue_target' => 'nullable|numeric|min:0',
                'state_customer_target' => 'nullable|integer|min:0',
            ]);

            if ($this->stateManagerLocationTaken($request->country, $request->state_region)) {
                return back()
                    ->withInput()
                    ->with('error', 'A state manager already exists for this country and state/county. Please edit or suspend the existing manager before creating another.');
            }
        }

        if ($legacyRole === 'agent') {
            $request->validate([
                'country' => 'required|string|max:100',
                'state_region' => 'required|string|max:100',
                'local_council' => 'required|string|max:120',
            ]);
        }

        $user = new User();
        $user->name = trim($request->first_name . ' ' . $request->last_name);
        $user->email = $request->email;

        $user->role = $legacyRole;
        $user->role_id = $selectedRole['id'];
        $user->password = Hash::make($request->password);
        if (Schema::hasColumn('users', 'status')) {
            $user->status = $request->boolean('is_active', true) ? 'active' : 'inactive';
        }
        if (Schema::hasColumn('users', 'is_verified')) {
            $user->is_verified = 1;
        }
        if (Schema::hasColumn('users', 'email_verified_at')) {
            $user->email_verified_at = null;
        }
        if (Schema::hasColumn('users', 'verified_at')) {
            $user->verified_at = now();
        }
        if (Schema::hasColumn('users', 'allow_login')) {
            $user->allow_login = $request->boolean('allow_login', true) ? 1 : 0;
        }
        if (Schema::hasColumn('users', 'company_id')) {
            $user->company_id = $creatingPlatformUser ? null : $companyId;
        }
        $this->applyUserLocationFields($user, $request);

        if ($legacyRole === 'agent') {
            $user->state_manager_id = $this->findStateManagerForLocation($request->country, $request->state_region)?->user_id;
        }

        // Tenant-based username: base-companyId (e.g. "bestserve-13213")
        if ($request->filled('username_base')) {
            $baseUsername = Str::slug($request->username_base, '');
        } else {
            $baseUsername = Str::slug($request->first_name, '');
        }
        $suffix = $companyId ? '-' . $companyId : '';
        $candidate = $baseUsername . $suffix;
        // Ensure uniqueness
        $counter = 1;
        while (User::where('username', $candidate)->exists()) {
            $candidate = $baseUsername . $counter . $suffix;
            $counter++;
        }
        $user->username = $candidate;

        if ($request->hasFile('profile_photo')) {
            $user->profile_photo = $request->file('profile_photo')->store('profiles', 'public');
        }

        // Save per-user permission overrides if any were submitted
        $checkPerms = $request->input('permissions', []);
        $radioPerms = array_filter(array_values($request->input('perm_radio', [])));
        $allPerms   = array_values(array_unique(array_filter(array_merge($checkPerms, $radioPerms))));
        if ($request->input('permission_mode') !== 'role' && !in_array($legacyRole, ['state_manager', 'agent'], true)
            && ($request->has('permissions') || $request->has('perm_radio') || $request->boolean('permissions_submitted'))) {
            $user->permissions_override = $allPerms;
        }

        $user->save();
        $verificationStatus = app(\App\Services\EmailVerificationService::class)->sendCode($user);
        $this->syncStateManagerProfile($user);

        ActivityLog::record('users', 'create_user', 'Created user ' . $user->name, [
            'user_id' => Auth::id(),
            'properties' => [
                'created_user_id' => $user->id,
                'created_user_email' => $user->email,
                'created_user_role' => $user->role,
            ],
        ]);
        
        [$message, $flash] = match ($verificationStatus) {
            'disabled' => ['User created. Email verification is disabled, so they can sign in without a code.', 'success'],
            'sent' => ['User created. A six-digit verification code was sent to their email.', 'success'],
            'cooldown' => ['User created. A verification code was sent recently; they should check their email.', 'warning'],
            default => ['User created, but the verification code could not be sent. They can request another code after signing in.', 'error'],
        };

        return redirect()->route($this->usersIndexRoute())->with($flash, $message);
    }

    /**
     * Return a role's permissions as JSON (for AJAX pre-fill in create form)
     */
    public function rolePermissionsJson(\Illuminate\Http\Request $request): \Illuminate\Http\JsonResponse
    {
        $roleName = trim((string) $request->query('role', ''));

        if (!$roleName || !Schema::hasTable('roles') || !Schema::hasTable('role_has_permissions')) {
            return response()->json(['permissions' => []]);
        }

        $role = RoleNames::find($roleName, $this->roleCompanyId());
        $perms = $role ? $role->permissions()->pluck('name')->map('strtolower')->toArray() : [];

        if (!$role) {
            $perms = $this->defaultPermissionsForRole($roleName);
        }

        return response()->json(['permissions' => $perms]);
    }

    /**
     * Show the form for editing a user
     */
    public function edit($id)
    {
        $user = $this->findScopedUser($id);
        $roles = collect($this->getRoles())
            ->push($user->role_display_name)
            ->unique(fn ($role) => RoleNames::key((string) $role))
            ->reject(fn ($role) => RoleNames::key((string) $role) === 'administrator' && !$user->canManageRoles())
            ->sort()
            ->values()
            ->all();
        $countryOptions = PartnerLocationRepository::countryOptions();
        $managerProfile = DeploymentManager::withoutGlobalScopes()->where('user_id', $user->id)->first();
        return view('UserManagement.edit', compact('user', 'roles', 'countryOptions', 'managerProfile'));
    }

    /**
     * Display a single user
     */
    public function show($id)
    {
        $user = $this->findScopedUser($id);
        return view('UserManagement.show', compact('user'));
    }

    /**
     * Update the specified user
     */
    public function update(Request $request, $id)
    {
        $user = $this->findScopedUser($id);
        abort_if($user->isSuperAdmin() && !$this->isCentralAdmin(Auth::user()), 403, 'Only a super admin can edit a super admin account.');

        $request->validate([
            'name'  => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')],
            'role'  => 'required|string|max:255',
            'permissions' => 'nullable|array',
            'permission_mode' => 'nullable|in:role,custom',
            'permissions.*' => 'string|max:255',
            'perm_radio' => 'nullable|array',
            'perm_radio.*' => 'nullable|string|max:255',
            'profile_photo' => 'nullable|file|mimetypes:image/*|max:2048',
            'country'        => 'nullable|string|max:100',
            'state_region'   => 'nullable|string|max:100',
            'local_council'  => 'nullable|string|max:120',
            'state_revenue_target' => 'nullable|numeric|min:0',
            'state_customer_target' => 'nullable|integer|min:0',
        ]);
        
        $user->name = $request->name;
        $user->email = $request->email;
        $selectedRole = $this->resolveSelectedRole($request->role, (int) $user->company_id);
        abort_if($user->isProtectedSuperAdmin() && $selectedRole['legacy'] !== 'super_admin', 403, 'The protected super admin role cannot be changed.');
        if ($selectedRole['legacy'] === 'administrator' && !$user->canManageRoles()) {
            throw ValidationException::withMessages([
                'role' => 'Administrator access is reserved for the business owner. Assign staff a job-specific role instead.',
            ]);
        }

        if ($selectedRole['legacy'] === 'state_manager') {
            if (!$this->isCentralAdmin(Auth::user())) {
                return back()
                    ->withInput()
                    ->with('error', 'Only super admin can create or edit state managers.');
            }

            $request->validate([
                'country' => 'required|string|max:100',
                'state_region' => 'required|string|max:100',
                'local_council' => 'required|string|max:120',
            ]);

            if ($this->stateManagerLocationTaken($request->country, $request->state_region, $user->id)) {
                return back()
                    ->withInput()
                    ->with('error', 'Another state manager already owns this country and state/county.');
            }
        }

        if ($selectedRole['legacy'] === 'agent') {
            $request->validate([
                'country' => 'required|string|max:100',
                'state_region' => 'required|string|max:100',
                'local_council' => 'required|string|max:120',
            ]);
        }

        $user->role = $selectedRole['legacy'];
        $user->role_id = $selectedRole['id'];
        $this->applyUserLocationFields($user, $request);

        if ($selectedRole['legacy'] === 'agent') {
            $user->state_manager_id = $this->findStateManagerForLocation($request->country, $request->state_region)?->user_id;
        }

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        if ($request->hasFile('profile_photo')) {
            if ($user->profile_photo) {
                Storage::disk('public')->delete($user->profile_photo);
            }
            $user->profile_photo = $request->file('profile_photo')->store('profiles', 'public');
        }

        if ($request->input('permission_mode') === 'role' || in_array($selectedRole['legacy'], ['state_manager', 'agent'], true)) {
            $user->permissions_override = null;
        } elseif ($request->has('permissions') || $request->has('perm_radio') || $request->boolean('permissions_submitted')) {
            $user->permissions_override = array_values(array_unique(array_filter(array_merge(
                (array) $request->input('permissions', []),
                array_values((array) $request->input('perm_radio', []))
            ))));
        }

        $user->save();
        $this->syncStateManagerProfile($user);

        ActivityLog::record('users', 'update_user', 'Updated user ' . $user->name, [
            'user_id' => Auth::id(),
            'properties' => [
                'updated_user_id' => $user->id,
                'updated_user_email' => $user->email,
                'updated_user_role' => $user->role,
            ],
        ]);
        
        return redirect()->route($this->usersIndexRoute())
            ->with('success', 'User updated successfully!');
    }

    /**
     * Update user's plan
     */
    public function updatePlan(Request $request, $id)
    {
        $user = User::findOrFail($id);
        
        $request->validate([
            'plan' => 'required|in:Basic,Professional,Enterprise'
        ]);

        if ($user->company) {
            $user->company->update(['plan' => $request->plan]);
        }

        return redirect()->back()->with('success', 'User plan updated successfully!');
    }

    /**
     * Remove the specified user
     */
    public function destroy($id)
    {
        $user = $this->findScopedUser($id);
        $actor = Auth::user();

        if (!$this->canDeleteUser($actor, $user)) {
            return redirect()->back()
                ->with('error', 'You do not have permission to delete this user.');
        }

        if ($user->profile_photo) {
            Storage::disk('public')->delete($user->profile_photo);
        }

        ActivityLog::record('users', 'delete_user', 'Deleted user ' . $user->name, [
            'user_id' => Auth::id(),
            'properties' => [
                'deleted_user_id' => $user->id,
                'deleted_user_email' => $user->email,
            ],
        ]);

        $user->delete();
        
        return redirect()->route($this->usersIndexRoute())
            ->with('success', 'User deleted successfully.');
    }

    /**
     * ACTIVATE A USER - THIS IS WHAT THE "APPROVE" BUTTON CALLS
     */
    public function activate($id)
    {
        DB::beginTransaction();
        
        try {
            // Find the deployment manager record
            $deploymentManager = DeploymentManager::findOrFail($id);
            
            // Update deployment manager status
            $deploymentManager->update([
                'status' => 'active'
            ]);

            // Update the associated user
            if ($deploymentManager->user) {
                $deploymentManager->user->update([
                    'status' => 'active',
                    'is_verified' => 1,
                    'email_verified_at' => now()
                ]);

                ActivityLog::record('users', 'activate_user', 'Activated user ' . $deploymentManager->user->name, [
                    'user_id' => Auth::id(),
                    'company_id' => $deploymentManager->user->company_id,
                    'properties' => [
                        'activated_user_id' => $deploymentManager->user->id,
                        'deployment_manager_id' => $deploymentManager->id,
                    ],
                ]);
            }

            DB::commit();

            return redirect()->back()->with('success', 'User activated and approved successfully!');
            
        } catch (\Exception $e) {
            DB::rollBack();
            
            return redirect()->back()->with('error', 'Failed to activate user: ' . $e->getMessage());
        }
    }

    /**
     * DEACTIVATE A USER
     */
    public function deactivate($id)
    {
        DB::beginTransaction();
        
        try {
            $deploymentManager = DeploymentManager::findOrFail($id);
            
            $deploymentManager->update([
                'status' => 'inactive'
            ]);

            if ($deploymentManager->user) {
                $deploymentManager->user->update([
                    'status' => 'inactive'
                ]);

                ActivityLog::record('users', 'deactivate_user', 'Deactivated user ' . $deploymentManager->user->name, [
                    'user_id' => Auth::id(),
                    'company_id' => $deploymentManager->user->company_id,
                    'properties' => [
                        'deactivated_user_id' => $deploymentManager->user->id,
                        'deployment_manager_id' => $deploymentManager->id,
                    ],
                ]);
            }

            DB::commit();

            return redirect()->back()->with('success', 'User has been deactivated successfully.');
            
        } catch (\Exception $e) {
            DB::rollBack();
            
            return redirect()->back()->with('error', 'Failed to deactivate user: ' . $e->getMessage());
        }
    }

    /**
     * Export users list
     */
    public function exportUsers()
    {
        $users = $this->scopedUsersQuery()->orderBy('created_at', 'desc')->get();
        
        $filename = 'users_export_' . date('Y-m-d') . '.csv';
        
        $headers = [
            "Content-type" => "text/csv",
            "Content-Disposition" => "attachment; filename=$filename",
            "Pragma" => "no-cache",
            "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
            "Expires" => "0"
        ];

        $columns = ['ID', 'Name', 'Email', 'Role', 'Status', 'Verified', 'Created At'];

        $callback = function() use($users, $columns) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $columns);

            foreach ($users as $user) {
                fputcsv($file, [
                    $user->id,
                    $user->name,
                    $user->email,
                    $user->role,
                    $user->status ?? 'active',
                    $user->is_verified ? 'Yes' : 'No',
                    $user->created_at,
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Display activity log for a user
     */
    public function activityLog($id)
    {
        $user = $this->findScopedUser($id);
        return view('UserManagement.activity', compact('user'));
    }

    /**
     * Handle Profile Image Updates (Avatar & Cover)
     */
    public function updateProfileVisuals(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'profile_photo' => 'nullable|file|mimetypes:image/*|max:2048',
            'cover_photo'   => 'nullable|file|mimetypes:image/*|max:5120'
        ]);

        if ($request->hasFile('profile_photo')) {
            if ($user->profile_photo) {
                Storage::disk('public')->delete($user->profile_photo);
            }
            $user->profile_photo = $request->file('profile_photo')->store('profiles', 'public');
        }

        if ($request->hasFile('cover_photo')) {
            if ($user->cover_photo) {
                Storage::disk('public')->delete($user->cover_photo);
            }
            $user->cover_photo = $request->file('cover_photo')->store('covers', 'public');
        }

        $user->save();
        return redirect()->back()->with('success', 'Profile visuals updated!');
    }

    /**
     * Display the Real-time Map Dashboard
     */
    public function showRealtimeMap()
    {
        $messages = [
            [
                'Name' => 'Alexander Brooke',
                'Content' => 'New invoice generated for order #8821',
                'Time' => '2 mins ago',
                'Class' => 'unread',
                'Status' => 'online',
                'lat' => 6.5244,
                'lng' => 3.3792,
                'HasAttachment' => true
            ],
            [
                'Name' => 'Sophia Chen',
                'Content' => 'Payment received via Stripe Connect',
                'Time' => '1 hour ago',
                'Class' => 'read',
                'Status' => 'offline',
                'lat' => 40.7128,
                'lng' => -74.0060,
                'HasAttachment' => false
            ],
            [
                'Name' => 'Marcus Hertz',
                'Content' => 'System Alert: Storage limit reaching 90%',
                'Time' => 'Just now',
                'Class' => 'unread',
                'Status' => 'online',
                'lat' => 52.5200,
                'lng' => 13.4050,
                'HasAttachment' => false
            ]
        ];

        return view('realtime-map-inbox', compact('messages'));
    }

    /**
     * Helper: Get available roles
     */
    private function getRoles()
    {
        if (Schema::hasTable('roles')) {
            $rolesFromTable = Role::inWorkspace($this->roleCompanyId())
                ->orderBy('name')
                ->pluck('name')
                ->filter()
                ->values()
                ->all();

            if (!empty($rolesFromTable)) {
                return collect($this->defaultRoleOptions())
                    ->merge($rolesFromTable)
                    ->unique(fn ($role) => strtolower(str_replace([' ', '-'], '_', (string) $role)))
                    ->sort()
                    ->values()
                    ->all();
            }
        }

        return $this->defaultRoleOptions();
    }

    private function defaultRoleOptions(): array
    {
        return [
            'Administrator',
            'State Manager',
            'Agent',
            'Finance Manager',
            'Store Manager',
            'Sales Manager',
            'Account Officer',
            'Cashier',
        ];
    }

    private function defaultPermissionsForRole(string $roleName): array
    {
        $allPerms = $this->createFormPermissionNames();

        return array_values(match (strtolower(trim($roleName))) {
            'administrator', 'admin' => $allPerms,
            'finance manager' => array_filter($allPerms, fn ($p) => str_starts_with($p, 'finance.')
                || str_starts_with($p, 'accounting.')
                || str_starts_with($p, 'payment_summary.')
                || str_starts_with($p, 'reports.')
                || str_starts_with($p, 'tax.')
                || str_starts_with($p, 'budgets.')
                || str_starts_with($p, 'expense_claims.')
                || $p === 'dashboard.overview.view'),
            'store manager' => array_filter($allPerms, fn ($p) => str_starts_with($p, 'inventory.')
                || str_starts_with($p, 'vendors.')
                || str_starts_with($p, 'purchases.')
                || str_starts_with($p, 'purchase_orders.')
                || str_starts_with($p, 'reports.')
                || str_starts_with($p, 'branches.')
                || $p === 'dashboard.overview.view'),
            'sales manager' => array_filter($allPerms, fn ($p) => str_starts_with($p, 'sales.')
                || str_starts_with($p, 'customers.')
                || str_starts_with($p, 'estimates.')
                || str_starts_with($p, 'recurring_invoices.')
                || str_starts_with($p, 'collections_hub.')
                || str_starts_with($p, 'follow_ups.')
                || str_starts_with($p, 'reports.')
                || $p === 'dashboard.overview.view'),
            'account officer', 'accountant' => array_filter($allPerms, fn ($p) => str_starts_with($p, 'finance.')
                || str_starts_with($p, 'accounting.')
                || str_starts_with($p, 'payment_summary.')
                || str_starts_with($p, 'reports.')
                || $p === 'dashboard.overview.view'),
            'cashier' => array_filter($allPerms, fn ($p) => in_array($p, [
                'dashboard.overview.view',
                'sales.pos.view',
                'sales.pos.create',
                'sales.invoices.view_own',
                'customers.customers.view_own',
                'customers.customers.create',
                'finance.payments.view',
                'finance.payments.create',
            ], true)),
            default => [],
        });
    }

    private function createFormPermissionNames(): array
    {
        return [
            'dashboard.overview.view',
            'user_management.users.view', 'user_management.users.create', 'user_management.users.edit', 'user_management.users.delete',
            'roles.roles.view', 'roles.roles.create', 'roles.roles.edit', 'roles.roles.delete',
            'customers.customers.view_all', 'customers.customers.view_own', 'customers.customers.view_no_sell_1month', 'customers.customers.view_no_sell_3months', 'customers.customers.view_no_sell_6months', 'customers.customers.view_no_sell_1year', 'customers.customers.view_irrespective', 'customers.customers.create', 'customers.customers.edit', 'customers.customers.delete',
            'sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.create', 'sales.invoices.edit', 'sales.invoices.delete',
            'sales.pos.view', 'sales.pos.create',
            'sales.quotations.view_all', 'sales.quotations.view_own', 'sales.quotations.create', 'sales.quotations.edit', 'sales.quotations.delete',
            'estimates.estimates.view', 'estimates.estimates.create', 'estimates.estimates.edit', 'estimates.estimates.delete',
            'recurring_invoices.recurring_invoices.view', 'recurring_invoices.recurring_invoices.create', 'recurring_invoices.recurring_invoices.edit', 'recurring_invoices.recurring_invoices.delete',
            'follow_ups.follow_ups.view', 'follow_ups.follow_ups.create', 'follow_ups.follow_ups.edit', 'follow_ups.follow_ups.delete',
            'collections_hub.collections_hub.view', 'collections_hub.collections_hub.create', 'collections_hub.collections_hub.edit',
            'vendors.vendors.view_all', 'vendors.vendors.view_own', 'vendors.vendors.create', 'vendors.vendors.edit', 'vendors.vendors.delete',
            'purchases.purchases.view_all', 'purchases.purchases.view_own', 'purchases.purchases.create', 'purchases.purchases.edit', 'purchases.purchases.delete', 'purchases.purchases.add_payment', 'purchases.purchases.edit_payment', 'purchases.purchases.delete_payment',
            'purchase_orders.purchase_orders.view', 'purchase_orders.purchase_orders.create', 'purchase_orders.purchase_orders.edit', 'purchase_orders.purchase_orders.delete',
            'inventory.products.view', 'inventory.products.create', 'inventory.products.edit', 'inventory.products.delete', 'inventory.products.add_opening_stock', 'inventory.products.view_purchase_price',
            'inventory.stock.view', 'inventory.stock.edit', 'inventory.categories.view', 'inventory.categories.create', 'inventory.categories.edit', 'inventory.categories.delete',
            'finance.expenses.view', 'finance.expenses.create', 'finance.expenses.edit', 'finance.expenses.delete',
            'finance.payments.view', 'finance.payments.create', 'finance.payments.edit',
            'accounting.chart_of_accounts.view', 'accounting.chart_of_accounts.create', 'accounting.chart_of_accounts.edit', 'accounting.chart_of_accounts.delete', 'accounting.bank_reconciliation.view', 'accounting.bank_reconciliation.edit', 'accounting.manual_journal.view', 'accounting.manual_journal.create', 'accounting.manual_journal.edit', 'accounting.manual_journal.delete',
            'recurring_transactions.recurring_transactions.view', 'recurring_transactions.recurring_transactions.create', 'recurring_transactions.recurring_transactions.edit', 'recurring_transactions.recurring_transactions.delete',
            'payment_summary.payment_summary.view',
            'budgets.budgets.view', 'budgets.budgets.create', 'budgets.budgets.edit', 'budgets.budgets.delete',
            'fixed_assets.fixed_assets.view', 'fixed_assets.fixed_assets.create', 'fixed_assets.fixed_assets.edit', 'fixed_assets.fixed_assets.delete',
            'expense_claims.expense_claims.view', 'expense_claims.expense_claims.create', 'expense_claims.expense_claims.edit', 'expense_claims.expense_claims.delete',
            'payroll.payroll.view', 'payroll.payroll.create', 'payroll.payroll.edit',
            'projects.projects.view', 'projects.projects.create', 'projects.projects.edit', 'projects.projects.delete',
            'tax.filings.view', 'tax.filings.create', 'tax.filings.edit',
            'hotel.frontdesk.manage', 'hotel.cashier.manage', 'hotel.housekeeping.manage', 'hotel.maintenance.manage', 'hotel.night_audit.manage', 'hotel.commercial.manage',
            'approval_queue.approval_queue.view', 'approval_queue.approval_queue.edit',
            'period_close.period_close.view', 'period_close.period_close.execute',
            'activity_log.activity_log.view',
            'reports.reports.view',
            'branches.branches.view', 'branches.branches.create', 'branches.branches.edit', 'branches.branches.delete',
            'settings.settings.view', 'settings.settings.edit',
            'applications.chat.view', 'applications.calendar.view', 'applications.messages.view',
        ];
    }

    private function roleCompanyId(): int
    {
        return request()->routeIs('super_admin.*') ? 0 : $this->workspaceCompanyIdForActor(Auth::user());
    }

    private function resolveSelectedRole(?string $roleName, ?int $companyId = null): array
    {
        $roleName = trim((string) $roleName);
        $role = RoleNames::find($roleName, $companyId ?? $this->roleCompanyId());
        $key = RoleNames::key($role?->name ?? $roleName);
        $defaultKeys = array_map(fn ($name) => RoleNames::key($name), array_merge($this->defaultRoleOptions(), ['super_admin', 'user', 'editor', 'manager']));
        if (!$role && !in_array($key, $defaultKeys, true)) {
            throw ValidationException::withMessages(['role' => 'Select an existing role. Create the custom role before assigning it.']);
        }
        if ($key === 'super_admin' && !$this->isCentralAdmin(Auth::user())) {
            abort(403, 'Only a super admin can assign the super admin role.');
        }
        return ['id' => $role?->id, 'legacy' => $key, 'display' => $role?->name ?? Str::title(str_replace('_', ' ', $roleName))];
    }

    private function legacyRoleKey(?string $roleName): ?string
    {
        return RoleNames::key($roleName);
    }

    private function usersIndexRoute(): string
    {
        if (request()->routeIs('super_admin.*') && app('router')->has('super_admin.users.index')) {
            return 'super_admin.users.index';
        }

        return 'users.index';
    }

    private function workspaceCompanyIdForActor(?User $actor): int
    {
        return (int) (
            session('current_tenant_id')
            ?? $actor?->company_id
            ?? 0
        );
    }

    private function shouldCreatePlatformUser(?User $actor, ?string $legacyRole): bool
    {
        if (!$this->isCentralAdmin($actor)) {
            return false;
        }

        if (session('workspace_context') === 'business' && $this->workspaceCompanyIdForActor($actor) > 0) {
            return false;
        }

        return in_array($legacyRole, ['super_admin', 'state_manager', 'agent'], true)
            && session('workspace_context') !== 'business';
    }

    private function isCentralAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isSuperAdmin()
            || strtolower((string) $user->email) === 'donvictorlive@gmail.com';
    }

    private function canDeleteUser(?User $actor, User $target): bool
    {
        if (!$actor || (int) $actor->id === (int) $target->id) {
            return false;
        }

        if (method_exists($target, 'isProtectedSuperAdmin') && $target->isProtectedSuperAdmin()) {
            return false;
        }

        if (!$actor->hasRole('administrator') && !$this->isCentralAdmin($actor)) {
            return false;
        }

        if ($this->isCentralAdmin($actor)) {
            return true;
        }

        return (int) ($actor->company_id ?? session('current_tenant_id') ?? 0) > 0
            && (int) ($actor->company_id ?? session('current_tenant_id') ?? 0) === (int) ($target->company_id ?? 0);
    }

    private function syncStateManagerProfile(User $user): void
    {
        if (!Schema::hasTable('deployment_managers')) {
            return;
        }

        if ($user->hasRole('state_manager')) {
            $payload = array_filter([
                'business_name' => $user->name,
                'phone' => Schema::hasColumn('users', 'phone') ? ($user->phone ?? null) : null,
                'status' => 'active',
                'deployment_limit' => 100,
                'country' => Schema::hasColumn('deployment_managers', 'country') ? ($user->country ?? null) : null,
                'state_region' => Schema::hasColumn('deployment_managers', 'state_region') ? ($user->state_region ?? null) : null,
                'local_council' => Schema::hasColumn('deployment_managers', 'local_council') ? ($user->local_council ?? null) : null,
                'state_revenue_target' => Schema::hasColumn('deployment_managers', 'state_revenue_target') ? request('state_revenue_target') : null,
                'state_customer_target' => Schema::hasColumn('deployment_managers', 'state_customer_target') ? request('state_customer_target') : null,
                'commission_rate' => Schema::hasColumn('deployment_managers', 'commission_rate') ? 35.00 : null,
                'auto_payout_enabled' => Schema::hasColumn('deployment_managers', 'auto_payout_enabled') ? 1 : null,
            ], fn ($value) => $value !== null);

            DeploymentManager::withoutGlobalScopes()->updateOrCreate(
                ['user_id' => $user->id],
                $payload
            );

            return;
        }

        DeploymentManager::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'suspended']);
    }

    private function applyUserLocationFields(User $user, Request $request): void
    {
        foreach (['phone', 'country', 'state_region', 'local_council'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                $user->{$column} = $request->filled($column) ? trim((string) $request->input($column)) : null;
            }
        }
    }

    private function stateManagerLocationTaken(?string $country, ?string $stateRegion, ?int $exceptUserId = null): bool
    {
        if (!Schema::hasTable('deployment_managers')
            || !Schema::hasColumn('deployment_managers', 'country')
            || !Schema::hasColumn('deployment_managers', 'state_region')) {
            return false;
        }

        $country = strtolower(trim((string) $country));
        $stateRegion = strtolower(trim((string) $stateRegion));

        if ($country === '' || $stateRegion === '') {
            return false;
        }

        return DeploymentManager::withoutGlobalScopes()
            ->when($exceptUserId, fn ($query) => $query->where('user_id', '!=', $exceptUserId))
            ->whereRaw('LOWER(country) = ?', [$country])
            ->whereRaw('LOWER(state_region) = ?', [$stateRegion])
            ->whereIn(DB::raw("LOWER(COALESCE(status, ''))"), ['active', 'pending', 'pending_info'])
            ->exists();
    }

    private function findStateManagerForLocation(?string $country, ?string $stateRegion): ?DeploymentManager
    {
        if (!Schema::hasTable('deployment_managers')
            || !Schema::hasColumn('deployment_managers', 'country')
            || !Schema::hasColumn('deployment_managers', 'state_region')) {
            return null;
        }

        $country = strtolower(trim((string) $country));
        $stateRegion = strtolower(trim((string) $stateRegion));

        if ($country === '' || $stateRegion === '') {
            return null;
        }

        return DeploymentManager::withoutGlobalScopes()
            ->whereRaw('LOWER(country) = ?', [$country])
            ->whereRaw('LOWER(state_region) = ?', [$stateRegion])
            ->whereRaw("LOWER(COALESCE(status, '')) = ?", ['active'])
            ->first();
    }

}
