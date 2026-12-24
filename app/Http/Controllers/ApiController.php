<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ApiController extends Controller
{
    private const RIGHTS = [
        'order.create', 'order.any', 'line.delete', 'line.deletePrinted', 'precheck.print',
        'precheck.cancel', 'pay', 'kitchen', 'reports', 'shift', 'shift.manage',
        'shift.closeGeneral', 'shift.closeCash', 'shift.closeWithOpen', 'discount.apply',
        'markup.apply', 'order.split', 'order.move', 'order.void', 'expenses',
        'warehouse.view', 'warehouse.edit', 'delivery.manage', 'delivery.courier',
        'refs.edit', 'stoplist.edit',
    ];

    public function pin(Request $request): JsonResponse
    {
        $pin = (string) $request->input('pin');
        $user = User::where('pin', $pin)->where('active', true)->first();
        if (! $user) {
            return $this->error('Неверный PIN', 401);
        }

        $token = $user->createToken('r-checker')->plainTextToken;

        return response()->json([
            'token' => $token,
            'employee' => $this->employee($user),
        ]);
    }

    public function menu(): JsonResponse
    {
        $this->seed();

        return response()->json([
            'categories' => $this->records('categories'),
            'dishes' => $this->records('dishes'),
            'modifierGroups' => $this->records('modifierGroups'),
        ]);
    }

    public function deleteReasons(): JsonResponse
    {
        return response()->json($this->records('deleteReasons'));
    }

    public function payTypes(): JsonResponse
    {
        return response()->json($this->records('payTypes'));
    }

    public function discounts(): JsonResponse
    {
        return response()->json($this->records('discounts'));
    }

    public function markups(): JsonResponse
    {
        return response()->json($this->records('markups'));
    }

    public function taxes(): JsonResponse
    {
        return response()->json($this->records('taxes'));
    }

    public function printers(): JsonResponse
    {
        return response()->json($this->records('printers'));
    }

    public function stations(): JsonResponse
    {
        return response()->json($this->records('kitchenStations'));
    }

    public function halls(): JsonResponse
    {
        return response()->json($this->records('halls'));
    }

    public function stoplist(Request $request): JsonResponse
    {
        $dishes = $this->records('dishes');
        $result = array_map(fn (array $dish) => [
            'dishId' => $dish['id'], 'name' => $dish['name'], 'categoryId' => $dish['categoryId'] ?? null,
            'stop' => (bool) ($dish['stop'] ?? false), 'remaining' => $dish['remaining'] ?? null,
        ], $dishes);

        return response()->json($result);
    }

    public function updateStoplist(Request $request, int $dishId): JsonResponse
    {
        $this->requireRight($request, 'stoplist.edit');
        $dishes = $this->records('dishes');
        foreach ($dishes as &$dish) {
            if ($dish['id'] === $dishId) {
                $dish['stop'] = (bool) $request->boolean('stop');
                $dish['remaining'] = $request->input('remaining');
                $this->replaceRecord('dishes', $dish);

                return response()->json($dish);
            }
        }

        return $this->error('Блюдо не найдено', 404);
    }

    public function refsIndex(Request $request, string $kind): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');

        return response()->json($this->records($kind));
    }

    public function refsStore(Request $request, string $kind): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->nextRecordId($kind);
        $this->putRecord($kind, $data);

        return response()->json($data, 201);
    }

    public function refsUpdate(Request $request, string $kind, int $id): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $data = $request->all();
        $found = null;
        foreach ($this->records($kind) as $record) {
            if ($record['id'] === $id) {
                $found = array_merge($record, $data);
                $found['id'] = $id;
                $this->replaceRecord($kind, $found);
                break;
            }
        }

        return $found ? response()->json($found) : $this->error('Не найдено', 404);
    }

    public function refsDestroy(Request $request, string $kind, int $id): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        DB::table('api_records')->where('kind', $kind)->whereJsonContains('data', ['id' => $id])->delete();

        return response()->json(null, 200);
    }

    public function employees(Request $request): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $employees = User::query()->get()->map(fn (User $user) => $this->employee($user));

        return response()->json($employees);
    }

    public function employeeStore(Request $request): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $data = $request->validate(['name' => 'required|string', 'role' => 'required|string', 'pin' => 'required|string', 'active' => 'boolean', 'stationId' => 'nullable|integer']);
        $user = User::create([
            'name' => $data['name'], 'email' => $data['pin'].'@r-checker.local', 'password' => Hash::make(Str::random()),
            'pin' => $data['pin'], 'role' => $data['role'], 'active' => $data['active'] ?? true,
            'rights' => $this->roleRights($data['role']), 'station_id' => $data['stationId'] ?? null,
        ]);

        return response()->json($this->employee($user), 201);
    }

    public function employeeUpdate(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $user = User::find($id);
        if (! $user) {
            return $this->error('Сотрудник не найден', 404);
        }
        $data = $request->all();
        foreach (['name', 'role', 'pin', 'active', 'stationId'] as $field) {
            if (array_key_exists($field, $data)) {
                $column = $field === 'stationId' ? 'station_id' : $field;
                $user->{$column} = $data[$field];
            }
        }
        if (array_key_exists('role', $data)) {
            $user->rights = $this->roleRights((string) $data['role']);
        }
        $user->save();

        return response()->json($this->employee($user));
    }

    public function roles(Request $request): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $roles = [
            ['id' => 'waiter', 'name' => 'Официант', 'rights' => ['order.create', 'line.delete', 'precheck.print']],
            ['id' => 'cashier', 'name' => 'Кассир', 'rights' => ['pay', 'order.void', 'precheck.print']],
            ['id' => 'manager', 'name' => 'Менеджер', 'rights' => self::RIGHTS],
            ['id' => 'owner', 'name' => 'Владелец', 'rights' => self::RIGHTS],
            ['id' => 'cook', 'name' => 'Повар', 'rights' => ['kitchen']],
            ['id' => 'courier', 'name' => 'Курьер', 'rights' => ['delivery.courier']],
            ['id' => 'storekeeper', 'name' => 'Кладовщик', 'rights' => ['warehouse.view', 'warehouse.edit']],
        ];

        return response()->json($roles);
    }

    public function roleUpdate(Request $request, string $id): JsonResponse
    {
        $this->requireRight($request, 'refs.edit');
        $roles = $this->roles($request)->getData(true);
        foreach ($roles as &$role) {
            if ($role['id'] === $id) {
                $role['rights'] = $request->input('rights', []);

                return response()->json($role);
            }
        }

        return $this->error('Роль не найдена', 404);
    }

    public function orders(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'open');
        $query = DB::table('api_orders');
        if ($status === 'closed') {
            $this->requireAnyRight($request, ['pay', 'order.void']);
        }
        $rows = $query->when($status !== '', fn ($q) => $q->where('status', $status))->orderByDesc('id')->get();

        return response()->json($rows->map(fn ($row) => json_decode($row->data, true))->values());
    }

    public function orderStore(Request $request): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $data = $request->validate(['tableId' => 'nullable|integer', 'guests' => 'nullable|integer', 'dining' => 'nullable|string']);
        $order = $this->newOrder($request->user(), $data);
        $id = DB::table('api_orders')->insertGetId(['status' => 'open', 'data' => json_encode($order), 'created_at' => now(), 'updated_at' => now()]);
        $order['id'] = $id;
        $order['number'] = $id;
        DB::table('api_orders')->where('id', $id)->update(['data' => json_encode($order)]);

        return response()->json($order, 201);
    }

    public function orderShow(int $id): JsonResponse
    {
        $row = DB::table('api_orders')->find($id);

        return $row ? response()->json(json_decode($row->data, true)) : $this->error('Заказ не найден', 404);
    }

    public function orderUpdate(Request $request, int $id): JsonResponse
    {
        $this->requireAnyRight($request, ['order.move', 'order.any']);
        $order = $this->loadOrder($id);
        foreach (['tableId', 'guests', 'waiterId'] as $field) {
            if ($request->has($field)) {
                $order[$field] = $request->input($field);
            }
        }

        return $this->saveAndReturnOrder($id, $order);
    }

    public function orderLineStore(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        $data = $request->validate(['dishId' => 'required|integer', 'qty' => 'required|numeric', 'modifiers' => 'nullable|array', 'course' => 'nullable|integer', 'seat' => 'nullable|integer', 'variantId' => 'nullable|integer']);
        $dish = collect($this->records('dishes'))->firstWhere('id', (int) $data['dishId']);
        $line = [
            'id' => (int) ((microtime(true) * 1000) % 10000000), 'dishId' => (int) $data['dishId'],
            'name' => $dish['name'] ?? 'Блюдо', 'price' => $dish['price'] ?? 0, 'qty' => (float) $data['qty'],
            'packageNo' => $order['packageNo'] ?? 1, 'kitchenState' => 'new', 'deleted' => false,
            'deleteReasonId' => null, 'createdBy' => $request->user()->id, 'modifiers' => $data['modifiers'] ?? [],
            'course' => $data['course'] ?? 1, 'seat' => $data['seat'] ?? null,
            'discount' => null, 'discountAmount' => 0, 'markup' => null, 'markupAmount' => 0,
        ];
        $order['lines'][] = $line;
        $this->recalculateOrder($order);

        return $this->saveAndReturnOrder($id, $order);
    }

    public function orderLineUpdate(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                foreach (['qty', 'modifiers', 'course'] as $field) {
                    if ($request->has($field)) {
                        $line[$field] = $request->input($field);
                    }
                }
            }
        }
        $this->recalculateOrder($order);

        return $this->saveAndReturnOrder($id, $order);
    }

    public function orderLineSeat(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                $line['seat'] = (int) $request->input('seat');
            }
        }

        return $this->saveAndReturnOrder($id, $order);
    }

    public function orderLineDestroy(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->requireRight($request, 'line.delete');
        $order = $this->loadOrder($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                $line['deleted'] = true;
                $line['deleteReasonId'] = $request->query('reason');
            }
        }
        $this->recalculateOrder($order);

        return $this->saveAndReturnOrder($id, $order);
    }

    public function orderSend(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        foreach ($order['lines'] as &$line) {
            if (! $line['deleted'] && $line['kitchenState'] === 'new') {
                $line['kitchenState'] = 'sent';
            }
        }

        return $this->saveAndReturnOrder($id, $order);
    }

    public function courseServe(Request $request, int $id, int $course): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        $order['calledCourses'][] = $course;

        return $this->saveAndReturnOrder($id, $order);
    }

    public function precheck(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'precheck.print');
        $order = $this->loadOrder($id);
        $order['status'] = 'precheck';
        $order['documents'][] = $this->document($order, 'precheck', 'Пречек', $request->user());

        return $this->saveAndReturnOrder($id, $order);
    }

    public function precheckCancel(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'precheck.cancel');
        $order = $this->loadOrder($id);
        $order['status'] = 'open';
        $order['documents'][] = $this->document($order, 'precheckCancel', 'Отмена пречека', $request->user());

        return $this->saveAndReturnOrder($id, $order);
    }

    public function discount(Request $request, int $id): JsonResponse
    {
        return $this->applyAdjustment($request, $id, 'discount');
    }

    public function markup(Request $request, int $id): JsonResponse
    {
        return $this->applyAdjustment($request, $id, 'markup');
    }

    public function discountDelete(Request $request, int $id): JsonResponse
    {
        return $this->deleteAdjustment($request, $id, 'discount');
    }

    public function markupDelete(Request $request, int $id): JsonResponse
    {
        return $this->deleteAdjustment($request, $id, 'markup');
    }

    public function split(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.split');
        $from = $this->loadOrder($id);
        $to = $this->newOrder($request->user(), ['tableId' => $from['tableId'], 'guests' => 1]);
        $toId = DB::table('api_orders')->insertGetId(['status' => 'open', 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $to['id'] = $toId;
        $to['number'] = $toId;
        foreach ((array) $request->input('items', []) as $item) {
            foreach ($from['lines'] as &$line) {
                if ($line['id'] === (int) $item['lineId']) {
                    $moved = $line;
                    $moved['qty'] = (float) $item['qty'];
                    $to['lines'][] = $moved;
                    $line['qty'] = max(0, (float) $line['qty'] - (float) $item['qty']);
                }
            }
        }
        $this->recalculateOrder($from);
        $this->recalculateOrder($to);
        $this->saveAndReturnOrder($id, $from);
        DB::table('api_orders')->where('id', $toId)->update(['data' => json_encode($to)]);

        return response()->json(['from' => $from, 'to' => $to]);
    }

    public function splitSeats(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.split');
        $request->merge(['items' => []]);
        $from = $this->loadOrder($id);
        foreach ($from['lines'] as $line) {
            if (in_array($line['seat'], $request->input('seats', []), true)) {
                $request->merge(['items' => array_merge($request->input('items'), [['lineId' => $line['id'], 'qty' => $line['qty']]])]);
            }
        }

        return $this->split($request, $id);
    }

    public function move(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.move');
        $order = $this->loadOrder($id);
        $order['tableId'] = (int) $request->input('tableId');

        return $this->saveAndReturnOrder($id, $order);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.create');
        $order = $this->loadOrder($id);
        $order['status'] = 'cancelled';
        $order['documents'][] = $this->document($order, 'void', 'Отмена заказа', $request->user());

        return $this->saveAndReturnOrder($id, $order);
    }

    public function documents(int $id): JsonResponse
    {
        $order = $this->loadOrder($id);

        return response()->json($order['documents'] ?? []);
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'pay');
        $order = $this->loadOrder($id);
        $payments = (array) $request->input('payments', []);
        $paid = array_sum(array_map(fn ($payment) => (float) ($payment['amount'] ?? 0), $payments));
        if ($paid + 0.0001 < (float) $order['total']) {
            return $this->error('Сумма оплаты меньше итога', 409);
        }
        $order['payments'] = $payments;
        $order['status'] = 'closed';
        $order['closedAt'] = now()->toIso8601String();
        $order['documents'][] = $this->document($order, 'receipt', 'Чек', $request->user(), $payments);

        return $this->saveAndReturnOrder($id, $order);
    }

    public function prepay(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'pay');
        $order = $this->loadOrder($id);
        $order['payments'] = array_merge($order['payments'] ?? [], (array) $request->input('payments', []));
        $order['documents'][] = $this->document($order, 'prepay', 'Предоплата', $request->user(), (array) $request->input('payments', []));

        return $this->saveAndReturnOrder($id, $order);
    }

    public function refund(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'pay');
        $order = $this->loadOrder($id);
        $order['documents'][] = $this->document($order, 'refund', 'Возврат', $request->user());

        return $this->saveAndReturnOrder($id, $order);
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'order.void');
        $order = $this->loadOrder($id);
        $order['status'] = 'closed';
        $order['documents'][] = $this->document($order, 'void', 'Аннулирование', $request->user());

        return $this->saveAndReturnOrder($id, $order);
    }

    public function printerPrint(Request $request, int $id): JsonResponse
    {
        $printer = collect($this->records('printers'))->firstWhere('id', $id);
        if (! $printer || ! ($printer['active'] ?? true)) {
            return $this->error('Принтер недоступен', 503);
        }

        return response()->json(['printerId' => $id, 'printerName' => $printer['name'] ?? 'Принтер']);
    }

    public function kitchen(Request $request): JsonResponse
    {
        $this->requireRight($request, 'kitchen');
        $tickets = [];
        foreach (DB::table('api_orders')->get() as $row) {
            $order = json_decode($row->data, true);
            foreach ($order['lines'] ?? [] as $line) {
                if (! $line['deleted']) {
                    $line['orderId'] = $order['id'];
                    $tickets[] = $line;
                }
            }
        }

        return response()->json($tickets);
    }

    public function kitchenLine(Request $request, int $lineId): JsonResponse
    {
        $this->requireRight($request, 'kitchen');
        foreach (DB::table('api_orders')->get() as $row) {
            $order = json_decode($row->data, true);
            foreach ($order['lines'] as &$line) {
                if ($line['id'] === $lineId) {
                    $line['kitchenState'] = $request->input('state');
                    $this->saveRawOrder($row->id, $order);

                    return response()->json($order);
                }
            }
        }

        return $this->error('Строка не найдена', 404);
    }

    public function kitchenBump(Request $request, int $orderId, int $packageNo): JsonResponse
    {
        $this->requireRight($request, 'kitchen');
        $order = $this->loadOrder($orderId);
        foreach ($order['lines'] as &$line) {
            if (($line['packageNo'] ?? 1) === $packageNo) {
                $line['kitchenState'] = 'ready';
            }
        }

        return $this->saveAndReturnOrder($orderId, $order);
    }

    public function kitchenRecall(Request $request): JsonResponse
    {
        $this->requireRight($request, 'kitchen');

        return response()->json(['ok' => true, 'stationId' => $request->input('stationId')]);
    }

    public function currentShift(Request $request): JsonResponse
    {
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();

        return response()->json($row ? json_decode($row->data, true) : null);
    }

    public function shiftStore(Request $request): JsonResponse
    {
        $this->requireRight($request, 'shift.manage');
        $shift = ['id' => 1, 'number' => 1, 'status' => 'open', 'openedAt' => now()->toIso8601String(), 'closedAt' => null, 'startCash' => (float) $request->input('startCash', 0), 'cashMoves' => []];
        $count = DB::table('api_shifts')->count();
        $shift['id'] = $count + 1;
        $shift['number'] = $count + 1;
        DB::table('api_shifts')->insert(['status' => 'open', 'kind' => 'general', 'data' => json_encode($shift), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json($shift, 201);
    }

    public function shiftCash(Request $request): JsonResponse
    {
        $this->requireRight($request, 'shift.manage');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        if (! $row) {
            return $this->error('Смена не открыта', 409);
        }
        $shift = json_decode($row->data, true);
        $shift['cashMoves'][] = ['kind' => $request->input('kind'), 'amount' => (float) $request->input('amount'), 'comment' => $request->input('comment')];
        DB::table('api_shifts')->where('id', $row->id)->update(['data' => json_encode($shift)]);

        return response()->json($shift);
    }

    public function xReport(Request $request): JsonResponse
    {
        $this->requireRight($request, 'reports');
        $shift = $this->currentShift($request)->getData(true) ?? [];

        return response()->json($this->shiftReport($shift, 'X'));
    }

    public function closeShift(Request $request): JsonResponse
    {
        $this->requireRight($request, 'shift.closeGeneral');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        if (! $row) {
            return $this->error('Смена не открыта', 409);
        }
        $shift = json_decode($row->data, true);
        $shift['status'] = 'closed';
        $shift['closedAt'] = now()->toIso8601String();
        DB::table('api_shifts')->where('id', $row->id)->update(['status' => 'closed', 'data' => json_encode($shift)]);
        $report = $this->shiftReport($shift, 'general');
        DB::table('api_notices')->insert(['data' => json_encode(['id' => DB::table('api_notices')->count() + 1, 'kind' => 'shift', 'title' => 'Смена №'.$shift['number'].' закрыта', 'text' => 'Выручка '.($report['revenue'] ?? 0).' с, чеков '.$report['orders'].', продано '.$report['items'].' шт.', 'shiftId' => $shift['id'], 'createdAt' => now()->toIso8601String(), 'read' => false]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json($report);
    }

    public function generalReports(Request $request): JsonResponse
    {
        $this->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'general')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'general'))->values());
    }

    public function currentCashShift(Request $request): JsonResponse
    {
        $row = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'open')->latest('id')->first();

        return response()->json($row ? json_decode($row->data, true) : null);
    }

    public function closeCashShift(Request $request): JsonResponse
    {
        $this->requireRight($request, 'shift.closeCash');
        $row = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'open')->latest('id')->first();
        $shift = $row ? json_decode($row->data, true) : ['id' => 1, 'number' => 1, 'status' => 'open', 'openedAt' => now()->toIso8601String(), 'startCash' => 0, 'cashMoves' => []];
        $shift['status'] = 'closed';
        $shift['closedAt'] = now()->toIso8601String();
        if ($row) {
            DB::table('api_shifts')->where('id', $row->id)->update(['status' => 'closed', 'data' => json_encode($shift)]);
        }

        return response()->json($this->shiftReport($shift, 'Z'));
    }

    public function zReports(Request $request): JsonResponse
    {
        $this->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'Z'))->values());
    }

    public function shiftReportById(Request $request, int $id): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return $this->error('Нет права', 403);
        }
        $row = DB::table('api_shifts')->find($id);

        return $row ? response()->json($this->shiftReport(json_decode($row->data, true), 'general')) : $this->error('Смена не найдена', 404);
    }

    public function periodReport(Request $request): JsonResponse
    {
        $this->requireRight($request, 'reports');
        $report = $this->aggregateReport();

        return response()->json($report);
    }

    public function expenseCategories(Request $request): JsonResponse
    {
        $this->requireRight($request, 'expenses');

        return response()->json(['Закупка', 'Хозтовары', 'Транспорт']);
    }

    public function expenses(Request $request): JsonResponse
    {
        $this->requireRight($request, 'expenses');
        $items = $this->records('expenses');
        if ($request->isMethod('POST')) {
            $item = $request->validate(['category' => 'required|string', 'amount' => 'required|numeric', 'comment' => 'nullable|string', 'date' => 'required|string']);
            $item['id'] = $this->nextRecordId('expenses');
            $this->putRecord('expenses', $item);

            return response()->json($item, 201);
        }

        return response()->json($items);
    }

    public function expenseDestroy(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'expenses');
        DB::table('api_records')->where('kind', 'expenses')->whereJsonContains('data', ['id' => $id])->delete();

        return response()->json(null);
    }

    public function notices(Request $request): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return $this->error('Нет права', 403);
        }
        $rows = DB::table('api_notices')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => json_decode($row->data, true))->values());
    }

    public function noticeRead(Request $request, int $id): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return $this->error('Нет права', 403);
        }
        $row = DB::table('api_notices')->find($id);
        if (! $row) {
            return $this->error('Уведомление не найдено', 404);
        }
        $notice = json_decode($row->data, true);
        $notice['read'] = true;
        DB::table('api_notices')->where('id', $id)->update(['data' => json_encode($notice)]);

        return response()->json($notice);
    }

    public function warehouse(Request $request, string $resource): JsonResponse
    {
        $right = $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit';
        $this->requireRight($request, $right);
        $items = $this->records('warehouse_'.$resource);
        if ($request->isMethod('GET')) {
            return response()->json($items);
        }
        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->nextRecordId('warehouse_'.$resource);
        $this->putRecord('warehouse_'.$resource, $data);

        return response()->json($data, 201);
    }

    public function warehouseUpdate(Request $request, string $resource, int $id): JsonResponse
    {
        $this->requireRight($request, 'warehouse.edit');
        $found = null;
        foreach ($this->records('warehouse_'.$resource) as $record) {
            if ($record['id'] === $id) {
                $found = array_merge($record, $request->all());
                $found['id'] = $id;
                $this->replaceRecord('warehouse_'.$resource, $found);
            }
        }

        return $found ? response()->json($found) : $this->error('Не найдено', 404);
    }

    public function warehouseRecipe(Request $request, ?int $dishId = null): JsonResponse
    {
        $this->requireRight($request, $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit');
        if ($request->isMethod('GET')) {
            return response()->json($this->records('warehouse_recipes'));
        }
        $data = $request->all();
        $data['dishId'] = $dishId;
        $this->replaceRecord('warehouse_recipes', $data);

        return response()->json($data);
    }

    public function warehouseDocs(Request $request, ?int $id = null): JsonResponse
    {
        $this->requireRight($request, $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit');
        $docs = $this->records('warehouse_docs');
        if ($request->isMethod('GET')) {
            return $id ? response()->json(collect($docs)->firstWhere('id', $id) ?? $this->error('Документ не найден', 404)) : response()->json($docs);
        }
        if ($request->isMethod('DELETE')) {
            DB::table('api_records')->where('kind', 'warehouse_docs')->whereJsonContains('data', ['id' => $id])->delete();

            return response()->json(null);
        }
        $data = $request->all();
        $data['id'] = $id ?? $this->nextRecordId('warehouse_docs');
        $data['status'] = $data['status'] ?? 'draft';
        if ($id) {
            $this->replaceRecord('warehouse_docs', $data);
        } else {
            $this->putRecord('warehouse_docs', $data);
        }

        return response()->json($data);
    }

    public function warehouseDocAction(Request $request, int $id, string $action): JsonResponse
    {
        $this->requireRight($request, 'warehouse.edit');
        $doc = collect($this->records('warehouse_docs'))->firstWhere('id', $id);
        if (! $doc) {
            return $this->error('Документ не найден', 404);
        }
        $doc['status'] = $action === 'post' ? 'posted' : 'draft';
        $this->replaceRecord('warehouse_docs', $doc);

        return response()->json($doc);
    }

    public function warehouseStock(Request $request): JsonResponse
    {
        $this->requireRight($request, 'warehouse.view');

        return response()->json($this->records('warehouse_stock'));
    }

    public function warehouseLowStock(Request $request): JsonResponse
    {
        $this->requireRight($request, 'warehouse.view');

        return response()->json($this->records('warehouse_low_stock'));
    }

    public function warehouseMovement(Request $request): JsonResponse
    {
        $this->requireRight($request, 'warehouse.view');

        return response()->json($this->records('warehouse_movement'));
    }

    public function deliveryZones(Request $request): JsonResponse
    {
        return response()->json($this->records('deliveryZones'));
    }

    public function deliveryCancelReasons(Request $request): JsonResponse
    {
        return response()->json($this->records('cancelReasons'));
    }

    public function deliveryResource(Request $request, string $resource): JsonResponse
    {
        $this->requireRight($request, 'delivery.manage');
        $items = $this->records('delivery_'.$resource);
        if ($request->isMethod('GET')) {
            return response()->json($items);
        }
        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->nextRecordId('delivery_'.$resource);
        $this->putRecord('delivery_'.$resource, $data);

        return response()->json($data, 201);
    }

    public function deliveryShow(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'delivery.manage');
        $delivery = collect($this->records('deliveries'))->firstWhere('id', $id);

        return $delivery ? response()->json($delivery) : $this->error('Доставка не найдена', 404);
    }

    public function deliveryUpdate(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'delivery.manage');
        $found = null;
        foreach ($this->records('deliveries') as $delivery) {
            if ($delivery['id'] === $id) {
                $found = array_merge($delivery, $request->all());
                $found['id'] = $id;
                $this->replaceRecord('deliveries', $found);
            }
        }

        return $found ? response()->json($found) : $this->error('Доставка не найдена', 404);
    }

    public function deliveryAction(Request $request, int $id, string $action): JsonResponse
    {
        $this->requireAnyRight($request, ['delivery.manage', 'delivery.courier']);
        $delivery = collect($this->records('deliveries'))->firstWhere('id', $id);
        if (! $delivery) {
            return $this->error('Доставка не найдена', 404);
        }
        if ($action === 'status') {
            $delivery['status'] = $request->input('status');
        }
        if ($action === 'courier') {
            $delivery['courierId'] = (int) $request->input('courierId');
        }
        $this->replaceRecord('deliveries', $delivery);

        return response()->json($delivery);
    }

    public function courierDeliveries(Request $request): JsonResponse
    {
        $this->requireRight($request, 'delivery.courier');

        return response()->json($this->records('deliveries'));
    }

    public function courierTake(Request $request, int $id): JsonResponse
    {
        $this->requireRight($request, 'delivery.courier');
        $delivery = collect($this->records('deliveries'))->firstWhere('id', $id);
        if (! $delivery) {
            return $this->error('Доставка не найдена', 404);
        }
        $delivery['status'] = 'taken';
        $delivery['courierId'] = $request->user()->id;
        $this->replaceRecord('deliveries', $delivery);

        return response()->json($delivery);
    }

    private function seed(): void
    {
        $seed = [
            'categories' => [['id' => 1, 'name' => 'Горячее', 'parentId' => null, 'color' => '#e07a5f', 'order' => 1]],
            'dishes' => [['id' => 12, 'categoryId' => 1, 'name' => 'Лагман', 'price' => 350, 'stop' => false, 'station' => 'kitchen', 'modifierGroupIds' => [1], 'byWeight' => false, 'stationId' => 1, 'cookMinutes' => 15, 'active' => true, 'remaining' => null, 'variants' => [['id' => 1, 'name' => 'Большой', 'price' => 420]]]],
            'modifierGroups' => [['id' => 1, 'name' => 'Дополнительно', 'modifiers' => [['id' => 1, 'name' => 'Острый', 'price' => 20]]]],
            'deleteReasons' => [['id' => 1, 'name' => 'Ошибка заказа']], 'payTypes' => [['id' => 1, 'name' => 'Наличные', 'kind' => 'cash'], ['id' => 2, 'name' => 'Карта', 'kind' => 'card']],
            'discounts' => [['id' => 1, 'name' => 'Скидка персонала', 'kind' => 'percent', 'value' => 10]], 'markups' => [['id' => 1, 'name' => 'Наценка', 'value' => 10]],
            'taxes' => [['id' => 1, 'name' => 'Без НДС', 'rate' => 0]], 'printers' => [['id' => 1, 'name' => 'Касса', 'address' => '192.168.1.50', 'kind' => 'receipt', 'main' => true, 'active' => true]],
            'kitchenStations' => [['id' => 1, 'name' => 'Кухня']], 'halls' => [['id' => 1, 'name' => 'Основной зал', 'tables' => [['id' => 5, 'hallId' => 1, 'name' => 'Стол 5', 'x' => 10, 'y' => 10, 'w' => 100, 'h' => 100, 'seats' => 4]]]],
            'deliveryZones' => [['id' => 1, 'name' => 'Центр']], 'cancelReasons' => [['id' => 1, 'name' => 'Клиент отменил']],
        ];
        foreach ($seed as $kind => $records) {
            if (DB::table('api_records')->where('kind', $kind)->exists()) {
                continue;
            }
            foreach ($records as $record) {
                $this->putRecordRaw($kind, $record);
            }
        }
    }

    private function employee(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'pin' => $user->pin,
            'rights' => $user->rights ?? $this->roleRights($user->role),
            'stationId' => $user->station_id,
            'active' => $user->active,
        ];
    }

    private function roleRights(string $role): array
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

    private function records(string $kind): array
    {
        $this->seed();

        return DB::table('api_records')->where('kind', $kind)->get()
            ->map(fn ($row) => json_decode($row->data, true))->values()->all();
    }

    private function putRecord(string $kind, array $data): void
    {
        $this->putRecordRaw($kind, $data);
    }

    private function putRecordRaw(string $kind, array $data): void
    {
        DB::table('api_records')->insert([
            'kind' => $kind,
            'data' => json_encode($data),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function replaceRecord(string $kind, array $data): void
    {
        $rows = DB::table('api_records')->where('kind', $kind)->get();
        foreach ($rows as $row) {
            $record = json_decode($row->data, true);
            if (($record['id'] ?? null) === ($data['id'] ?? null)) {
                DB::table('api_records')->where('id', $row->id)->update([
                    'data' => json_encode($data),
                    'updated_at' => now(),
                ]);

                return;
            }
        }
        $this->putRecord($kind, $data);
    }

    private function nextRecordId(string $kind): int
    {
        $max = 0;
        foreach ($this->records($kind) as $record) {
            $max = max($max, (int) ($record['id'] ?? 0));
        }

        return $max + 1;
    }

    private function requireRight(Request $request, string $right): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Не вошёл');
        }
        $rights = $user->rights ?? $this->roleRights($user->role);
        if ($user->role !== 'owner' && ! in_array($right, $rights, true)) {
            abort(403, 'Нет права');
        }
    }

    private function requireAnyRight(Request $request, array $rights): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Не вошёл');
        }
        $owned = $user->rights ?? $this->roleRights($user->role);
        if ($user->role !== 'owner' && ! array_intersect($rights, $owned)) {
            abort(403, 'Нет права');
        }
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    private function newOrder(User $user, array $data): array
    {
        return [
            'id' => 0,
            'number' => 0,
            'type' => 'hall',
            'tableId' => $data['tableId'] ?? null,
            'dining' => $data['dining'] ?? null,
            'guests' => (int) ($data['guests'] ?? 1),
            'waiterId' => $user->id,
            'status' => 'open',
            'lines' => [],
            'payments' => [],
            'subtotal' => 0,
            'discount' => null,
            'discountAmount' => 0,
            'markup' => null,
            'markupAmount' => 0,
            'total' => 0,
            'calledCourses' => [],
            'shiftId' => 1,
            'cashShiftId' => 1,
            'openedAt' => now()->toIso8601String(),
            'closedAt' => null,
            'documents' => [],
            'packageNo' => 1,
        ];
    }

    private function loadOrder(int $id): array
    {
        $row = DB::table('api_orders')->find($id);
        if (! $row) {
            abort(404, 'Заказ не найден');
        }

        return json_decode($row->data, true);
    }

    private function saveRawOrder(int $id, array $order): void
    {
        DB::table('api_orders')->where('id', $id)->update([
            'status' => $order['status'] ?? 'open',
            'data' => json_encode($order),
            'updated_at' => now(),
        ]);
    }

    private function saveAndReturnOrder(int $id, array $order): JsonResponse
    {
        $this->saveRawOrder($id, $order);

        return response()->json($order);
    }

    private function recalculateOrder(array &$order): void
    {
        $subtotal = 0;
        foreach ($order['lines'] as $line) {
            if (! $line['deleted']) {
                $subtotal += (float) $line['price'] * (float) $line['qty'];
            }
        }
        $order['subtotal'] = round($subtotal, 2);
        $order['total'] = round($subtotal - (float) $order['discountAmount'] + (float) $order['markupAmount'], 2);
    }

    private function applyAdjustment(Request $request, int $id, string $type): JsonResponse
    {
        $this->requireRight($request, $type.'.apply');
        $order = $this->loadOrder($id);
        $idValue = (int) $request->input($type.'Id');
        $record = collect($this->records($type.'s'))->firstWhere('id', $idValue);
        $amount = (float) ($record['value'] ?? 0);
        $order[$type] = $idValue;
        $order[$type.'Amount'] = $amount;
        $this->recalculateOrder($order);

        return $this->saveAndReturnOrder($id, $order);
    }

    private function deleteAdjustment(Request $request, int $id, string $type): JsonResponse
    {
        $this->requireRight($request, $type.'.apply');
        $order = $this->loadOrder($id);
        $order[$type] = null;
        $order[$type.'Amount'] = 0;
        $this->recalculateOrder($order);

        return $this->saveAndReturnOrder($id, $order);
    }

    private function document(array $order, string $kind, string $title, User $user, array $payments = []): array
    {
        return [
            'id' => (int) ((microtime(true) * 1000) % 10000000),
            'orderId' => $order['id'],
            'orderNumber' => $order['number'],
            'kind' => $kind,
            'title' => $title,
            'at' => now()->toIso8601String(),
            'by' => $user->id,
            'byName' => $user->name,
            'amount' => (float) $order['total'],
            'packageNo' => null,
            'seat' => null,
            'lines' => array_map(fn ($line) => [
                'id' => $line['id'], 'name' => $line['name'], 'price' => $line['price'], 'qty' => $line['qty'],
            ], $order['lines']),
            'payments' => $payments,
            'place' => 'Зал '.$order['tableId'],
            'tax' => 0,
        ];
    }

    private function shiftReport(array $shift, string $kind): array
    {
        $orders = DB::table('api_orders')->where('status', 'closed')->get();
        $revenue = 0;
        $items = 0;
        $byPayType = [];
        foreach ($orders as $row) {
            $order = json_decode($row->data, true);
            $revenue += (float) $order['total'];
            foreach ($order['lines'] as $line) {
                if (! $line['deleted']) {
                    $items += (float) $line['qty'];
                }
            }
            foreach ($order['payments'] as $payment) {
                $payId = (int) $payment['payTypeId'];
                $byPayType[$payId] = ($byPayType[$payId] ?? 0) + (float) $payment['amount'];
            }
        }
        $payTypes = [];
        foreach ($byPayType as $id => $amount) {
            $payTypes[] = ['payTypeId' => $id, 'name' => $id === 1 ? 'Наличные' : 'Карта', 'amount' => $amount];
        }
        $count = $orders->count();

        return [
            'kind' => $kind,
            'shift' => $shift,
            'createdAt' => now()->toIso8601String(),
            'orders' => $count,
            'openOrders' => DB::table('api_orders')->where('status', 'open')->count(),
            'revenue' => round($revenue, 2),
            'subtotal' => round($revenue, 2),
            'avgCheck' => $count ? round($revenue / $count, 2) : 0,
            'items' => (int) $items,
            'byPayType' => $payTypes,
            'byWaiter' => [],
            'topDishes' => [],
            'discounts' => ['count' => 0, 'amount' => 0],
            'markups' => ['count' => 0, 'amount' => 0],
            'refunds' => ['count' => 0, 'amount' => 0],
            'voids' => ['count' => 0, 'amount' => 0],
            'deletions' => ['count' => 0, 'amount' => 0, 'lines' => []],
            'movedOrders' => 0,
            'cashIn' => (float) ($shift['startCash'] ?? 0),
            'cashOut' => 0,
            'cashInDrawer' => (float) ($shift['startCash'] ?? 0) + $revenue,
        ];
    }

    private function aggregateReport(): array
    {
        $rows = DB::table('api_orders')->get();
        $revenue = 0;
        $items = 0;
        foreach ($rows as $row) {
            $order = json_decode($row->data, true);
            if ($order['status'] === 'closed') {
                $revenue += (float) $order['total'];
            }
            foreach ($order['lines'] as $line) {
                if (! $line['deleted']) {
                    $items += (float) $line['qty'];
                }
            }
        }

        return ['revenue' => round($revenue, 2), 'orders' => $rows->count(), 'items' => (int) $items];
    }
}
