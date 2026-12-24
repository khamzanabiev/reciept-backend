<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\OrderStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KitchenController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly OrderStore $orders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'kitchen');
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

    public function updateLine(Request $request, int $lineId): JsonResponse
    {
        $this->access->requireRight($request, 'kitchen');
        $state = (string) $request->input('state');

        foreach (DB::table('api_orders')->get() as $row) {
            $order = json_decode($row->data, true);
            foreach ($order['lines'] as &$line) {
                if ($line['id'] === $lineId) {
                    $line['kitchenState'] = $state;
                    $this->orders->save($row->id, $order);

                    return response()->json($order);
                }
            }
        }

        return response()->json(['message' => 'Строка не найдена'], 404);
    }

    public function bump(Request $request, int $orderId, int $packageNo): JsonResponse
    {
        $this->access->requireRight($request, 'kitchen');
        $order = $this->orders->find($orderId);
        foreach ($order['lines'] as &$line) {
            if (($line['packageNo'] ?? 1) === $packageNo) {
                $line['kitchenState'] = 'ready';
            }
        }
        $this->orders->save($orderId, $order);

        return response()->json($order);
    }

    public function recall(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'kitchen');

        return response()->json(['ok' => true, 'stationId' => $request->input('stationId')]);
    }
}
