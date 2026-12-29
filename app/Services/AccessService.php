<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class AccessService
{
    public const RIGHTS = [
        'order.create', 'order.any', 'line.delete', 'line.deletePrinted', 'precheck.print',
        'precheck.cancel', 'pay', 'kitchen', 'reports', 'shift', 'shift.manage',
        'shift.closeGeneral', 'shift.closeCash', 'shift.closeWithOpen', 'discount.apply',
        'markup.apply', 'order.split', 'order.move', 'order.void', 'expenses',
        'warehouse.view', 'warehouse.edit', 'delivery.manage', 'delivery.courier',
        'refs.edit', 'stoplist.edit',
    ];

    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function employee(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'pin' => $user->pin,
            'rights' => $user->rights ?? $this->rightsForRole($user->role),
            'stationId' => $user->station_id,
            'active' => $user->active,
        ];
    }

    public function rightsForRole(string $role): array
    {
        return match ($role) {
            'owner', 'manager' => self::RIGHTS,
            'cashier' => ['pay', 'order.void', 'precheck.print'],
            'cook' => ['kitchen'],
            'courier' => ['delivery.courier'],
            'storekeeper' => ['warehouse.view', 'warehouse.edit'],
            default => ['order.create', 'line.delete', 'precheck.print'],
        };
    }

    public function hasRight(User $user, string $right): bool
    {
        $rights = $user->rights ?? $this->rightsForRole($user->role);

        return $user->role === 'owner' || in_array($right, $rights, true);
    }

    public function requireRight(Request $request, string $right): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Не вошёл');
        }

        $rights = $user->rights ?? $this->rightsForRole($user->role);
        if ($user->role !== 'owner' && ! in_array($right, $rights, true)) {
            abort(403, 'Нет права');
        }
    }

    public function requireAnyRight(Request $request, array $rights): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Не вошёл');
        }

        $owned = $user->rights ?? $this->rightsForRole($user->role);
        if ($user->role !== 'owner' && ! array_intersect($rights, $owned)) {
            abort(403, 'Нет права');
        }
    }
}
