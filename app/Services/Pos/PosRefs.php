<?php

namespace App\Services\Pos;

use App\Models\User;
use App\Services\AccessService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use stdClass;

/**
 * Editable references, employees and roles.
 */
class PosRefs
{
    private const RANKS = ['waiter' => 1, 'cook' => 1, 'courier' => 1, 'storekeeper' => 1, 'cashier' => 2, 'manager' => 3, 'owner' => 4];

    public function __construct(
        private readonly Pos $pos,
        private readonly AccessService $access,
    ) {}

    private function db(): PosDb
    {
        return $this->pos->db;
    }

    private function findIn(string $kind, mixed $id, string $message): stdClass
    {
        $item = Pos::isInteger($id) ? $this->db()->find($kind, (int) $id) : null;

        return $item ?? Pos::fail(404, $message);
    }

    private static function put(PosDb $db, string $kind, stdClass $item): stdClass
    {
        $existing = $db->find($kind, $item->id);
        if ($existing) {
            foreach (array_keys(get_object_vars($existing)) as $key) {
                unset($existing->{$key});
            }
            foreach (get_object_vars($item) as $key => $value) {
                $existing->{$key} = $value;
            }

            return $existing;
        }

        return $db->add($kind, $item);
    }

    private static function has(array $data, string $key): bool
    {
        return array_key_exists($key, $data);
    }

    // ---------------------------------------------------------------- builders

