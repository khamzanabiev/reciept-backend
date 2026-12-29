<?php

namespace App\Services\Pos;

use stdClass;

/**
 * Warehouse: products, suppliers, recipes, stock documents and balances.
 */
class PosStock
{
    private const EDITABLE_KINDS = ['receipt', 'expense_invoice', 'transfer', 'inventory', 'writeoff', 'supplier_return', 'supplier_order', 'processing'];

    private const SUPPLIER_KINDS = ['receipt', 'supplier_return', 'supplier_order'];

    public function __construct(private readonly Pos $pos) {}

    private function db(): PosDb
    {
        return $this->pos->db;
    }

    private function findProduct(mixed $id): stdClass
    {
        $product = Pos::isInteger($id) ? $this->db()->find('products', (int) $id) : null;

        return $product ?? Pos::fail(404, 'Товар не найден');
    }

    private function findWarehouse(mixed $id): stdClass
    {
        $warehouse = Pos::isInteger($id) ? $this->db()->find('warehouses', (int) $id) : null;

        return $warehouse ?? Pos::fail(404, 'Склад не найден');
    }

    private function findDoc(int $id): stdClass
    {
        return $this->db()->find('stockDocs', $id) ?? Pos::fail(404, 'Документ не найден');
    }

    public static function docAmount(array $lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += $line->qty * $line->price;
        }

