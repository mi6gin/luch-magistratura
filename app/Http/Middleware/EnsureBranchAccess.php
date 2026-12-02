<?php

namespace App\Http\Middleware;

use App\Services\BranchContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBranchAccess
{
    public function __construct(private readonly BranchContext $branches) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $explicitBranch = $request->headers->has('X-Branch-ID') || $request->query->has('branch_id');
        if ($user && ! $user->is_admin && ! $explicitBranch) {
            $branch = $user->branches()->where('branches.active', true)->orderBy('branches.id')->first();
            abort_if($branch === null, 403, 'Нет доступных активных филиалов.');
            $this->branches->set($branch);
        }
        abort_unless($user && $user->canUseBranch($this->branches->id()), 403, 'Нет доступа к выбранному филиалу.');
        if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $role = $user->roleForBranch($this->branches->id());
            $purchaserAction = $request->is('api/purchase-plan/export');
            $analyticalAction = $request->is('api/simulate') || $request->is('api/generate-report');
            $personalAction = $request->is('api/account/password');
            abort_if(
                ! $personalAction
                && ! $analyticalAction
                && ($role === 'viewer' || ($role === 'purchaser' && ! $purchaserAction)),
                403,
                'Недостаточно прав для изменения данных.',
            );
        }

        return $next($request);
    }
}
