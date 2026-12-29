<?php

namespace App\Services\Pos;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Initial POS data: menu, halls, references, warehouse and sample records.
 *
 * Runs on an empty database (no "meta" record). Employees live in the users
 * table and are created by DatabaseSeeder.
 */
class PosSeed
{
    private const REFERENCES = [
        'roles', 'kitchenStations', 'halls', 'categories', 'dishes', 'modifierGroups', 'deleteReasons', 'payTypes',
        'discounts', 'markups', 'taxes', 'printers', 'deliveryZones', 'cancelReasons', 'warehouses', 'products',
        'suppliers', 'recipes',
    ];

    public function __construct(private readonly PosDb $db) {}

    public function ensure(): void
    {
        if (! $this->db->isSeeded()) {
            $this->run();
        }
    }

    /**
     * Replace all POS data with the seed. Orders, shifts and notices are removed.
     */
    public function reset(): void
    {
        DB::table('api_records')->delete();
        DB::table('api_orders')->delete();
        DB::table('api_shifts')->delete();
        DB::table('api_notices')->delete();
        $this->db->reset();
        $this->run();
    }

    private function run(): void
    {
        $seed = json_decode((string) file_get_contents(config('pos.seed_file')));
        foreach (self::REFERENCES as $kind) {
            foreach ($seed->{$kind} as $item) {
                $this->db->add($kind, $item);
            }
        }
        $docs = $this->stockDocs($seed);
        foreach ($docs as $doc) {
            $this->db->add('stockDocs', $doc);
        }
        foreach ($this->expenses() as $expense) {
            $this->db->add('expenses', $expense);
        }
        foreach ($this->customers() as $customer) {
            $this->db->add('customers', $customer);
        }
        $meta = $this->db->meta();
        $meta->expenseCategories = $seed->expenseCategories;
        $meta->counters->product = count($seed->products) + 1;
        $meta->counters->supplier = count($seed->suppliers) + 1;
        $meta->counters->stockDoc = count($docs) + 1;
        $meta->counters->stockDocNumber = count($docs) + 1;
        $meta->counters->expense = 4;
        $meta->counters->customer = 3;
        $this->db->save();
    }

    private static function daysAgo(int $days): string
    {
        return Pos::iso(CarbonImmutable::now(config('pos.timezone'))->subDays($days)->setTime(10, 0));
    }

    private function stockDocs(object $seed): array
    {
        $docs = [];
        $base = fn (int $id, string $kind, string $status, int $days, int $warehouseId, ?int $toWarehouseId, ?int $supplierId, string $comment, int $createdBy, array $lines): object => (object) [
            'id' => $id, 'number' => $id, 'kind' => $kind, 'status' => $status, 'date' => self::daysAgo($days),
            'warehouseId' => $warehouseId, 'toWarehouseId' => $toWarehouseId, 'supplierId' => $supplierId, 'reason' => '',
            'comment' => $comment, 'orderId' => null, 'lines' => $lines, 'amount' => PosStock::docAmount($lines),
            'createdBy' => $createdBy, 'createdAt' => self::daysAgo($days), 'postedAt' => $status === 'posted' ? self::daysAgo($days) : null,
        ];
        foreach ([1, 2, 3, 4] as $supplierId) {
            $lines = [];
            foreach ($seed->startStock as $item) {
                if ($item->supplierId === $supplierId) {
                    $lines[] = (object) ['productId' => $item->productId, 'qty' => $item->qty, 'price' => $item->price, 'expected' => null];
                }
            }
            $docs[] = $base(count($docs) + 1, 'receipt', 'posted', 3, 1, null, $supplierId, 'Начальные остатки', 4, $lines);
        }
        $line = fn (int $productId, float|int $qty, float|int $price): object => (object) ['productId' => $productId, 'qty' => $qty, 'price' => $price, 'expected' => null];
        $docs[] = $base(5, 'transfer', 'posted', 2, 1, 2, null, 'Напитки в бар', 6, [$line(34, 24, 1.2), $line(36, 12, 1.1), $line(40, 24, 0.5)]);
        $docs[] = $base(6, 'receipt', 'draft', 0, 1, null, 3, 'Сыры', 6, [$line(19, 5, 40), $line(17, 2, 90)]);

        return $docs;
    }

    private function expenses(): array
    {
        return [
            (object) ['id' => 1, 'category' => 'Продукты', 'amount' => 18500, 'comment' => 'Мясо и овощи', 'date' => self::daysAgo(1), 'createdBy' => 4],
            (object) ['id' => 2, 'category' => 'Хозтовары', 'amount' => 2300, 'comment' => 'Салфетки', 'date' => self::daysAgo(2), 'createdBy' => 4],
            (object) ['id' => 3, 'category' => 'Аренда', 'amount' => 120000, 'comment' => 'Аренда за месяц', 'date' => self::daysAgo(5), 'createdBy' => 4],
        ];
    }

    private function customers(): array
    {
        return [
            (object) ['id' => 1, 'name' => 'Фарход', 'phone' => '+992901112233', 'address' => 'ул. Рудаки, 45, кв. 12', 'addresses' => [
                (object) ['id' => 1, 'text' => 'ул. Рудаки, 45, кв. 12'], (object) ['id' => 2, 'text' => 'ул. Айни, 14, офис 5'],
            ]],
            (object) ['id' => 2, 'name' => 'Мадина', 'phone' => '+992934445566', 'address' => 'пр. Исмоили Сомони, 8, офис 3', 'addresses' => [
                (object) ['id' => 1, 'text' => 'пр. Исмоили Сомони, 8, офис 3'],
            ]],
        ];
    }
}
