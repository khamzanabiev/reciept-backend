<?php

namespace App\Services\Pos;

use App\Services\AccessService;
use stdClass;

/**
 * Delivery and pickup orders, customers and couriers.
 */
class PosDelivery
{
    private const STATUS_ORDER = ['new', 'accepted', 'confirmed', 'to_kitchen', 'cooking', 'cooked', 'assembling', 'assembled', 'courier', 'on_way', 'delivered', 'done'];

    private const OPTIONAL = ['accepted', 'confirmed', 'courier', 'delivered'];

    private const COURIER_STATUSES = ['courier', 'on_way', 'delivered'];

    private const NAMES = [
        'new' => 'Новый', 'accepted' => 'Принят', 'confirmed' => 'Подтверждён', 'to_kitchen' => 'Передан на кухню',
        'cooking' => 'Готовится', 'cooked' => 'Приготовлен', 'assembling' => 'Комплектуется', 'assembled' => 'Скомплектован',
        'courier' => 'У курьера', 'on_way' => 'В пути', 'delivered' => 'Доставлен', 'done' => 'Выполнен', 'cancelled' => 'Отменён',
    ];

    private const BONUS_RATE = 0.05;

    private const BONUS_SHARE = 0.5;

    public function __construct(private readonly Pos $pos) {}

    private function db(): PosDb
    {
        return $this->pos->db;
    }

    private static function statusIndex(string $status): int
    {
        $index = array_search($status, self::STATUS_ORDER, true);

        return $index === false ? -1 : $index;
    }

    private static function isFinal(string $status): bool
    {
        return $status === 'done' || $status === 'cancelled';
    }

    private static function allowedNext(string $status, string $type): array
    {
        if (self::isFinal($status)) {
            return [];
        }
        $result = [];
        for ($index = self::statusIndex($status) + 1; $index < count(self::STATUS_ORDER); $index++) {
            $next = self::STATUS_ORDER[$index];
            if ($type === 'pickup' && in_array($next, self::COURIER_STATUSES, true)) {
                continue;
            }
            $result[] = $next;
            if (! in_array($next, self::OPTIONAL, true)) {
                break;
            }
        }
        $result[] = 'cancelled';

        return $result;
    }

    private static function phoneKey(string $phone): string
    {
        return preg_replace('/\D/', '', $phone) ?? '';
    }

    private static function isAvailable(stdClass $record): bool
    {
        if ($record->type !== 'delivery' || $record->courierId !== null) {
            return false;
        }
        $index = self::statusIndex($record->status);

        return $index >= self::statusIndex('to_kitchen') && $index <= self::statusIndex('courier');
    }

    private function findZone(mixed $id): stdClass
    {
        $zone = Pos::isInteger($id) ? $this->db()->find('deliveryZones', (int) $id) : null;

        return $zone ?? Pos::fail(404, 'Зона доставки не найдена');
    }

    private function findDelivery(int $id): stdClass
    {
        return $this->db()->find('deliveries', $id) ?? Pos::fail(404, 'Доставка не найдена');
    }

    public function view(stdClass $record): array
    {
        $order = $this->pos->findOrder($record->orderId);
        $zone = $this->db()->find('deliveryZones', $record->zoneId);

        return array_merge((array) PosDb::copy($record), [
            'zoneName' => $zone ? $zone->name : 'Самовывоз',
            'courierName' => $record->courierId !== null ? $this->pos->employeeName($record->courierId) : '',
            'fee' => $order->deliveryFee,
            'total' => $order->total,
            'order' => PosDb::copy($order),
        ]);
    }

    private static function levelOf(float $spent): string
    {
        if ($spent >= 20000) {
            return 'VIP';
        }

        return $spent >= 5000 ? 'Постоянный' : 'Новый';
    }

