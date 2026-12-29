<?php

namespace App\Services;

use App\Models\User;
use App\Services\Pos\PosDb;
use Illuminate\Http\Request;

class AccessService
{
    public const RIGHTS = [
        'order.create', 'order.any', 'line.delete', 'line.deletePrinted', 'precheck.print',
        'precheck.cancel', 'pay', 'kitchen', 'reports', 'shift', 'shift.manage',
        'discount.apply', 'order.split', 'order.move', 'expenses',
        'warehouse.view', 'warehouse.edit', 'delivery.manage', 'delivery.courier',
        'shift.closeGeneral', 'shift.closeCash', 'shift.closeWithOpen', 'markup.apply',
        'refs.edit', 'stoplist.edit', 'order.void',
    ];

    /**
     * Employee as the frontend sees it after login. The PIN never leaves the server.
     *
     * @return array<string, mixed>
     */
    public function employee(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'rights' => $this->rightsOf($user),
            'stationId' => $user->station_id,
        ];
    }

    /**
     * @return list<string>
     */
    public function rightsOf(User $user): array
    {
        if ($user->role === 'owner') {
            return self::RIGHTS;
        }
        if (is_array($user->rights)) {
            return array_values($user->rights);
        }

        return $this->roleRights((string) $user->role);
    }

    /**
     * Rights of a role from the editable roles reference.
     *
     * @return list<string>
     */
    public function roleRights(string $role): array
    {
        if ($role === 'owner') {
            return self::RIGHTS;
        }
        $found = app(PosDb::class)->find('roles', $role);

        return $found ? array_values($found->rights) : [];
    }

    public function hasRight(User $user, string $right): bool
    {
        return in_array($right, $this->rightsOf($user), true);
    }

    public function requireRight(Request $request, string $right): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Войдите в систему');
        }
        if (! $this->hasRight($user, $right)) {
            abort(403, 'Нет права: '.$right);
        }
    }
}
