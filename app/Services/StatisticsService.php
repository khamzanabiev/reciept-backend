<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class StatisticsService
{
    /**
     * Aggregate sales statistics over all stored orders.
     *
     * @return array{revenue: float, orders: int, items: int}
     */
    public function period(): array
    {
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

        return ['revenue' => round($revenue, 2), 'orders' => $orders, 'items' => (int) $items];
    }

    /**
     * Build the X/Z/general report for a shift.
     *
     * @param  array<string, mixed>  $shift
     * @return array<string, mixed>
     */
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