    public function customerView(stdClass $customer): array
    {
        $orders = 0;
        $spent = 0.0;
        $used = 0.0;
        $lastOrderAt = null;
        foreach ($this->db()->all('deliveries') as $record) {
            if ($record->customerId !== $customer->id) {
                continue;
            }
            if ($lastOrderAt === null || $record->createdAt > $lastOrderAt) {
                $lastOrderAt = $record->createdAt;
            }
            $order = $this->db()->find('orders', $record->orderId);
            if ($record->status !== 'cancelled' && $order && $order->discount && ($order->discount->discountId ?? null) === 0) {
                $used += $order->discountAmount;
            }
            if ($record->deliveredAt !== null && $record->status !== 'cancelled' && $order && empty($order->voided)) {
                $orders++;
                $spent += $order->total;
            }
        }
        $earned = (int) floor($spent * self::BONUS_RATE);

        return array_merge((array) PosDb::copy($customer), [
            'orders' => $orders, 'spent' => Pos::round($spent), 'lastOrderAt' => $lastOrderAt,
            'bonus' => max(0, Pos::round($earned - $used)), 'bonusEarned' => $earned, 'bonusUsed' => Pos::round($used),
            'level' => self::levelOf($spent),
        ]);
    }

    private function customerByPhone(string $phone): ?stdClass
    {
        $key = self::phoneKey($phone);
        foreach ($this->db()->all('customers') as $customer) {
            if (self::phoneKey($customer->phone) === $key) {
                return $customer;
            }
        }

        return null;
    }

    private function resolveAddress(string $phone, mixed $address, mixed $addressId): string
    {
        if ($addressId !== null) {
            $customer = $this->customerByPhone($phone) ?? Pos::fail(404, 'Гость не найден');
            foreach ($customer->addresses as $item) {
                if ($item->id === $addressId) {
                    return $item->text;
                }
            }
            Pos::fail(404, 'Адрес не найден');
        }

        return trim((string) ($address ?? ''));
    }

    private static function rememberAddress(stdClass $customer, string $address): void
    {
        if ($address === '') {
            return;
        }
        $customer->address = $address;
        $lower = mb_strtolower($address);
        $next = 1;
        foreach ($customer->addresses as $item) {
            if (mb_strtolower($item->text) === $lower) {
                return;
            }
            $next = max($next, $item->id + 1);
        }
        $customer->addresses[] = (object) ['id' => $next, 'text' => $address];
    }

    private function upsertCustomer(string $name, string $phone, string $address): stdClass
    {
        $customer = $this->customerByPhone($phone);
        if ($customer) {
            $customer->name = $name;
            self::rememberAddress($customer, $address);

            return $customer;
        }
        $customer = (object) ['id' => $this->db()->next('customer'), 'name' => $name, 'phone' => $phone, 'address' => $address, 'addresses' => []];
        self::rememberAddress($customer, $address);

        return $this->db()->add('customers', $customer);
    }

    private static function checkContact(mixed $name, mixed $phone, string $address, string $type): void
    {
        if (! is_string($name) || trim($name) === '') {
            Pos::fail(400, 'Нужно имя гостя');
        }
        if (! is_string($phone) || strlen(self::phoneKey($phone)) < 7) {
            Pos::fail(400, 'Неверный телефон');
        }
        if ($type === 'delivery' && trim($address) === '') {
            Pos::fail(400, 'Нужен адрес');
        }
    }

    private function checkMinOrder(stdClass $order, mixed $zoneId): stdClass
    {
        $zone = $this->findZone($zoneId);
        if ($order->subtotal < $zone->minOrder) {
            Pos::fail(400, 'Минимальный заказ для зоны «'.$zone->name.'»: '.$zone->minOrder);
        }

        return $zone;
    }

    private function cancelOrder(stdClass $order): void
    {
        $order->lines = array_values(array_filter($order->lines, fn (stdClass $line): bool => $line->packageNo !== null));
        foreach ($order->lines as $line) {
            if (! $line->deleted) {
                $line->deleted = true;
                $line->deleteReasonId = 2;
            }
        }
        $order->deliveryFee = 0;
        $this->pos->recount($order, false);
        $order->payments = [];
        $order->status = 'closed';
        $order->closedAt = Pos::now();
    }

