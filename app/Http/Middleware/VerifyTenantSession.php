<?php

namespace App\Http\Middleware;

use App\Support\ActiveBranchResolver;
use App\Support\BusinessWorkspaceResolver;
use App\Support\SchemaColumnCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class VerifyTenantSession
{
    public function __construct(private readonly BusinessWorkspaceResolver $workspaceResolver) {}

    public function handle(Request $request, Closure $next)
    {
        if (Auth::check()) {
            $user = Auth::user();
            $sessionTenantId = (int) session('current_tenant_id', 0);
            $isSuperAdmin = $user->isSuperAdmin();

            if ($isSuperAdmin && session('workspace_context') === 'platform') {
                $this->workspaceResolver->clearContext($user);
                return $next($request);
            }

            $hasCompaniesTable = app(SchemaColumnCache::class)->hasTable('companies');
            $accessibleCompanies = $hasCompaniesTable
                ? $this->workspaceResolver->accessibleCompanies($user)
                : null;

            if ($sessionTenantId > 0 && ! $this->workspaceResolver->canAccess($user, $sessionTenantId, $accessibleCompanies)) {
                $this->workspaceResolver->clearContext($user);
                $sessionTenantId = 0;
            }

            $activeCompanyId = $this->workspaceResolver->activeCompanyId($user, $accessibleCompanies);
            $company = $accessibleCompanies?->firstWhere('id', $activeCompanyId);
            if ($company) {
                if ($sessionTenantId !== $activeCompanyId) {
                    $this->workspaceResolver->activate($user, $company, $accessibleCompanies);
                } else {
                    // Refresh both identity and label, including an already-loaded Eloquent relation.
                    $this->workspaceResolver->bindCompany($user, $company);
                }
            } elseif ($activeCompanyId > 0 && ! $hasCompaniesTable) {
                // Support installations that still use legacy user-company assignments.
                session(['current_tenant_id' => $activeCompanyId]);
                $user->setAttribute('company_id', $activeCompanyId);
                $user->unsetRelation('company');
            } else {
                $this->workspaceResolver->clearContext($user);
            }

            app(ActiveBranchResolver::class)->ensureSession($user);
        }

        return $next($request);
    }
}
