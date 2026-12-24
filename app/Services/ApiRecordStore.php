<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ApiRecordStore
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function seed(): void
    {
        $seed = [
            'categories' => [['id' => 1, 'name' => 'Горячее', 'parentId' => null, 'color' => '#e07a5f', 'order' => 1]],
            'dishes' => [['id' => 12, 'categoryId' => 1, 'name' => 'Лагман', 'price' => 350, 'stop' => false, 'station' => 'kitchen', 'modifierGroupIds' => [1], 'byWeight' => false, 'stationId' => 1, 'cookMinutes' => 15, 'active' => true, 'remaining' => null, 'variants' => [['id' => 1, 'name' => 'Большой', 'price' => 420]]]],
            'modifierGroups' => [['id' => 1, 'name' => 'Дополнительно', 'modifiers' => [['id' => 1, 'name' => 'Острый', 'price' => 20]]]],
            'deleteReasons' => [['id' => 1, 'name' => 'Ошибка заказа']],
            'payTypes' => [['id' => 1, 'name' => 'Наличные', 'kind' => 'cash'], ['id' => 2, 'name' => 'Карта', 'kind' => 'card']],
            'discounts' => [['id' => 1, 'name' => 'Скидка персонала', 'kind' => 'percent', 'value' => 10]],
            'markups' => [['id' => 1, 'name' => 'Наценка', 'value' => 10]],
            'taxes' => [['id' => 1, 'name' => 'Без НДС', 'rate' => 0]],
            'printers' => [['id' => 1, 'name' => 'Касса', 'address' => '192.168.1.50', 'kind' => 'receipt', 'main' => true, 'active' => true]],
            'kitchenStations' => [['id' => 1, 'name' => 'Кухня']],
            'halls' => [['id' => 1, 'name' => 'Основной зал', 'tables' => [['id' => 5, 'hallId' => 1, 'name' => 'Стол 5', 'x' => 10, 'y' => 10, 'w' => 100, 'h' => 100, 'seats' => 4]]]],
            'deliveryZones' => [['id' => 1, 'name' => 'Центр']],
            'cancelReasons' => [['id' => 1, 'name' => 'Клиент отменил']],
        ];

        foreach ($seed as $kind => $records) {
            if (DB::table('api_records')->where('kind', $kind)->exists()) {
                continue;
            }

            foreach ($records as $record) {
                $this->insert($kind, $record);
            }
        }
    }

    public function all(string $kind): array
    {
        $this->seed();

        return DB::table('api_records')
            ->where('kind', $kind)
            ->get()
            ->map(fn ($row) => json_decode($row->data, true))
            ->values()
            ->all();
    }

    public function insert(string $kind, array $data): void
    {
        DB::table('api_records')->insert([
            'kind' => $kind,
            'data' => json_encode($data),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function replace(string $kind, array $data): void
    {
        foreach (DB::table('api_records')->where('kind', $kind)->get() as $row) {
            $record = json_decode($row->data, true);
            if (($record['id'] ?? null) === ($data['id'] ?? null)) {
                DB::table('api_records')->where('id', $row->id)->update([
                    'data' => json_encode($data),
                    'updated_at' => now(),
                ]);

                return;
            }
        }

        $this->insert($kind, $data);
    }

    public function delete(string $kind, int $id): void
    {
        DB::table('api_records')->where('kind', $kind)
            ->whereJsonContains('data', ['id' => $id])
            ->delete();
    }

    public function nextId(string $kind): int
    {
        $max = 0;
        foreach ($this->all($kind) as $record) {
            $max = max($max, (int) ($record['id'] ?? 0));
        }

        return $max + 1;
    }
}
