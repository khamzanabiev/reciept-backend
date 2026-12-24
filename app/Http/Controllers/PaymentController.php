<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\OrderStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(
        private readonly OrderStore $orders,
        private readonly AccessService $access,
    ) {}

    public function pay(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'pay');
        $order = $this->orders->find($id);
        $payments = (array) $request->input('payments', []);
        $paid = array_sum(array_map(fn ($payment) => (float) ($payment['amount'] ?? 0), $payments));

        if ($paid + 0.0001 < (float) $order['total']) {
            return response()->json(['message' => 'Сумма оплаты меньше итога'], 409);
        }

        $order['payments'] = $payments;
        $order['status'] = 'closed';
        $order['closedAt'] = now()->toIso8601String();
        $order['documents'][] = $this->orders->document($order, 'receipt', 'Чек', $request->user(), $payments);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function prepay(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'pay');
        $order = $this->orders->find($id);
        $payments = (array) $request->input('payments', []);
        $order['payments'] = array_merge($order['payments'] ?? [], $payments);
        $order['documents'][] = $this->orders->document($order, 'prepay', 'Предоплата', $request->user(), $payments);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function refund(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'pay');
        $order = $this->orders->find($id);
        $order['documents'][] = $this->orders->document($order, 'refund', 'Возврат', $request->user());
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.void');
        $order = $this->orders->find($id);
        $order['status'] = 'closed';
        $order['documents'][] = $this->orders->document($order, 'void', 'Аннулирование', $request->user());
        $this->orders->save($id, $order);

        return response()->json($order);
    }
}