    private function buildCategory(array $data, ?stdClass $base): stdClass
    {
        $categories = $this->db()->all('categories');
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($categories), 'name' => '', 'parentId' => null, 'color' => '#6b6f8f', 'order' => count($categories) + 1];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'parentId')) {
            $item->parentId = $data['parentId'];
        }
        if ($item->parentId !== null) {
            if (! $this->db()->find('categories', $item->parentId)) {
                Pos::fail(400, 'Нет родительской категории');
            }
            $cursor = $item->parentId;
            while ($cursor !== null) {
                if ($cursor === $item->id) {
                    Pos::fail(400, 'Категория не может быть внутри себя');
                }
                $parent = $this->db()->find('categories', $cursor);
                $cursor = $parent ? $parent->parentId : null;
            }
        }
        if (self::has($data, 'color')) {
            $item->color = Pos::requireText($data['color'], 'Нужен цвет');
        }
        if (self::has($data, 'order')) {
            $item->order = Pos::requireNumber($data['order'], 0, 'Неверный порядок');
        }

        return $item;
    }

    private static function defaultCookMinutes(int $stationId): int
    {
        return match ($stationId) {
            3 => 3,
            2 => 10,
            default => 15,
        };
    }

    private function checkStation(mixed $stationId): ?int
    {
        if ($stationId === null) {
            return null;
        }
        if (! Pos::isInteger($stationId) || ! $this->db()->find('kitchenStations', (int) $stationId)) {
            Pos::fail(400, 'Неверный цех');
        }

        return (int) $stationId;
    }

    private function buildDish(array $data, ?stdClass $base): stdClass
    {
        $dish = $base ? PosDb::copy($base) : (object) [
            'id' => Pos::nextIdOf($this->db()->all('dishes')), 'categoryId' => 0, 'name' => '', 'price' => 0, 'stop' => false,
            'station' => 'kitchen', 'modifierGroupIds' => [], 'byWeight' => false, 'stationId' => 1, 'cookMinutes' => 15,
            'active' => true, 'remaining' => null,
        ];
        if (self::has($data, 'name') || ! $base) {
            $dish->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'price') || ! $base) {
            $dish->price = Pos::requireNumber($data['price'] ?? null, 0, 'Неверная цена');
        }
        if (self::has($data, 'categoryId') || ! $base) {
            $this->findIn('categories', $data['categoryId'] ?? null, 'Категория не найдена');
            $dish->categoryId = (int) $data['categoryId'];
        }
        if (self::has($data, 'byWeight')) {
            $dish->byWeight = (bool) $data['byWeight'];
        }
        if (self::has($data, 'modifierGroupIds') && is_array($data['modifierGroupIds'])) {
            foreach ($data['modifierGroupIds'] as $id) {
                $this->findIn('modifierGroups', $id, 'Схема модификаторов не найдена');
            }
            $dish->modifierGroupIds = array_values($data['modifierGroupIds']);
        }
        if (self::has($data, 'stationId') || ! $base) {
            $stationId = $this->checkStation($data['stationId'] ?? null) ?? Pos::fail(400, 'Нужен цех');
            $dish->stationId = $stationId;
        }
        $dish->station = $dish->stationId === 3 ? 'bar' : 'kitchen';
        if (self::has($data, 'cookMinutes')) {
            $dish->cookMinutes = Pos::requireNumber($data['cookMinutes'], 0, 'Неверное время готовки');
        } elseif (! $base) {
            $dish->cookMinutes = self::defaultCookMinutes($dish->stationId);
        }
        if (self::has($data, 'active')) {
            $dish->active = (bool) $data['active'];
        }
        if (self::has($data, 'variants') && is_array($data['variants'])) {
            $next = 1;
            foreach ($data['variants'] as $item) {
                if (! empty($item['id']) && $item['id'] >= $next) {
                    $next = $item['id'] + 1;
                }
            }
            $list = [];
            foreach ($data['variants'] as $item) {
                $name = Pos::requireText($item['name'] ?? null, 'Нужно название варианта');
                $price = Pos::requireNumber($item['price'] ?? null, 0, 'Цена варианта от 0');
                $id = $item['id'] ?? null;
                if (! $id) {
                    $id = $next++;
                }
                $list[] = (object) ['id' => $id, 'name' => $name, 'price' => $price];
            }
            $dish->variants = $list;
        }

        return $dish;
    }

    private function buildGroup(array $data, ?stdClass $base): stdClass
    {
        $group = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->db()->all('modifierGroups')), 'name' => '', 'min' => 0, 'max' => 1, 'modifiers' => []];
        if (self::has($data, 'name') || ! $base) {
            $group->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'min')) {
            $group->min = Pos::requireNumber($data['min'], 0, 'Неверный минимум');
        }
        if (self::has($data, 'max')) {
            $group->max = Pos::requireNumber($data['max'], 1, 'Неверный максимум');
        }
        if (self::has($data, 'modifiers') && is_array($data['modifiers'])) {
            $all = [];
            foreach ($this->db()->all('modifierGroups') as $entry) {
                foreach ($entry->modifiers as $modifier) {
                    $all[] = $modifier;
                }
            }
            $nextId = Pos::nextIdOf($all);
            $list = [];
            foreach ($data['modifiers'] as $item) {
                $id = $nextId;
                $known = false;
                foreach ($group->modifiers as $entry) {
                    if (isset($item['id']) && $entry->id === $item['id']) {
                        $known = true;
                    }
                }
                if ($known) {
                    $id = $item['id'];
                } else {
                    $nextId++;
                }
                $list[] = (object) [
                    'id' => $id, 'groupId' => $group->id,
                    'name' => Pos::requireText($item['name'] ?? null, 'Нужно название модификатора'),
                    'price' => Pos::requireNumber($item['price'] ?? null, 0, 'Неверная цена модификатора'),
                ];
            }
            $group->modifiers = $list;
        }
        if ($group->min > $group->max) {
            Pos::fail(400, 'Минимум больше максимума');
        }
        if ($group->min > count($group->modifiers)) {
            Pos::fail(400, 'Модификаторов меньше минимума');
        }

        return $group;
    }

    private function buildTable(array $data, ?stdClass $base): stdClass
    {
        $table = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->pos->allTables()), 'hallId' => 0, 'name' => '', 'x' => 0, 'y' => 0, 'w' => 14, 'h' => 18, 'seats' => 4];
        if (self::has($data, 'hallId') || ! $base) {
            $this->findIn('halls', $data['hallId'] ?? null, 'Зал не найден');
            $table->hallId = (int) $data['hallId'];
        }
        if (self::has($data, 'name') || ! $base) {
            $table->name = Pos::requireText(isset($data['name']) ? (string) $data['name'] : null, 'Нужен номер стола');
        }
        if (self::has($data, 'seats')) {
            $table->seats = Pos::requireNumber($data['seats'], 1, 'Мест не меньше одного');
        }
        foreach (['x' => [0, 'Неверная позиция'], 'y' => [0, 'Неверная позиция'], 'w' => [1, 'Неверный размер'], 'h' => [1, 'Неверный размер']] as $key => [$min, $message]) {
            if (self::has($data, $key)) {
                $table->{$key} = Pos::requireNumber($data[$key], $min, $message);
            }
        }
        foreach ($this->pos->allTables() as $other) {
            if ($other->name === $table->name && $other->id !== $table->id) {
                Pos::fail(409, 'Стол с таким номером уже есть');
            }
        }

        return $table;
    }

    private static function buildDiscount(array $data, ?stdClass $base, int $id): stdClass
    {
        $item = $base ? PosDb::copy($base) : (object) ['id' => $id, 'name' => '', 'kind' => 'percent', 'value' => 0];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'kind')) {
            if (! in_array($data['kind'], ['percent', 'fixed'], true)) {
                Pos::fail(400, 'Неверный вид');
            }
            $item->kind = $data['kind'];
        }
        if (self::has($data, 'value') || ! $base) {
            $item->value = Pos::requireNumber($data['value'] ?? null, 0, 'Неверное значение');
        }
        if (! ($item->value > 0) || ($item->kind === 'percent' && $item->value > 100)) {
            Pos::fail(400, 'Неверное значение');
        }

        return $item;
    }

    private function buildReason(array $data, ?stdClass $base): stdClass
    {
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->db()->all('deleteReasons')), 'name' => '', 'forPrinted' => true, 'forUnprinted' => true, 'forPrecheck' => true];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        foreach (['forPrinted', 'forUnprinted', 'forPrecheck'] as $key) {
            if (self::has($data, $key)) {
                $item->{$key} = (bool) $data[$key];
            }
        }

        return $item;
    }

    private function buildPayType(array $data, ?stdClass $base): stdClass
    {
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->db()->all('payTypes')), 'name' => '', 'kind' => 'card'];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'kind')) {
            if (! in_array($data['kind'], ['cash', 'card', 'online'], true)) {
                Pos::fail(400, 'Неверный вид оплаты');
            }
            $item->kind = $data['kind'];
        }

        return $item;
    }

    private function buildZone(array $data, ?stdClass $base): stdClass
    {
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->db()->all('deliveryZones')), 'name' => '', 'fee' => 0, 'minOrder' => 0];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'fee')) {
            $item->fee = Pos::requireNumber($data['fee'], 0, 'Неверная стоимость доставки');
        }
        if (self::has($data, 'minOrder')) {
            $item->minOrder = Pos::requireNumber($data['minOrder'], 0, 'Неверная минимальная сумма');
        }

        return $item;
    }

    private function buildTax(array $data, ?stdClass $base): stdClass
    {
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($this->db()->all('taxes')), 'name' => '', 'rate' => 0, 'included' => false, 'active' => true];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'rate') || ! $base) {
            $item->rate = Pos::requireNumber($data['rate'] ?? null, 0, 'Ставка от 0');
            if ($item->rate > 100) {
                Pos::fail(400, 'Ставка не больше 100');
            }
        }
        foreach (['included', 'active'] as $key) {
            if (self::has($data, $key)) {
                $item->{$key} = (bool) $data[$key];
            }
        }

        return $item;
    }

    private function buildPrinter(array $data, ?stdClass $base): stdClass
    {
        $printers = $this->db()->all('printers');
        $item = $base ? PosDb::copy($base) : (object) ['id' => Pos::nextIdOf($printers), 'name' => '', 'address' => '', 'kind' => 'receipt', 'main' => false, 'active' => true];
        if (self::has($data, 'name') || ! $base) {
            $item->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
        }
        if (self::has($data, 'address') || ! $base) {
            $item->address = Pos::requireText($data['address'] ?? null, 'Нужен ID принтера');
        }
        if (self::has($data, 'kind')) {
            if (! in_array($data['kind'], ['receipt', 'kitchen'], true)) {
                Pos::fail(400, 'Неверный вид принтера');
            }
            $item->kind = $data['kind'];
        }
        foreach (['main', 'active'] as $key) {
            if (self::has($data, $key)) {
                $item->{$key} = (bool) $data[$key];
            }
        }
        if ($item->main && $item->kind !== 'receipt') {
            Pos::fail(400, 'Главным может быть только принтер чеков');
        }
        foreach ($printers as $other) {
            if ($other->address === $item->address && $other->id !== $item->id) {
                Pos::fail(409, 'Принтер с таким ID уже есть');
            }
        }
        if ($item->main) {
            foreach ($printers as $other) {
                if ($other->id !== $item->id) {
                    $other->main = false;
                }
            }
        }

        return $item;
    }

    // ---------------------------------------------------------------- refs api

    public function list(string $kind): array
    {
        if ($kind === 'tables') {
            return $this->pos->allTables();
        }

        return $this->db()->all($kind);
    }

    public function save(string $kind, ?int $id, array $data): stdClass
    {
        $this->pos->requireRight('refs.edit');
        $db = $this->db();
        switch ($kind) {
            case 'categories':
                $base = $id !== null ? $this->findIn('categories', $id, 'Категория не найдена') : null;
                $item = self::put($db, 'categories', $this->buildCategory($data, $base));
                $sorted = $db->all('categories');
                usort($sorted, fn (stdClass $a, stdClass $b): int => $a->order <=> $b->order);
                $db->replace('categories', $sorted);

                return $item;
            case 'dishes':
                $base = $id !== null ? $this->findIn('dishes', $id, 'Блюдо не найдено') : null;

                return self::put($db, 'dishes', $this->buildDish($data, $base));
            case 'modifierGroups':
                $base = $id !== null ? $this->findIn('modifierGroups', $id, 'Схема не найдена') : null;

                return self::put($db, 'modifierGroups', $this->buildGroup($data, $base));
            case 'halls':
                $hall = $id !== null ? $this->findIn('halls', $id, 'Зал не найден') : (object) ['id' => Pos::nextIdOf($db->all('halls')), 'name' => '', 'tables' => []];
                if (self::has($data, 'name') || $id === null) {
                    $hall->name = Pos::requireText($data['name'] ?? null, 'Нужно название');
                }

                return $id === null ? $db->add('halls', $hall) : $hall;
            case 'tables':
                $base = null;
                if ($id !== null) {
                    $base = $this->pos->findTable($id) ?? Pos::fail(404, 'Стол не найден');
                }
                $table = $this->buildTable($data, $base);
                foreach ($db->all('halls') as $hall) {
                    $hall->tables = array_values(array_filter($hall->tables, fn (stdClass $entry): bool => $entry->id !== $table->id));
                }
                $this->findIn('halls', $table->hallId, 'Зал не найден')->tables[] = $table;

                return $table;
            case 'deleteReasons':
                $base = $id !== null ? $this->findIn('deleteReasons', $id, 'Причина не найдена') : null;

                return self::put($db, 'deleteReasons', $this->buildReason($data, $base));
            case 'payTypes':
                $base = $id !== null ? $this->findIn('payTypes', $id, 'Тип оплаты не найден') : null;
                $item = $this->buildPayType($data, $base);
                $cash = array_filter($db->all('payTypes'), fn (stdClass $entry): bool => $entry->kind === 'cash');
                if ($base && $base->kind === 'cash' && $item->kind !== 'cash' && count($cash) === 1) {
                    Pos::fail(409, 'Нужен хотя бы один тип «Наличные»');
                }

                return self::put($db, 'payTypes', $item);
            case 'discounts':
            case 'markups':
                $base = $id !== null ? $this->findIn($kind, $id, 'Не найдено') : null;

                return self::put($db, $kind, self::buildDiscount($data, $base, Pos::nextIdOf($db->all($kind))));
            case 'deliveryZones':
                $base = $id !== null ? $this->findIn('deliveryZones', $id, 'Зона не найдена') : null;

                return self::put($db, 'deliveryZones', $this->buildZone($data, $base));
            case 'taxes':
                $base = $id !== null ? $this->findIn('taxes', $id, 'Налог не найден') : null;

                return self::put($db, 'taxes', $this->buildTax($data, $base));
            case 'printers':
                $base = $id !== null ? $this->findIn('printers', $id, 'Принтер не найден') : null;

                return self::put($db, 'printers', $this->buildPrinter($data, $base));
        }
        Pos::fail(400, 'Неизвестный справочник');
    }

    private function removeFrom(string $kind, int $id, string $message): void
    {
        $this->db()->remove($kind, $this->findIn($kind, $id, $message));
    }

    public function delete(string $kind, int $id): void
    {
        $this->pos->requireRight('refs.edit');
        $db = $this->db();
        $openOrders = $this->pos->openOrders();
        switch ($kind) {
            case 'categories':
                foreach ($db->all('categories') as $item) {
                    if ($item->parentId === $id) {
                        Pos::fail(409, 'В категории есть блюда или подкатегории');
                    }
                }
                foreach ($db->all('dishes') as $item) {
                    if ($item->categoryId === $id) {
                        Pos::fail(409, 'В категории есть блюда или подкатегории');
                    }
                }
                $this->removeFrom('categories', $id, 'Категория не найдена');

                return;
            case 'dishes':
                foreach ($openOrders as $order) {
                    foreach ($order->lines as $line) {
                        if ($line->dishId === $id && ! $line->deleted) {
                            Pos::fail(409, 'Блюдо есть в открытых заказах');
                        }
                    }
                }
                $this->removeFrom('dishes', $id, 'Блюдо не найдено');

                return;
            case 'modifierGroups':
                foreach ($db->all('dishes') as $dish) {
                    if (in_array($id, $dish->modifierGroupIds, true)) {
                        Pos::fail(409, 'Схема привязана к блюдам');
                    }
                }
                $this->removeFrom('modifierGroups', $id, 'Схема не найдена');

                return;
            case 'halls':
                if ($this->findIn('halls', $id, 'Зал не найден')->tables) {
                    Pos::fail(409, 'В зале есть столы');
                }
                $this->removeFrom('halls', $id, 'Зал не найден');

                return;
            case 'tables':
                foreach ($openOrders as $order) {
                    if ($order->tableId === $id) {
                        Pos::fail(409, 'На столе открыт заказ');
                    }
                }
                foreach ($db->all('halls') as $hall) {
                    foreach ($hall->tables as $table) {
                        if ($table->id === $id) {
                            $hall->tables = array_values(array_filter($hall->tables, fn (stdClass $entry): bool => $entry->id !== $id));

                            return;
                        }
                    }
                }
                Pos::fail(404, 'Стол не найден');
            case 'payTypes':
                $item = $this->findIn('payTypes', $id, 'Тип оплаты не найден');
                $cash = array_filter($db->all('payTypes'), fn (stdClass $entry): bool => $entry->kind === 'cash');
                if ($item->kind === 'cash' && count($cash) === 1) {
                    Pos::fail(409, 'Нужен хотя бы один тип «Наличные»');
                }
                $db->remove('payTypes', $item);

                return;
            case 'deliveryZones':
                foreach ($db->all('deliveries') as $record) {
                    if ($record->zoneId === $id && ! in_array($record->status, ['done', 'cancelled'], true)) {
                        Pos::fail(409, 'В зоне есть активные доставки');
                    }
                }
                $this->removeFrom('deliveryZones', $id, 'Зона не найдена');

                return;
            case 'deleteReasons':
            case 'discounts':
            case 'markups':
            case 'printers':
            case 'taxes':
                $messages = ['deleteReasons' => 'Причина не найдена', 'discounts' => 'Скидка не найдена', 'markups' => 'Наценка не найдена', 'printers' => 'Принтер не найден', 'taxes' => 'Налог не найден'];
                $this->removeFrom($kind, $id, $messages[$kind]);

                return;
        }
        Pos::fail(400, 'Неизвестный справочник');
    }

    // ---------------------------------------------------------------- staff

    private static function rank(string $role): int
    {
        return self::RANKS[$role] ?? 0;
    }

    private function canAssign(string $role): bool
    {
        return self::rank($role) < self::rank((string) $this->pos->user()->role);
    }

    private function role(mixed $id): ?stdClass
    {
        return is_string($id) ? $this->db()->find('roles', $id) : null;
    }

    private function roleTitle(string $role): string
    {
        $found = $this->role($role);

        return $found ? $found->name : $role;
    }

    private function checkRole(mixed $role): string
    {
        if (! $this->role($role)) {
            Pos::fail(400, 'Неверная роль');
        }

        return $role;
    }

    private function checkAssign(string $role): void
    {
        if (! $this->canAssign($role)) {
            Pos::fail(403, 'Назначить роль «'.$this->roleTitle($role).'» может только тот, кто выше по должности');
        }
    }

    private function checkPin(mixed $pin, ?int $selfId): string
    {
        if (! is_string($pin) || ! preg_match('/^\d{4,8}$/', $pin)) {
            Pos::fail(400, 'PIN от 4 до 8 цифр');
        }
        $taken = User::query()->where('pin', $pin)->when($selfId !== null, fn ($query) => $query->where('id', '!=', $selfId))->exists();
        if ($taken) {
            Pos::fail(409, 'Такой PIN уже занят');
        }

        return $pin;
    }

    public function staffView(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'rights' => $this->access->rightsOf($user),
            'active' => (bool) $user->active, 'pinSet' => (string) $user->pin !== '', 'stationId' => $user->station_id,
        ];
    }

    public function staff(): array
    {
        $this->pos->requireRight('refs.edit');

        return User::query()->orderBy('id')->get()->map(fn (User $user): array => $this->staffView($user))->all();
    }

    public function createEmployee(array $data): array
    {
        $this->pos->requireRight('refs.edit');
        $name = Pos::requireText($data['name'] ?? null, 'Нужно имя');
        $role = $this->checkRole($data['role'] ?? null);
        $this->checkAssign($role);
        $pin = $this->checkPin($data['pin'] ?? null, null);
        $user = User::query()->create([
            'name' => $name,
            'email' => 'employee-'.Str::uuid().'@r-checker.local',
            'password' => Hash::make(Str::random(32)),
            'pin' => $pin,
            'role' => $role,
            'rights' => $this->access->roleRights($role),
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
            'station_id' => $this->checkStation($data['stationId'] ?? null),
        ]);

        return $this->staffView($user);
    }

    public function updateEmployee(int $id, array $data): array
    {
        $this->pos->requireRight('refs.edit');
        $user = User::query()->find($id) ?? Pos::fail(404, 'Сотрудник не найден');
        $me = $this->pos->user();
        if ($user->id !== $me->id && self::rank((string) $user->role) >= self::rank((string) $me->role)) {
            Pos::fail(403, 'Этого сотрудника может менять только тот, кто выше по должности');
        }
        if (array_key_exists('name', $data)) {
            $user->name = Pos::requireText($data['name'], 'Нужно имя');
        }
        if (array_key_exists('role', $data) && $data['role'] !== $user->role) {
            if ($user->role === 'owner') {
                Pos::fail(409, 'Владельца нельзя понизить');
            }
            $next = $this->checkRole($data['role']);
            $this->checkAssign($next);
            $user->role = $next;
            $user->rights = $this->access->roleRights($next);
        }
        if (array_key_exists('pin', $data) && $data['pin'] !== '' && $data['pin'] !== null) {
            $user->pin = $this->checkPin($data['pin'], $user->id);
        }
        if (array_key_exists('active', $data)) {
            if (! $data['active'] && $user->id === $me->id) {
                Pos::fail(409, 'Нельзя отключить себя');
            }
            $user->active = (bool) $data['active'];
        }
        if (array_key_exists('stationId', $data)) {
            $user->station_id = $this->checkStation($data['stationId']);
        }
        $user->save();

        return $this->staffView($user);
    }

    public function roles(): array
    {
        return $this->db()->all('roles');
    }

    public function updateRole(string $id, mixed $rights): stdClass
    {
        $this->pos->requireRight('refs.edit');
        $role = $this->role($id) ?? Pos::fail(404, 'Роль не найдена');
        if ($id === 'owner') {
            Pos::fail(409, 'Права владельца не меняются');
        }
        if (! $this->canAssign($id)) {
            Pos::fail(403, 'Права этой роли меняет только тот, кто выше по должности');
        }
        $list = [];
        foreach (is_array($rights) ? $rights : [] as $right) {
            if (! in_array($right, AccessService::RIGHTS, true)) {
                Pos::fail(400, 'Неизвестное право: '.$right);
            }
            if (! in_array($right, $list, true)) {
                $list[] = $right;
            }
        }
        if ($id === 'manager' && ! in_array('refs.edit', $list, true)) {
            Pos::fail(409, 'У менеджера должно остаться право refs.edit');
        }
        $role->rights = $list;
        User::query()->where('role', $id)->get()->each(function (User $user) use ($list): void {
            $user->rights = $list;
            $user->save();
        });

        return $role;
    }

    public function stations(): array
    {
        return $this->db()->all('kitchenStations');
    }
}