    private function payTypeOf(string $kind): int
    {
        foreach ($this->db()->all('payTypes') as $type) {
            if ($type->kind === $kind) {
                return $type->id;
            }
        }

        return match ($kind) {
            'cash' => 1,
            'online' => 3,
            default => 2,
        };
    }

    public function totals(array $query): array
    {
        $count = 0;
        $revenue = 0.0;
        $fees = 0.0;
        $minutes = 0.0;
        $cancelled = 0;
        foreach ($this->db()->all('deliveries') as $record) {
            if (! Pos::inPeriod($record->createdAt, $query)) {
                continue;
            }
            if ($record->status === 'cancelled') {
                $cancelled++;
            }
            if ($record->status !== 'cancelled' && $record->deliveredAt) {
                $order = $this->db()->find('orders', $record->orderId);
                if ($order && empty($order->voided)) {
                    $count++;
                    $revenue += $order->total;
                    $fees += $order->deliveryFee;
                    $minutes += (strtotime($record->deliveredAt) - strtotime($record->createdAt)) / 60;
                }
            }
        }

        return [
            'count' => $count, 'revenue' => Pos::round($revenue), 'fees' => Pos::round($fees),
            'avgCheck' => $count ? Pos::round($revenue / $count) : 0, 'avgMinutes' => $count ? (int) round($minutes / $count) : 0,
            'cancelled' => $cancelled,
        ];
    }

    // ---------------------------------------------------------------- api

    public function zones(): array
    {
        return $this->db()->all('deliveryZones');
    }

    public function cancelReasons(): array
    {
        return $this->db()->all('cancelReasons');
    }

