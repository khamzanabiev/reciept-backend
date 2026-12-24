<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrderStore
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function list(string $status): array
    {
        $rows = DB::table('api_orders')->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->get();

        return $rows->map(fn ($row) => json_decode($row->data, true))->values()->all();
    }

    public function create(User $user, array $data): array
    {
        $order = [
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

        $id = DB::table('api_orders')->insertGetId([
            'status' => 'open',
            'data' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $order['id'] = $id;
        $order['number'] = $id;
        $this->save($id, $order);

        return $order;
    }

    public function find(int $id): array
    {
        $row = DB::table('api_orders')->find($id);
        if (! $row) {
            abort(404, 'Заказ не найден');
        }

        return json_decode($row->data, true);
    }

    public function save(int $id, array $order): void
    {
        DB::table('api_orders')->where('id', $id)->update([
            'status' => $order['status'] ?? 'open',
            'data' => json_encode($order),
            'updated_at' => now(),
        ]);
    }

    public function recalculate(array &$order): void
    {
        $subtotal = 0;
        foreach ($order['lines'] as $line) {
            if (! $line['deleted']) {
                $subtotal += (float) $line['price'] * (float) $line['qty'];
            }
        }

        $order['subtotal'] = round($subtotal, 2);
        $order['total'] = round(
            $subtotal - (float) $order['discountAmount'] + (float) $order['markupAmount'],
            2,
        );
    }

    public function document(array $order, string $kind, string $title, User $user, array $payments = []): array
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
                'id' => $line['id'],
                'name' => $line['name'],
                'price' => $line['price'],
                'qty' => $line['qty'],
            ], $order['lines']),
            'payments' => $payments,
            'place' => 'Зал '.$order['tableId'],
            'tax' => 0,
        ];
    }
}
