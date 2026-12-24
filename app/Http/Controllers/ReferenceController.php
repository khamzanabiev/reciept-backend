<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccessService;
use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ReferenceController extends Controller
{
    public function __construct(
        private readonly ApiRecordStore $records,
        private readonly AccessService $access,
    ) {}

    public function index(Request $request, string $kind): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');

        return response()->json($this->records->all($kind));
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->records->nextId($kind);
        $this->records->insert($kind, $data);

        return response()->json($data, 201);
    }

    public function update(Request $request, string $kind, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        foreach ($this->records->all($kind) as $record) {
            if ($record['id'] === $id) {
                $found = array_merge($record, $request->all());
                $found['id'] = $id;
                $this->records->replace($kind, $found);

                return response()->json($found);
            }
        }

        return response()->json(['message' => 'Не найдено'], 404);
    }

    public function destroy(Request $request, string $kind, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        $this->records->delete($kind, $id);

        return response()->json(null);
    }

    public function employees(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');

        return response()->json(User::query()->get()->map(fn (User $user) => $this->access->employee($user)));
    }

    public function storeEmployee(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        $data = $request->validate([
            'name' => 'required|string',
            'role' => 'required|string',
            'pin' => 'required|string',
            'active' => 'boolean',
            'stationId' => 'nullable|integer',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['pin'].'@r-checker.local',
            'password' => Hash::make(Str::random()),
            'pin' => $data['pin'],
            'role' => $data['role'],
            'active' => $data['active'] ?? true,
            'rights' => $this->access->rightsForRole($data['role']),
            'station_id' => $data['stationId'] ?? null,
        ]);

        return response()->json($this->access->employee($user), 201);
    }

    public function updateEmployee(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        $user = User::find($id);
        if (! $user) {
            return response()->json(['message' => 'Сотрудник не найден'], 404);
        }

        $data = $request->all();
        foreach (['name', 'role', 'pin', 'active', 'stationId'] as $field) {
            if (array_key_exists($field, $data)) {
                $column = $field === 'stationId' ? 'station_id' : $field;
                $user->{$column} = $data[$field];
            }
        }
        if (array_key_exists('role', $data)) {
            $user->rights = $this->access->rightsForRole((string) $data['role']);
        }
        $user->save();

        return response()->json($this->access->employee($user));
    }

    public function roles(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');

        return response()->json([
            ['id' => 'waiter', 'name' => 'Официант', 'rights' => ['order.create', 'line.delete', 'precheck.print']],
            ['id' => 'cashier', 'name' => 'Кассир', 'rights' => ['pay', 'order.void', 'precheck.print']],
            ['id' => 'manager', 'name' => 'Менеджер', 'rights' => AccessService::RIGHTS],
            ['id' => 'owner', 'name' => 'Владелец', 'rights' => AccessService::RIGHTS],
            ['id' => 'cook', 'name' => 'Повар', 'rights' => ['kitchen']],
            ['id' => 'courier', 'name' => 'Курьер', 'rights' => ['delivery.courier']],
            ['id' => 'storekeeper', 'name' => 'Кладовщик', 'rights' => ['warehouse.view', 'warehouse.edit']],
        ]);
    }

    public function updateRole(Request $request, string $id): JsonResponse
    {
        $this->access->requireRight($request, 'refs.edit');
        $roles = $this->roles($request)->getData(true);

        foreach ($roles as &$role) {
            if ($role['id'] === $id) {
                $role['rights'] = $request->input('rights', []);

                return response()->json($role);
            }
        }

        return response()->json(['message' => 'Роль не найдена'], 404);
    }
}
