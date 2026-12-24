<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly ApiRecordStore $records,
    ) {}

    public function xReport(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        $shift = $row ? json_decode($row->data, true) : ['status' => 'open', 'cashMoves' => [], 'startCash' => 0];

        return response()->json($this->shiftReport($shift, 'X'));
    }

    public function generalReports(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'general')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'general'))->values());
    }

    public function zReports(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'Z'))->values());
    }

    public function ownerShiftReport(Request $request, int $id): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return response()->json(['message' => 'Нет права'], 403);
        }
        $row = DB::table('api_shifts')->find($id);

        return $row
            ? response()->json($this->shiftReport(json_decode($row->data, true), 'general'))
            : response()->json(['message' => 'Смена не найдена'], 404);
    }

    public function period(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $revenue = 0;
        $items = 0;
        $orders = 0;
        foreach (DB::table('api_orders')->get() as $row) {
            $order = json_decode($row->data, true);
            if ($order['status'] === 'closed') {
                $revenue += (float) $order['total'];
                $orders++;
            }
            foreach ($order['lines'] as $line) {
                if (! $line['deleted']) {
                    $items += (float) $line['qty'];
                }
            }
        }

        return response()->json(['revenue' => round($revenue, 2), 'orders' => $orders, 'items' => (int) $items]);
    }

    public function expenseCategories(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');

        return response()->json(['Закупка', 'Хозтовары', 'Транспорт']);
    }

    public function expenses(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');
        if ($request->isMethod('POST')) {
            $data = $request->validate([
                'category' => 'required|string',
                'amount' => 'required|numeric',
                'comment' => 'nullable|string',
                'date' => 'required|string',
            ]);
            $data['id'] = $this->records->nextId('expenses');
            $this->records->insert('expenses', $data);

            return response()->json($data, 201);
        }

        return response()->json($this->records->all('expenses'));
    }

    public function destroyExpense(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');
        $this->records->delete('expenses', $id);

        return response()->json(null);
    }

    public function shiftReport(array $shift, string $kind): array
    {
        $revenue = 0;
        $items = 0;
        $count = 0;
        $byPayType = [];
        foreach (DB::table('api_orders')->where('status', 'closed')->get() as $row) {
            $order = json_decode($row->data, true);
            $count++;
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
}