    public function couriers(): array
    {
        $list = [];
        foreach ($this->pos->users() as $user) {
            if ($user->role === 'courier' && $user->active) {
                $list[] = ['id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'rights' => app(AccessService::class)->rightsOf($user)];
            }
        }

        return $list;
    }

    public function findCustomers(string $text): array
    {
        $this->pos->requireRight('delivery.manage');
        $digits = self::phoneKey($text);
        $lower = mb_strtolower(trim($text));
        $found = array_values(array_filter($this->db()->all('customers'), function (stdClass $customer) use ($digits, $lower): bool {
            if (strlen($digits) >= 3) {
                return str_contains(self::phoneKey($customer->phone), $digits);
            }

            return $lower !== '' && str_contains(mb_strtolower($customer->name), $lower);
        }));

        return array_map(fn (stdClass $customer): array => $this->customerView($customer), array_slice($found, 0, 10));
    }

    public function customerByPhoneView(string $phone): ?array
    {
        $this->pos->requireRight('delivery.manage');
        if (strlen(self::phoneKey($phone)) < 7) {
            Pos::fail(400, 'Неверный телефон');
        }
        $customer = $this->customerByPhone($phone);

        return $customer ? $this->customerView($customer) : null;
    }

    private function sortedViews(array $list, bool $newestFirst = true): array
    {
        usort($list, fn (stdClass $a, stdClass $b): int => $newestFirst ? strcmp($b->createdAt, $a->createdAt) : strcmp($a->createdAt, $b->createdAt));

        return array_map(fn (stdClass $record): array => $this->view($record), $list);
    }

    public function customerHistory(int $customerId): array
    {
        $this->pos->requireRight('delivery.manage');

        return $this->sortedViews(array_filter($this->db()->all('deliveries'), fn (stdClass $record): bool => $record->customerId === $customerId));
    }

    public function list(array $query): array
    {
        $this->pos->requireRight('delivery.manage');
        $active = ! empty($query['active']);
        $from = $query['from'] ?? null;
        $to = $query['to'] ?? null;

        return $this->sortedViews(array_filter($this->db()->all('deliveries'), function (stdClass $record) use ($active, $from, $to): bool {
            if ($active && self::isFinal($record->status)) {
                return false;
            }
            if ($from && $record->createdAt < $from) {
                return false;
            }

            return ! ($to && $record->createdAt > $to);
        }));
    }

    public function show(int $id): array
    {
        if (! $this->pos->hasRight('delivery.manage')) {
            $this->pos->requireRight('delivery.courier');
        }

        return $this->view($this->findDelivery($id));
    }

    public function create(array $data): array
    {
        $this->pos->requireRight('delivery.manage');
        $shift = $this->pos->ensureShift();
        $type = ($data['type'] ?? null) === 'pickup' ? 'pickup' : 'delivery';
        $phone = (string) ($data['phone'] ?? '');
        $address = $this->resolveAddress($phone, $data['address'] ?? null, $data['addressId'] ?? null);
        self::checkContact($data['customerName'] ?? null, $phone, $address, $type);
        $zoneId = 0;
        $fee = 0;
        if ($type === 'delivery') {
            $zone = $this->findZone($data['zoneId'] ?? null);
            $zoneId = $zone->id;
            $fee = $zone->fee;
        }
        $payKind = $data['payKind'] ?? null;
        if (! in_array($payKind, ['cash', 'card', 'online'], true)) {
            Pos::fail(400, 'Неверный способ оплаты');
        }
        if (empty($data['lines']) || ! is_array($data['lines'])) {
            Pos::fail(400, 'Нет блюд в заказе');
        }
        $lines = [];
        foreach ($data['lines'] as $item) {
            $lines[] = $this->pos->makeLine(is_array($item) ? $item : []);
        }
        $this->pos->reservePortions($lines);
        $order = $this->pos->newOrder(null, 1, $this->pos->userId(), $shift->id);
        $order->type = 'delivery';
        $order->dining = 'delivery';
        $order->lines = $lines;
        $order->deliveryFee = $fee;
        $this->pos->recount($order);
        if ($type === 'delivery') {
            $this->checkMinOrder($order, $zoneId);
        }
        $changeFrom = $data['changeFrom'] ?? null;
        if ($payKind === 'cash' && $changeFrom !== null && $changeFrom < $order->total) {
            Pos::fail(400, 'Сдача с суммы меньше заказа');
        }
        $saved = $type === 'pickup' ? '' : $address;
        $customer = $this->upsertCustomer(trim($data['customerName']), $phone, $saved);
        $useBonus = $data['useBonus'] ?? 0;
        if (Pos::isNumber($useBonus) && $useBonus > 0) {
            $card = $this->customerView($customer);
            $amount = (int) floor(min($useBonus, $card['bonus'], $order->total * self::BONUS_SHARE));
            if ($amount > 0) {
                $order->discount = (object) ['discountId' => 0, 'name' => 'Бонусы гостя', 'kind' => 'fixed', 'value' => $amount, 'appliedBy' => $this->pos->userId()];
                $this->pos->recount($order);
            }
        }
        $now = Pos::now();
        $record = (object) [
            'id' => $this->db()->next('delivery'), 'number' => $this->db()->next('deliveryNumber'), 'type' => $type,
            'orderId' => $order->id, 'customerId' => $customer->id, 'customerName' => $customer->name, 'phone' => $phone,
            'address' => $saved, 'comment' => (string) ($data['comment'] ?? ''), 'zoneId' => $zoneId,
            'desiredAt' => $data['desiredAt'] ?? null, 'payKind' => $payKind, 'changeFrom' => $payKind === 'cash' ? $changeFrom : null,
            'status' => 'new', 'courierId' => null, 'createdAt' => $now, 'deliveredAt' => null, 'cashCollected' => 0,
            'cancelReasonId' => null, 'cancelReason' => '', 'history' => [(object) ['status' => 'new', 'at' => $now, 'by' => $this->pos->userId()]],
        ];
        $this->db()->add('deliveries', $record);

        return $this->view($record);
    }

    public function update(int $id, array $data): array
    {
        $this->pos->requireRight('delivery.manage');
        $record = $this->findDelivery($id);
        if (self::statusIndex($record->status) > self::statusIndex('cooking') || self::isFinal($record->status)) {
            Pos::fail(409, 'Доставку уже нельзя менять');
        }
        $order = $this->pos->findOrder($record->orderId);
        $name = array_key_exists('customerName', $data) ? $data['customerName'] : $record->customerName;
        $phone = array_key_exists('phone', $data) ? (string) $data['phone'] : $record->phone;
        $address = array_key_exists('address', $data) ? (string) $data['address'] : $record->address;
        if (isset($data['addressId'])) {
            $address = $this->resolveAddress($phone, null, $data['addressId']);
        }
        self::checkContact($name, $phone, $address, $record->type);
        if ($record->type === 'delivery' && array_key_exists('zoneId', $data) && $data['zoneId'] !== $record->zoneId) {
            $zone = $this->checkMinOrder($order, $data['zoneId']);
            $order->deliveryFee = $zone->fee;
            $record->zoneId = $zone->id;
            $this->pos->recount($order);
        }
        if (array_key_exists('payKind', $data)) {
            if (! in_array($data['payKind'], ['cash', 'card', 'online'], true)) {
                Pos::fail(400, 'Неверный способ оплаты');
            }
            $record->payKind = $data['payKind'];
        }
        if (array_key_exists('changeFrom', $data)) {
            $record->changeFrom = $data['changeFrom'];
        }
        if ($record->payKind !== 'cash') {
            $record->changeFrom = null;
        }
        if (array_key_exists('comment', $data)) {
            $record->comment = (string) $data['comment'];
        }
        if (array_key_exists('desiredAt', $data)) {
            $record->desiredAt = $data['desiredAt'];
        }
        $customer = $this->upsertCustomer(trim($name), $phone, trim($address));
        $record->customerId = $customer->id;
        $record->customerName = $customer->name;
        $record->phone = $phone;
        $record->address = trim($address);

        return $this->view($record);
    }

    public function setStatus(int $id, mixed $status, mixed $cancelReasonId): array
    {
        $record = $this->findDelivery($id);
        if (! is_string($status) || ! isset(self::NAMES[$status])) {
            Pos::fail(400, 'Неверный статус');
        }
        if (! $this->pos->hasRight('delivery.manage')) {
            $this->pos->requireRight('delivery.courier');
            if ($status === 'cancelled') {
                Pos::fail(403, 'Курьер не может отменить доставку');
            }
            if (! in_array($status, ['on_way', 'delivered', 'done'], true)) {
                Pos::fail(403, 'Курьер меняет только «В пути», «Доставлен» и «Выполнен»');
            }
            if ($record->courierId !== $this->pos->userId()) {
                Pos::fail(403, 'Это не ваша доставка');
            }
        }
        if (! in_array($status, self::allowedNext($record->status, $record->type), true)) {
            Pos::fail(409, 'Нельзя перейти из статуса «'.self::NAMES[$record->status].'» в «'.self::NAMES[$status].'»');
        }
        $order = $this->pos->findOrder($record->orderId);
        if ($status === 'cancelled') {
            $reason = Pos::isInteger($cancelReasonId) ? $this->db()->find('cancelReasons', (int) $cancelReasonId) : null;
            if (! $reason) {
                Pos::fail(400, 'Нужна причина отмены');
            }
            if ($order->status === 'closed') {
                Pos::fail(409, 'Заказ уже оплачен');
            }
            $this->cancelOrder($order);
            $record->cancelReasonId = $reason->id;
            $record->cancelReason = $reason->name;
        } else {
            $target = self::statusIndex($status);
            $live = fn (): bool => (bool) array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted);
            if ($target >= self::statusIndex('to_kitchen') && array_filter($order->lines, fn (stdClass $line): bool => $line->packageNo === null && ! $line->deleted)) {
                if ($order->status === 'precheck') {
                    $order->status = 'open';
                }
                $this->pos->sendLines($order);
            }
            if ($target >= self::statusIndex('to_kitchen') && ! $live()) {
                Pos::fail(409, 'Нет блюд в заказе');
            }
            if ($record->type === 'delivery' && $target >= self::statusIndex('courier') && $record->courierId === null) {
                Pos::fail(409, 'Назначьте курьера');
            }
            if (($status === 'delivered' || $status === 'done') && $order->status !== 'closed') {
                $this->pos->closeOrder($order, [['payTypeId' => $this->payTypeOf($record->payKind), 'amount' => $order->total]]);
                $record->deliveredAt = Pos::now();
                if ($record->payKind === 'cash') {
                    $record->cashCollected = $order->total;
                }
            }
        }
        $record->status = $status;
        $record->history[] = (object) ['status' => $status, 'at' => Pos::now(), 'by' => $this->pos->userId()];

        return $this->view($record);
    }