        return Pos::round($sum);
    }

    /**
     * @return list<array{productId:int,warehouseId:int,qty:float}>
     */
    private static function docEffects(stdClass $doc): array
    {
        $result = [];
        foreach ($doc->lines as $line) {
            if ($doc->kind === 'receipt' || $doc->kind === 'refund') {
                $result[] = ['productId' => $line->productId, 'warehouseId' => $doc->warehouseId, 'qty' => (float) $line->qty];
            }
            if (in_array($doc->kind, ['writeoff', 'sale', 'expense_invoice', 'supplier_return', 'processing'], true)) {
                $result[] = ['productId' => $line->productId, 'warehouseId' => $doc->warehouseId, 'qty' => -(float) $line->qty];
            }
            if ($doc->kind === 'transfer' && $doc->toWarehouseId !== null) {
                $result[] = ['productId' => $line->productId, 'warehouseId' => $doc->warehouseId, 'qty' => -(float) $line->qty];
                $result[] = ['productId' => $line->productId, 'warehouseId' => $doc->toWarehouseId, 'qty' => (float) $line->qty];
            }
            if ($doc->kind === 'inventory' && $line->expected !== null) {
                $result[] = ['productId' => $line->productId, 'warehouseId' => $doc->warehouseId, 'qty' => Pos::round3($line->qty - $line->expected)];
            }
        }
        if ($doc->kind === 'processing' && ! empty($doc->outputProductId) && ! empty($doc->outputQty)) {
            $result[] = ['productId' => $doc->outputProductId, 'warehouseId' => $doc->warehouseId, 'qty' => (float) $doc->outputQty];
        }

        return $result;
    }

    /**
     * @return list<stdClass>
     */
    private function sortedPosted(): array
    {
        $list = array_values(array_filter($this->db()->all('stockDocs'), fn (stdClass $doc): bool => $doc->status === 'posted'));
        usort($list, fn (stdClass $a, stdClass $b): int => strcmp($a->date, $b->date) ?: $a->id <=> $b->id);

        return $list;
    }

    private function balanceOf(int $productId, ?int $warehouseId): float
    {
        $qty = 0.0;
        foreach ($this->db()->all('stockDocs') as $doc) {
            if ($doc->status === 'posted') {
                foreach (self::docEffects($doc) as $effect) {
                    if ($effect['productId'] === $productId && ($warehouseId === null || $effect['warehouseId'] === $warehouseId)) {
                        $qty += $effect['qty'];
                    }
                }
            }
        }

        return Pos::round3($qty);
    }

    /**
     * @return array<string, float>
     */
    private function balanceMap(): array
    {
        $map = [];
        foreach ($this->db()->all('stockDocs') as $doc) {
            if ($doc->status === 'posted') {
                foreach (self::docEffects($doc) as $effect) {
                    foreach ([$effect['productId'].'-'.$effect['warehouseId'], $effect['productId'].'-all'] as $key) {
                        $map[$key] = Pos::round3(($map[$key] ?? 0) + $effect['qty']);
                    }
                }
            }
        }

        return $map;
    }

    private static function readBalance(array $map, int $productId, ?int $warehouseId): float
    {
        return (float) ($map[$productId.'-'.($warehouseId ?? 'all')] ?? 0);
    }

    // ---------------------------------------------------------------- documents

    private function buildDocLines(array $data): array
    {
        if (empty($data['lines']) || ! is_array($data['lines'])) {
            Pos::fail(400, 'Нет строк в документе');
        }
        $result = [];
        foreach ($data['lines'] as $item) {
            $product = $this->findProduct($item['productId'] ?? null);
            $qty = $item['qty'] ?? null;
            if (! Pos::isNumber($qty) || (! ($qty > 0) && ! ($data['kind'] === 'inventory' && $qty == 0))) {
                Pos::fail(400, 'Неверное количество: '.$product->name);
            }
            foreach ($result as $line) {
                if ($line->productId === $product->id) {
                    Pos::fail(400, 'Товар повторяется: '.$product->name);
                }
            }
            $price = $product->cost;
            if (isset($item['price'])) {
                if (! Pos::isNumber($item['price']) || $item['price'] < 0) {
                    Pos::fail(400, 'Неверная цена: '.$product->name);
                }
                $price = $item['price'];
            }
            $result[] = (object) ['productId' => $product->id, 'qty' => Pos::round3($qty), 'price' => Pos::round($price), 'expected' => null];
        }

        return $result;
    }

    private function checkDocInput(array $data): void
    {
        if (! in_array($data['kind'] ?? null, self::EDITABLE_KINDS, true)) {
            Pos::fail(400, 'Неверный вид документа');
        }
        if (empty($data['date'])) {
            Pos::fail(400, 'Нужна дата');
        }
        $this->findWarehouse($data['warehouseId'] ?? null);
        if (in_array($data['kind'], self::SUPPLIER_KINDS, true) && empty($data['supplierId'])) {
            Pos::fail(400, 'Нужен поставщик');
        }
        if ($data['kind'] === 'processing') {
            if (empty($data['outputProductId'])) {
                Pos::fail(400, 'Нужен товар-результат переработки');
            }
            if (! ((float) ($data['outputQty'] ?? 0) > 0)) {
                Pos::fail(400, 'Нужен выход переработки');
            }
            foreach ($data['lines'] ?? [] as $item) {
                if (($item['productId'] ?? null) === $data['outputProductId']) {
                    Pos::fail(400, 'Результат не может быть среди сырья');
                }
            }
        }
        if ($data['kind'] === 'writeoff' && empty($data['reason'])) {
            Pos::fail(400, 'Нужна причина списания');
        }
        if ($data['kind'] === 'transfer') {
            if (empty($data['toWarehouseId'])) {
                Pos::fail(400, 'Нужен склад-получатель');
            }
            $this->findWarehouse($data['toWarehouseId']);
            if ($data['toWarehouseId'] === $data['warehouseId']) {
                Pos::fail(400, 'Склады должны различаться');
            }
        }
    }

    private function fillDoc(stdClass $doc, array $data): void
    {
        $this->checkDocInput($data);
        $supplierKind = in_array($data['kind'], self::SUPPLIER_KINDS, true);
        if ($supplierKind && ! $this->db()->find('suppliers', $data['supplierId'])) {
            Pos::fail(404, 'Поставщик не найден');
        }
        $doc->kind = $data['kind'];
        $doc->date = $data['date'];
        $doc->warehouseId = $data['warehouseId'];
        $doc->toWarehouseId = $data['kind'] === 'transfer' && ! empty($data['toWarehouseId']) ? $data['toWarehouseId'] : null;
        $doc->supplierId = $supplierKind && ! empty($data['supplierId']) ? $data['supplierId'] : null;
        $doc->reason = (string) ($data['reason'] ?? '');
        $doc->comment = (string) ($data['comment'] ?? '');
        $doc->responsible = trim((string) ($data['responsible'] ?? ''));
        $doc->lines = $this->buildDocLines($data);
        $doc->amount = self::docAmount($doc->lines);
        $doc->outputProductId = null;
        $doc->outputQty = 0;
        if ($data['kind'] === 'processing' && ! empty($data['outputProductId'])) {
            $this->findProduct($data['outputProductId']);
            $doc->outputProductId = $data['outputProductId'];
            $doc->outputQty = Pos::round3((float) $data['outputQty']);
        }
    }

    private function lastReceiptPrice(int $productId): ?float
    {
        $price = null;
        foreach ($this->sortedPosted() as $doc) {
            if ($doc->kind === 'receipt') {
                foreach ($doc->lines as $line) {
                    if ($line->productId === $productId) {
                        $price = (float) $line->price;
                    }
                }
            }
        }

        return $price;
    }

    private function refreshCosts(stdClass $doc): void
    {
        foreach ($doc->lines as $line) {
            $price = $this->lastReceiptPrice($line->productId);
            if ($price !== null) {
                $this->findProduct($line->productId)->cost = $price;
            }
        }
    }

    private static function isLater(stdClass $doc, stdClass $base): bool
    {
        if ($doc->date !== $base->date) {
            return $doc->date > $base->date;
        }

        return $doc->id > $base->id;
    }

    private function checkUnpost(stdClass $doc): void
    {
        $effects = self::docEffects($doc);
        foreach ($this->db()->all('stockDocs') as $other) {
            if ($other->status === 'posted' && $other->kind === 'inventory' && $other->id !== $doc->id && self::isLater($other, $doc)) {
                foreach ($effects as $effect) {
                    if ($effect['warehouseId'] !== $other->warehouseId) {
                        continue;
                    }
                    foreach ($other->lines as $line) {
                        if ($line->productId === $effect['productId']) {
                            Pos::fail(409, 'Позже проведена инвентаризация №'.$other->number.', сначала отмените её');
                        }
                    }
                }
            }
        }
        $list = $this->sortedPosted();
        foreach ($effects as $effect) {
            if ($effect['qty'] <= 0) {
                continue;
            }
            $withDoc = 0.0;
            $without = 0.0;
            foreach ($list as $other) {
                foreach (self::docEffects($other) as $item) {
                    if ($item['productId'] === $effect['productId'] && $item['warehouseId'] === $effect['warehouseId']) {
                        $withDoc += $item['qty'];
                        if ($other->id !== $doc->id) {
                            $without += $item['qty'];
                        }
                    }
                }
                if (self::isLater($other, $doc) && Pos::round3($without) < 0 && Pos::round3($withDoc) >= 0) {
                    Pos::fail(409, 'Отмена уведёт в минус «'.$this->findProduct($effect['productId'])->name.'» в документе №'.$other->number);
                }
            }
        }
    }

    private function postDoc(stdClass $doc): void
    {
        if ($doc->kind === 'inventory') {
            foreach ($doc->lines as $line) {
                $line->expected = $this->balanceOf($line->productId, $doc->warehouseId);
                $line->price = $this->findProduct($line->productId)->cost;
            }
            $doc->amount = self::docAmount(array_map(
                fn (stdClass $line): stdClass => (object) ['qty' => Pos::round3($line->qty - $line->expected), 'price' => $line->price],
                $doc->lines,
            ));
        }
        $doc->status = 'posted';
        $doc->postedAt = Pos::now();
        if ($doc->kind === 'receipt') {
            $this->refreshCosts($doc);
        }
    }

    /**
     * @param  list<stdClass>  $lines
     */
    private function writeRecipeDoc(stdClass $order, array $lines, string $kind, string $reason): bool
    {
        $totals = [];
        foreach ($lines as $line) {
            $recipe = $this->db()->find('recipes', $line->dishId);
            if ($recipe) {
                foreach ($recipe->items as $item) {
                    $totals[$item->productId] = ($totals[$item->productId] ?? 0) + $item->qty * $line->qty;
                }
            }
        }
        $docLines = [];
        foreach ($totals as $productId => $qty) {
            $product = $this->db()->find('products', $productId);
            if ($product) {
                $docLines[] = (object) ['productId' => $product->id, 'qty' => Pos::round3($qty), 'price' => $product->cost, 'expected' => null];
            }
        }
        if (! $docLines) {
            return false;
        }
        $now = Pos::now();
        $this->db()->add('stockDocs', (object) [
            'id' => $this->db()->next('stockDoc'), 'number' => $this->db()->next('stockDocNumber'), 'kind' => $kind,
            'status' => 'posted', 'date' => $now, 'warehouseId' => 1, 'toWarehouseId' => null, 'supplierId' => null,
            'reason' => $reason, 'comment' => 'Заказ №'.$order->number, 'orderId' => $order->id, 'lines' => $docLines,
            'amount' => self::docAmount($docLines), 'createdBy' => $this->pos->userId(), 'createdAt' => $now, 'postedAt' => $now,
        ]);

        return true;
    }

    public function writeSale(stdClass $order): bool
    {
        $live = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));

        return $this->writeRecipeDoc($order, $live, 'sale', 'Продажа');
    }

    public function writeRefundStock(stdClass $order, array $lines): bool
    {
        return $this->writeRecipeDoc($order, $lines, 'refund', 'Возврат');
    }

    // ---------------------------------------------------------------- api

    private static function checkProduct(array $data): void
    {
        if (empty($data['name']) || ! is_string($data['name']) || trim($data['name']) === '') {
            Pos::fail(400, 'Нужно название товара');
        }
        if (! in_array($data['unit'] ?? null, ['кг', 'л', 'шт'], true)) {
            Pos::fail(400, 'Неверная единица');
        }
        if (! Pos::isNumber($data['minStock'] ?? null) || ! ($data['minStock'] >= 0) || ! Pos::isNumber($data['cost'] ?? null) || ! ($data['cost'] >= 0)) {
            Pos::fail(400, 'Неверные числа');
        }
    }

    public function products(): array
    {
        $this->pos->requireRight('warehouse.view');

        return $this->db()->all('products');
    }

    public function createProduct(array $data): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        self::checkProduct($data);

        return $this->db()->add('products', (object) [
            'id' => $this->db()->next('product'), 'name' => trim($data['name']), 'unit' => $data['unit'],
            'category' => (string) ($data['category'] ?? ''), 'minStock' => $data['minStock'], 'cost' => Pos::round($data['cost']),
        ]);
    }

    public function updateProduct(int $id, array $data): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        $product = $this->findProduct($id);
        $next = array_merge((array) $product, $data);
        self::checkProduct($next);
        $product->name = trim($next['name']);
        $product->unit = $next['unit'];
        $product->category = (string) $next['category'];
        $product->minStock = $next['minStock'];
        $product->cost = Pos::round($next['cost']);

        return $product;
    }

    public function warehouses(): array
    {
        return $this->db()->all('warehouses');
    }

    public function suppliers(): array
    {
        $this->pos->requireRight('warehouse.view');

        return $this->db()->all('suppliers');
    }

    public function createSupplier(array $data): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        if (empty($data['name']) || ! is_string($data['name']) || trim($data['name']) === '') {
            Pos::fail(400, 'Нужно название поставщика');
        }

        return $this->db()->add('suppliers', (object) [
            'id' => $this->db()->next('supplier'), 'name' => trim($data['name']),
            'phone' => (string) ($data['phone'] ?? ''), 'inn' => (string) ($data['inn'] ?? ''),
        ]);
    }

    public function recipes(): array
    {
        $this->pos->requireRight('warehouse.view');

        return $this->db()->all('recipes');
    }

    public function saveRecipe(int $dishId, mixed $items): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        if (! $this->pos->dish($dishId)) {
            Pos::fail(404, 'Блюдо не найдено');
        }
        $clean = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $this->findProduct($item['productId'] ?? null);
            if (! Pos::isNumber($item['qty'] ?? null) || ! ($item['qty'] > 0)) {
                Pos::fail(400, 'Неверное количество в техкарте');
            }
            foreach ($clean as $entry) {
                if ($entry->productId === $item['productId']) {
                    Pos::fail(400, 'Товар повторяется в техкарте');
                }
            }
            $clean[] = (object) ['productId' => $item['productId'], 'qty' => Pos::round3($item['qty'])];
        }
        $recipe = (object) ['dishId' => $dishId, 'items' => $clean];
        $existing = $this->db()->find('recipes', $dishId);
        if ($existing) {
            $this->db()->remove('recipes', $existing);
        }
        if ($clean) {
            $this->db()->add('recipes', $recipe);
        }

        return $recipe;
    }

    public function docs(array $query): array
    {
        $this->pos->requireRight('warehouse.view');
        $period = Pos::checkPeriod($query);
        $kind = $query['kind'] ?? null;
        $list = array_values(array_filter(
            $this->db()->all('stockDocs'),
            fn (stdClass $doc): bool => Pos::inPeriod($doc->date, $period) && (! $kind || $doc->kind === $kind),
        ));
        usort($list, fn (stdClass $a, stdClass $b): int => strcmp($b->date, $a->date) ?: $b->id <=> $a->id);

        return $list;
    }

    public function doc(int $id): stdClass
    {
        $this->pos->requireRight('warehouse.view');

        return $this->findDoc($id);
    }

    public function createDoc(array $data): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        $now = Pos::now();
        $doc = (object) [
            'id' => 0, 'number' => 0, 'kind' => $data['kind'] ?? null, 'status' => 'draft', 'date' => $data['date'] ?? null,
            'warehouseId' => $data['warehouseId'] ?? null, 'toWarehouseId' => null, 'supplierId' => null, 'reason' => '',
            'comment' => '', 'orderId' => null, 'lines' => [], 'amount' => 0, 'createdBy' => $this->pos->userId(),
            'createdAt' => $now, 'postedAt' => null,
        ];
        $this->fillDoc($doc, $data);
        $doc->id = $this->db()->next('stockDoc');
        $doc->number = $this->db()->next('stockDocNumber');

        return $this->db()->add('stockDocs', $doc);
    }

    public function updateDoc(int $id, array $data): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        $doc = $this->findDoc($id);
        if ($doc->status !== 'draft') {
            Pos::fail(409, 'Документ проведён, сначала отмените проведение');
        }
        $this->fillDoc($doc, $data);

        return $doc;
    }

    public function deleteDoc(int $id): void
    {
        $this->pos->requireRight('warehouse.edit');
        $doc = $this->findDoc($id);
        if ($doc->status !== 'draft') {
            Pos::fail(409, 'Удалить можно только черновик');
        }
        $this->db()->remove('stockDocs', $doc);
    }

    public function post(int $id): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        $doc = $this->findDoc($id);
        if ($doc->status === 'posted') {
            Pos::fail(409, 'Документ уже проведён');
        }
        $this->postDoc($doc);

        return $doc;
    }

    public function unpost(int $id): stdClass
    {
        $this->pos->requireRight('warehouse.edit');
        $doc = $this->findDoc($id);
        if ($doc->status !== 'posted') {
            Pos::fail(409, 'Документ не проведён');
        }
        if ($doc->kind === 'sale' || $doc->kind === 'refund') {
            Pos::fail(409, 'Списание продажи создаётся оплатой заказа');
        }
        $this->checkUnpost($doc);
        $doc->status = 'draft';
        $doc->postedAt = null;
        if ($doc->kind === 'receipt') {
            $this->refreshCosts($doc);
        }
        if ($doc->kind === 'inventory') {
            foreach ($doc->lines as $line) {
                $line->expected = null;
            }
            $doc->amount = 0;
        }

        return $doc;
    }

    public function stock(mixed $warehouseId): array
    {
        $this->pos->requireRight('warehouse.view');
        if ($warehouseId !== null) {
            $this->findWarehouse($warehouseId);
        }
        $map = $this->balanceMap();
        $result = [];
        foreach ($this->db()->all('products') as $product) {
            $qty = self::readBalance($map, $product->id, $warehouseId);
            $result[] = [
                'productId' => $product->id, 'name' => $product->name, 'unit' => $product->unit, 'category' => $product->category,
                'warehouseId' => $warehouseId, 'qty' => $qty, 'cost' => $product->cost, 'amount' => Pos::round($qty * $product->cost),
            ];
        }

        return $result;
    }

    public function lowStock(): array
    {
        $this->pos->requireRight('warehouse.view');
        $map = $this->balanceMap();
        $result = [];
        foreach ($this->db()->all('products') as $product) {
            $qty = self::readBalance($map, $product->id, null);
            if ($qty < $product->minStock) {
                $result[] = [
                    'productId' => $product->id, 'name' => $product->name, 'unit' => $product->unit, 'qty' => $qty,
                    'minStock' => $product->minStock, 'shortage' => Pos::round3($product->minStock - $qty),
                ];
            }
        }
        usort($result, fn (array $a, array $b): int => ($a['minStock'] ? $a['qty'] / $a['minStock'] : 0) <=> ($b['minStock'] ? $b['qty'] / $b['minStock'] : 0));

        return $result;
    }

    public function movement(array $query): array
    {
        $this->pos->requireRight('warehouse.view');
        $period = Pos::checkPeriod($query);
        $product = $this->findProduct($query['productId'] ?? null);
        $warehouseId = null;
        if (isset($query['warehouseId'])) {
            $this->findWarehouse($query['warehouseId']);
            $warehouseId = $query['warehouseId'];
        }
        $opening = 0.0;
        $incoming = 0.0;
        $outgoing = 0.0;
        $moves = [];
        foreach ($this->sortedPosted() as $doc) {
            if ($doc->date > $period['to']) {
                continue;
            }
            foreach (self::docEffects($doc) as $effect) {
                if ($effect['productId'] !== $product->id || ($warehouseId !== null && $effect['warehouseId'] !== $warehouseId)) {
                    continue;
                }
                if ($doc->date < $period['from']) {
                    $opening += $effect['qty'];

                    continue;
                }
                if ($warehouseId === null && $doc->kind === 'transfer') {
                    continue;
                }
                if ($effect['qty'] > 0) {
                    $incoming += $effect['qty'];
                } else {
                    $outgoing -= $effect['qty'];
                }
                $moves[] = ['docId' => $doc->id, 'number' => $doc->number, 'kind' => $doc->kind, 'date' => $doc->date, 'warehouseId' => $effect['warehouseId'], 'qty' => $effect['qty'], 'balance' => 0];
            }
        }
        $balance = Pos::round3($opening);
        foreach ($moves as $index => $move) {
            $balance = Pos::round3($balance + $move['qty']);
            $moves[$index]['balance'] = $balance;
        }

        return [
            'productId' => $product->id, 'name' => $product->name, 'unit' => $product->unit, 'warehouseId' => $warehouseId,
            'from' => $period['from'], 'to' => $period['to'], 'opening' => Pos::round3($opening), 'incoming' => Pos::round3($incoming),
            'outgoing' => Pos::round3($outgoing), 'closing' => $balance, 'moves' => $moves,
        ];
    }
}
