<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Static module entry only; domain reads and commands retain their Employee/Policy guards. */
final class RmaPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $user->unsetRelation('permissions')->unsetRelation('roles');
        $permissions = [
            'viewCases' => 'repair-requests.view',
            'openCase' => 'repair-requests.create',
            'viewOrders' => 'repair-orders.view',
            'warranty' => 'repair-orders.warranty',
        ];
        abort_unless($user->canAny(array_values($permissions)), 403);
        $capabilities = array_map(fn (string $permission): bool => $user->can($permission), $permissions);

        return Inertia::render('Admin/Rma/Index', ['capabilities' => $capabilities]);
    }
}