    public function assignCourier(int $id, mixed $courierId): array
    {
        $this->pos->requireRight('delivery.manage');
        $record = $this->findDelivery($id);
        if (self::isFinal($record->status)) {
            Pos::fail(409, 'Доставка завершена');
        }
        if ($record->type === 'pickup') {
            Pos::fail(409, 'Самовывоз без курьера');
        }
        if (self::statusIndex($record->status) >= self::statusIndex('on_way')) {
            Pos::fail(409, 'Курьер уже в пути');
        }
        if ($courierId !== null) {
            $courier = $this->pos->users()[(int) $courierId] ?? null;
            if (! $courier || $courier->role !== 'courier') {
                Pos::fail(404, 'Курьер не найден');
            }
            $courierId = (int) $courierId;
        }
        $record->courierId = $courierId;

        return $this->view($record);
    }

    public function mine(): array
    {
        $this->pos->requireRight('delivery.courier');
        $me = $this->pos->userId();
        $today = Pos::startOfToday();
        $mine = array_filter($this->db()->all('deliveries'), fn (stdClass $record): bool => $record->courierId === $me);
        $active = array_values(array_filter($mine, fn (stdClass $record): bool => ! self::isFinal($record->status)));
        $done = array_values(array_filter($mine, fn (stdClass $record): bool => $record->status !== 'cancelled' && $record->deliveredAt !== null && $record->deliveredAt >= $today));
        usort($done, fn (stdClass $a, stdClass $b): int => strcmp((string) $b->deliveredAt, (string) $a->deliveredAt));
        $cancelled = array_values(array_filter($mine, fn (stdClass $record): bool => $record->status === 'cancelled' && $record->createdAt >= $today));
        $cash = 0.0;
        foreach ($done as $record) {
            $cash += $record->cashCollected;
        }

        return [
            'active' => $this->sortedViews($active, false),
            'done' => array_map(fn (stdClass $record): array => $this->view($record), $done),
            'cancelled' => $this->sortedViews($cancelled),
            'cashCollected' => Pos::round($cash),
        ];
    }

    public function available(): array
    {
        $this->pos->requireRight('delivery.courier');

        return $this->sortedViews(array_filter($this->db()->all('deliveries'), fn (stdClass $record): bool => self::isAvailable($record)), false);
    }

    public function take(int $id): array
    {
        $this->pos->requireRight('delivery.courier');
        $record = $this->findDelivery($id);
        if ($this->pos->user()->role !== 'courier') {
            Pos::fail(403, 'Взять доставку может только курьер');
        }
        if (! self::isAvailable($record)) {
            Pos::fail(409, 'Доставка недоступна');
        }
        $record->courierId = $this->pos->userId();

        return $this->view($record);
    }
}
