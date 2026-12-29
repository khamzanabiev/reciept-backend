<?php

namespace App\Services\Pos;

use App\Models\User;
use App\Services\AccessService;
use App\Services\ReceiptPrinterService;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * POS domain: orders, payments, kitchen, shifts and reports.
 *
 * The rules follow the frontend mock API (online-menu app/api/mock) so the
 * frontend behaves the same against this backend as against the mock.
 */
class Pos
{
    public const DOCUMENT_TITLES = [
        'precheck' => 'Пречек', 'precheckCancel' => 'Отмена пречека', 'service' => 'Сервис-печать',
        'receipt' => 'Чек', 'void' => 'Аннулирование чека', 'prepay' => 'Предоплата', 'refund' => 'Возврат',
    ];

    /** @var array<int, User>|null */
    private ?array $users = null;

    public function __construct(
        public readonly PosDb $db,
        private readonly AccessService $access,
    ) {}

    // ---------------------------------------------------------------- helpers

    public static function fail(int $status, string $message): never
    {
        abort($status, $message);
    }

    public static function round(float|int $value): float
    {
        return round((float) $value, 2);
    }

    public static function round3(float|int $value): float
    {
        return round((float) $value, 3);
    }

    public static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    public static function isInteger(mixed $value): bool
    {
        return self::isNumber($value) && floor((float) $value) == $value;
    }

    /**
     * Current time as the frontend writes it: ISO 8601 in UTC with milliseconds.
     */
    public static function now(): string
    {
        return self::iso(CarbonImmutable::now());
    }

    public static function iso(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function local(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->setTimezone(config('pos.timezone'));
    }

    public static function startOfToday(): string
    {
        return self::iso(CarbonImmutable::now(config('pos.timezone'))->startOfDay());
    }

    public static function requireText(mixed $value, string $message): string
    {
        if (! is_string($value) || trim($value) === '') {
            self::fail(400, $message);
        }

        return trim($value);
    }

    public static function requireNumber(mixed $value, float $min, string $message): float|int
    {
        if (! self::isNumber($value) || $value < $min) {
            self::fail(400, $message);
        }

        return $value;
    }

    public static function nextIdOf(array $list): int
    {
        $max = 0;
        foreach ($list as $item) {
            $max = max($max, (int) $item->id);
        }

        return $max + 1;
    }

    public static function nextNumberOf(array $list): int
    {
        $number = 1;
        foreach ($list as $item) {
            if ($item->number >= $number) {
                $number = $item->number + 1;
            }
        }

        return $number;
    }

    // ---------------------------------------------------------------- people

    public function user(): User
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            self::fail(401, 'Войдите в систему');
        }

        return $user;
    }

    public function userId(): int
    {
        return (int) $this->user()->id;
    }

    public function hasRight(string $right): bool
    {
        return in_array($right, $this->access->rightsOf($this->user()), true);
    }

    public function requireRight(string $right): void
    {
        if (! $this->hasRight($right)) {
            self::fail(403, 'Нет права: '.$right);
        }
    }

    public function requireOwner(): void
    {
        if ($this->user()->role !== 'owner') {
            self::fail(403, 'Только для владельца');
        }
    }

    /**
     * @return array<int, User>
     */
    public function users(): array
    {
        if ($this->users === null) {
            $this->users = User::query()->get()->keyBy('id')->all();
        }

        return $this->users;
    }

    public function employeeName(int|string|null $id): string
    {
        $user = $this->users()[(int) $id] ?? null;

        return $user ? (string) $user->name : (string) $id;
    }

    /**
     * Who confirms an action: the current user if they hold the right,
     * otherwise a manager whose PIN was entered.
     */
    public function confirmedBy(string $right, mixed $managerPin): int
    {
        if ($this->hasRight($right)) {
            return $this->userId();
        }
        if (is_string($managerPin) && $managerPin !== '') {
            foreach ($this->users() as $user) {
                if ((string) $user->pin === $managerPin && $user->active && in_array($right, $this->access->rightsOf($user), true)) {
                    return (int) $user->id;
                }
            }
        }
        self::fail(403, 'Нужно подтверждение менеджера');
    }

    // ---------------------------------------------------------------- references

    public function dish(int|string|null $id): ?stdClass
    {
        return $this->db->find('dishes', $id);
    }

    /**
     * @return list<stdClass>
     */
    public function allTables(): array
    {
        $list = [];
        foreach ($this->db->all('halls') as $hall) {
            foreach ($hall->tables as $table) {
                $list[] = $table;
            }
        }

        return $list;
    }

    public function findTable(mixed $tableId): ?stdClass
    {
        foreach ($this->allTables() as $table) {
            if ($table->id === $tableId) {
                return $table;
            }
        }

        return null;
    }

    public function payType(mixed $id): ?stdClass
    {
        return self::isInteger($id) ? $this->db->find('payTypes', (int) $id) : null;
    }

    public function deleteReason(mixed $id): ?stdClass
    {
        return self::isInteger($id) ? $this->db->find('deleteReasons', (int) $id) : null;
    }

    public function tableName(?int $tableId): string
    {
        if ($tableId === null) {
            return 'Доставка';
        }
        $table = $this->findTable($tableId);

        return $table ? (string) $table->name : (string) $tableId;
    }

    public function ticketPlace(stdClass $order): string
    {
        if ($order->tableId === null && $order->type !== 'delivery') {
            return 'С собой';
        }

        return $this->tableName($order->tableId);
    }

    // ---------------------------------------------------------------- stop list

    public function stopView(stdClass $dish): array
    {
        return ['dishId' => $dish->id, 'name' => $dish->name, 'categoryId' => $dish->categoryId, 'stop' => $dish->stop, 'remaining' => $dish->remaining];
    }

    private function portionsOf(stdClass $dish, float|int $qty): float|int
    {
        return $dish->byWeight ? 1 : $qty;
    }

    /**
     * @param  list<stdClass>  $lines
     */
    public function reservePortions(array $lines): bool
    {
        $need = [];
        foreach ($lines as $line) {
            $dish = $this->dish($line->dishId);
            if ($dish && $dish->remaining !== null) {
                $need[$dish->id] = ($need[$dish->id] ?? 0) + $this->portionsOf($dish, $line->qty);
            }
        }
        foreach ($need as $id => $count) {
            $dish = $this->dish($id);
            if ($dish->remaining !== null && $dish->remaining < $count) {
                self::fail(409, 'Осталось порций: '.$dish->remaining.', '.$dish->name);
            }
        }
        foreach ($need as $id => $count) {
            $dish = $this->dish($id);
            $dish->remaining -= $count;
            if ($dish->remaining <= 0) {
                $dish->remaining = 0;
                $dish->stop = true;
            }
        }

        return $need !== [];
    }

    public function returnPortions(stdClass $line): bool
    {
        $dish = $this->dish($line->dishId);
        if (! $dish || $dish->remaining === null) {
            return false;
        }
        $dish->remaining += $this->portionsOf($dish, $line->qty);
        $dish->stop = false;

        return true;
    }

    // ---------------------------------------------------------------- order math

    public static function lineAmount(stdClass $line): float
    {
        $unit = (float) $line->price;
        foreach ($line->modifiers as $modifier) {
            $unit += (float) $modifier->price;
        }

        return $unit * (float) $line->qty;
    }

    /**
     * @param  list<stdClass>  $lines
     */
    public static function linesAmount(array $lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            if (! $line->deleted) {
                $sum += self::lineAmount($line);
            }
        }

        return self::round($sum);
    }

    private static function adjustAmount(string $kind, float|int $value, float $base, bool $limit): float
    {
        if ($kind === 'percent') {
            return self::round($base * $value / 100);
        }

        return $limit ? (float) min($value, $base) : (float) $value;
    }

    public function recount(stdClass $order, bool $guard = true): void
    {
        $subtotal = 0.0;
        $lineDiscounts = 0.0;
        $lineMarkups = 0.0;
        foreach ($order->lines as $line) {
            $line->discountAmount = 0;
            $line->markupAmount = 0;
            if ($line->deleted) {
                continue;
            }
            $gross = self::round(self::lineAmount($line));
            $subtotal += $gross;
            if ($line->discount) {
                $line->discountAmount = self::adjustAmount($line->discount->kind, $line->discount->value, $gross, true);
            }
            if ($line->markup) {
                $line->markupAmount = self::adjustAmount($line->markup->kind, $line->markup->value, $gross, false);
            }
            $lineDiscounts += $line->discountAmount;
            $lineMarkups += $line->markupAmount;
        }
        $subtotal = self::round($subtotal);
        $base = self::round($subtotal - $lineDiscounts + $lineMarkups);
        $discountAmount = $order->discount ? self::adjustAmount($order->discount->kind, $order->discount->value, $base, true) : 0.0;
        $markupAmount = $order->markup ? self::adjustAmount($order->markup->kind, $order->markup->value, $base, false) : 0.0;
        $order->subtotal = $subtotal;
        $order->discountAmount = self::round($discountAmount + $lineDiscounts);
        $order->markupAmount = self::round($markupAmount + $lineMarkups);
        $taxBase = self::round($subtotal - $order->discountAmount + $order->markupAmount);
        $added = 0.0;
        $included = 0.0;
        foreach ($this->db->all('taxes') as $tax) {
            if (! $tax->active) {
                continue;
            }
            if ($tax->included) {
                $included += $taxBase - $taxBase / (1 + $tax->rate / 100);
            } else {
                $added += $taxBase * $tax->rate / 100;
            }
        }
        $order->taxAmount = self::round($added + $included);
        $order->total = self::round($taxBase + $added + (float) $order->deliveryFee);
        if ($guard && $order->status !== 'closed' && ! empty($order->prepaid)) {
            $prepaid = self::round(self::paymentsSum($order->prepaid));
            if ($prepaid > $order->total) {
                self::fail(409, 'Сумма заказа станет меньше предоплаты '.$prepaid);
            }
        }
    }

    public static function paymentsSum(array $payments): float
    {
        $sum = 0.0;
        foreach ($payments as $payment) {
            $sum += (float) (is_array($payment) ? $payment['amount'] : $payment->amount);
        }

        return $sum;
    }

    public static function prepaidOf(stdClass $order): float
    {
        return self::round(self::paymentsSum($order->prepaid ?? []));
    }

    public static function dueOf(stdClass $order): float
    {
        return max(0.0, self::round($order->total - self::prepaidOf($order)));
    }

    public static function refundOf(stdClass $order): float
    {
        $sum = 0.0;
        foreach ($order->refunds ?? [] as $refund) {
            $sum += (float) $refund->amount;
        }

        return self::round($sum);
    }

    private static function refundedQty(stdClass $order, int $lineId): float
    {
        $qty = 0.0;
        foreach ($order->refunds ?? [] as $refund) {
            foreach ($refund->lines as $line) {
                if ($line->lineId === $lineId) {
                    $qty += (float) $line->qty;
                }
            }
        }

        return self::round3($qty);
    }

    // ---------------------------------------------------------------- orders: lookup

    public function findOrder(mixed $id): stdClass
    {
        $order = self::isInteger($id) ? $this->db->find('orders', (int) $id) : null;
        if (! $order) {
            self::fail(404, 'Заказ не найден');
        }

        return $order;
    }

    public static function findLine(stdClass $order, mixed $lineId): stdClass
    {
        foreach ($order->lines as $line) {
            if ($line->id === $lineId) {
                return $line;
            }
        }
        self::fail(404, 'Строка не найдена');
    }

    public static function assertEditable(stdClass $order): void
    {
        if ($order->status === 'precheck') {
            self::fail(423, 'Заказ заблокирован пречеком');
        }
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ закрыт');
        }
    }

    private static function adjustTarget(stdClass $order, mixed $lineId): ?stdClass
    {
        if ($lineId === null) {
            return null;
        }
        $line = self::findLine($order, $lineId);
        if ($line->deleted) {
            self::fail(409, 'Строка удалена');
        }

        return $line;
    }

    private static function checkSeat(mixed $seat): void
    {
        if (! self::isInteger($seat) || $seat < 1) {
            self::fail(400, 'Неверное место');
        }
    }

    private static function checkCourse(mixed $course): void
    {
        if (! self::isInteger($course) || $course < 1) {
            self::fail(400, 'Неверный курс');
        }
    }

    private static function packageKey(int $orderId, int $packageNo): string
    {
        return $orderId.'-'.$packageNo;
    }

    public static function seatsOf(stdClass $order): array
    {
        $list = [];
        foreach ($order->lines as $line) {
            if (! $line->deleted && ! in_array($line->seat, $list, true)) {
                $list[] = $line->seat;
            }
        }
        sort($list);

        return $list;
    }

    // ---------------------------------------------------------------- orders: building

    public function newOrder(?int $tableId, int $guests, int $waiterId, int $shiftId): stdClass
    {
        $id = $this->db->next('order');
        $order = (object) [
            'id' => $id, 'number' => $this->db->next('orderNumber'), 'type' => 'hall', 'tableId' => $tableId,
            'deliveryFee' => 0, 'guests' => $guests, 'waiterId' => $waiterId, 'status' => 'open',
            'lines' => [], 'payments' => [], 'subtotal' => 0, 'discount' => null, 'discountAmount' => 0,
            'markup' => null, 'markupAmount' => 0, 'total' => 0, 'calledCourses' => [], 'shiftId' => $shiftId,
            'cashShiftId' => null, 'openedAt' => self::now(), 'closedAt' => null,
        ];

        return $this->db->add('orders', $order);
    }

    /**
     * @param  array<int, mixed>  $input
     * @return list<stdClass>
     */
    private function buildModifiers(stdClass $dish, array $input): array
    {
        $result = [];
        $groups = array_values(array_filter(
            $this->db->all('modifierGroups'),
            fn (stdClass $group): bool => in_array($group->id, $dish->modifierGroupIds, true),
        ));
        foreach ($input as $item) {
            $found = null;
            $modifierId = is_array($item) ? ($item['modifierId'] ?? null) : null;
            foreach ($groups as $group) {
                foreach ($group->modifiers as $modifier) {
                    if ($modifier->id === $modifierId) {
                        $found = (object) ['modifierId' => $modifier->id, 'groupId' => $group->id, 'name' => $modifier->name, 'price' => $modifier->price];
                    }
                }
            }
            if (! $found) {
                self::fail(400, 'Модификатор не подходит к блюду');
            }
            $result[] = $found;
        }
        foreach ($groups as $group) {
            $count = count(array_filter($result, fn (stdClass $item): bool => $item->groupId === $group->id));
            if ($count < $group->min) {
                self::fail(400, 'Выберите: '.$group->name);
            }
            if ($count > $group->max) {
                self::fail(400, 'Слишком много: '.$group->name);
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function makeLine(array $data): stdClass
    {
        $dish = $this->dish(self::isInteger($data['dishId'] ?? null) ? (int) $data['dishId'] : null);
        if (! $dish) {
            self::fail(404, 'Блюдо не найдено');
        }
        if ($dish->stop) {
            self::fail(409, 'Блюдо в стоп-листе');
        }
        if (! $dish->active) {
            self::fail(409, 'Блюдо снято с продажи');
        }
        $qty = $data['qty'] ?? null;
        if (! self::isNumber($qty) || ! ($qty > 0)) {
            self::fail(400, 'Неверное количество');
        }
        if (! $dish->byWeight && ! self::isInteger($qty)) {
            self::fail(400, 'Дробное количество только для весовых блюд');
        }
        $modifiers = isset($data['modifiers']) && is_array($data['modifiers']) ? $this->buildModifiers($dish, $data['modifiers']) : [];
        $name = $dish->name;
        $price = $dish->price;
        $variantId = null;
        if (! empty($dish->variants)) {
            $variant = null;
            foreach ($dish->variants as $item) {
                if ($item->id === ($data['variantId'] ?? null)) {
                    $variant = $item;
                }
            }
            if (! $variant) {
                self::fail(400, 'Выберите вариант: '.$dish->name);
            }
            $name = $dish->name.' '.$variant->name;
            $price = $variant->price;
            $variantId = $variant->id;
        }
        $course = 1;
        if (array_key_exists('course', $data) && $data['course'] !== null) {
            self::checkCourse($data['course']);
            $course = (int) $data['course'];
        }
        $seat = 1;
        if (array_key_exists('seat', $data) && $data['seat'] !== null) {
            self::checkSeat($data['seat']);
            $seat = (int) $data['seat'];
        }

        return (object) [
            'id' => $this->db->next('line'), 'dishId' => $dish->id, 'name' => $name, 'price' => $price,
            'variantId' => $variantId, 'qty' => $qty, 'packageNo' => null, 'kitchenState' => 'new',
            'deleted' => false, 'deleteReasonId' => null, 'createdBy' => $this->userId(), 'modifiers' => $modifiers,
            'course' => $course, 'seat' => $seat, 'discount' => null, 'discountAmount' => 0, 'markup' => null, 'markupAmount' => 0,
        ];
    }

    /**
     * @param  list<stdClass>  $lines
     */
    public function addDocument(stdClass $order, string $kind, array $lines, float $amount, ?int $packageNo, ?int $seat): stdClass
    {
        $title = self::DOCUMENT_TITLES[$kind];
        if ($packageNo !== null) {
            $title .= ', пакет '.$packageNo;
        }
        if ($seat !== null) {
            $title .= ', место '.$seat;
        }
        $by = $this->userId();
        $document = (object) [
            'id' => $this->db->next('document'), 'orderId' => $order->id, 'orderNumber' => $order->number,
            'kind' => $kind, 'title' => $title, 'at' => self::now(), 'by' => $by, 'byName' => $this->employeeName($by),
            'amount' => $amount, 'packageNo' => $packageNo, 'seat' => $seat, 'lines' => PosDb::copy(array_values($lines)),
        ];
        if (in_array($kind, ['receipt', 'prepay', 'void'], true)) {
            $document->payments = PosDb::copy($order->payments);
        }
        if (! empty($order->taxAmount) && $kind !== 'refund' && $kind !== 'service') {
            $document->tax = $order->taxAmount;
        }
        if (! empty($order->dining)) {
            $document->dining = $order->dining;
        }

        return $this->db->add('documents', $document);
    }

    public function sendLines(stdClass $order): bool
    {
        $unsent = array_values(array_filter($order->lines, fn (stdClass $line): bool => $line->packageNo === null && ! $line->deleted));
        if (! $unsent) {
            return false;
        }
        $packageNo = 1;
        foreach ($order->lines as $line) {
            if ($line->packageNo !== null && $line->packageNo >= $packageNo) {
                $packageNo = $line->packageNo + 1;
            }
        }
        foreach ($unsent as $line) {
            $line->packageNo = $packageNo;
            $line->kitchenState = 'sent';
        }
        $this->addDocument($order, 'service', $unsent, self::linesAmount($unsent), $packageNo, null);
        $this->db->meta()->sentAt->{self::packageKey($order->id, $packageNo)} = self::now();

        return true;
    }

    // ---------------------------------------------------------------- shifts

    public function openShift(): ?stdClass
    {
        foreach ($this->db->all('shifts') as $shift) {
            if ($shift->status === 'open') {
                return $shift;
            }
        }

        return null;
    }

    public function requireShift(): stdClass
    {
        return $this->openShift() ?? self::fail(409, 'Смена не открыта');
    }

    public function createShift(): stdClass
    {
        $shift = (object) [
            'id' => $this->db->next('shift'), 'number' => self::nextNumberOf($this->db->all('shifts')), 'status' => 'open',
            'openedAt' => self::now(), 'openedBy' => $this->userId(), 'closedAt' => null, 'closedBy' => null,
            'startCash' => 0, 'cashMoves' => [],
        ];

        return $this->db->add('shifts', $shift);
    }

    public function ensureShift(): stdClass
    {
        return $this->openShift() ?? $this->createShift();
    }

    public function openCash(): ?stdClass
    {
        foreach ($this->db->all('cashShifts') as $cash) {
            if ($cash->status === 'open' && $cash->station === config('pos.cash_station')) {
                return $cash;
            }
        }

        return null;
    }

    public function ensureCashShift(): stdClass
    {
        $shift = $this->ensureShift();
        $open = $this->openCash();
        if ($open) {
            return $open;
        }
        $cash = (object) [
            'id' => $this->db->next('cashShift'), 'number' => self::nextNumberOf($this->db->all('cashShifts')),
            'station' => config('pos.cash_station'), 'status' => 'open', 'shiftId' => $shift->id, 'openedAt' => self::now(),
            'openedBy' => $this->userId(), 'closedAt' => null, 'closedBy' => null,
        ];

        return $this->db->add('cashShifts', $cash);
    }

    // ---------------------------------------------------------------- payments

    private function checkPayments(stdClass $order, array $payments): void
    {
        $sum = 0.0;
        $cashless = 0.0;
        foreach ($payments as $payment) {
            $type = $this->payType($payment['payTypeId'] ?? null);
            $amount = $payment['amount'] ?? null;
            if (! $type || ! self::isNumber($amount) || $amount < 0) {
                self::fail(400, 'Неверный платёж');
            }
            $sum += $amount;
            if ($type->kind !== 'cash') {
                $cashless += $amount;
            }
        }
        if (self::round($cashless) > self::dueOf($order)) {
            self::fail(400, 'Безналичная оплата больше суммы заказа');
        }
        if (self::round($sum) < self::dueOf($order)) {
            self::fail(402, 'Недостаточно средств');
        }
    }

    /**
     * @param  list<array{payTypeId:int,amount:float|int}>  $payments
     */
    public function closeOrder(stdClass $order, array $payments): bool
    {
        $all = PosDb::copy($order->prepaid ?? []);
        foreach ($payments as $payment) {
            $all[] = (object) ['payTypeId' => $payment['payTypeId'], 'amount' => $payment['amount']];
        }
        $order->payments = $all;
        $order->cashShiftId = $this->ensureCashShift()->id;
        $order->status = 'closed';
        $order->closedAt = self::now();

        return app(PosStock::class)->writeSale($order);
    }

    private static function cleanPayments(mixed $payments): array
    {
        if (! is_array($payments)) {
            self::fail(400, 'Неверный платёж');
        }
        $list = [];
        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                self::fail(400, 'Неверный платёж');
            }
            $list[] = ['payTypeId' => $payment['payTypeId'] ?? null, 'amount' => $payment['amount'] ?? null];
        }

        return $list;
    }

    // ---------------------------------------------------------------- api: orders

    public function openOrders(): array
    {
        return array_values(array_filter($this->db->all('orders'), fn (stdClass $order): bool => $order->status !== 'closed'));
    }

    public function closedOrders(): array
    {
        $shift = $this->openShift();
        if (! $shift) {
            return [];
        }
        $list = array_values(array_filter(
            $this->db->all('orders'),
            fn (stdClass $order): bool => $order->status === 'closed' && empty($order->cancelled) && $order->shiftId === $shift->id,
        ));
        usort($list, fn (stdClass $a, stdClass $b): int => strcmp((string) $b->closedAt, (string) $a->closedAt));

        return $list;
    }

    public function createOrder(array $data): stdClass
    {
        $this->requireRight('order.create');
        $dining = ($data['dining'] ?? null) === 'takeaway' ? 'takeaway' : 'inside';
        $tableId = $data['tableId'] ?? null;
        if ($tableId === null) {
            if ($dining !== 'takeaway') {
                self::fail(400, 'Без стола можно только «С собой»');
            }
        } elseif (! $this->findTable($tableId)) {
            self::fail(404, 'Стол не найден');
        }
        $guests = $data['guests'] ?? 1;
        if (! self::isInteger($guests) || $guests < 1) {
            $guests = 1;
        }
        $shift = $this->ensureShift();
        $order = $this->newOrder($tableId, (int) $guests, $this->userId(), $shift->id);
        $order->dining = $dining;

        return $order;
    }

    public function addLine(int $orderId, array $data): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $line = $this->makeLine($data);
        $this->reservePortions([$line]);
        $order->lines[] = $line;
        $this->recount($order);

        return $order;
    }

    public function updateLine(int $orderId, int $lineId, array $data): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $line = self::findLine($order, $lineId);
        if ($line->packageNo !== null || $line->deleted) {
            self::fail(409, 'Отправленную строку нельзя менять');
        }
        $dish = $this->dish($line->dishId);
        if (array_key_exists('qty', $data)) {
            $qty = $data['qty'];
            if (! self::isNumber($qty) || $qty <= 0) {
                self::fail(400, 'Неверное количество');
            }
            if ($dish && ! $dish->byWeight && ! self::isInteger($qty)) {
                self::fail(400, 'Дробное количество только для весовых блюд');
            }
            $line->qty = $qty;
        }
        if (! empty($data['modifiers']) && is_array($data['modifiers'])) {
            if (! $dish) {
                self::fail(404, 'Блюдо не найдено');
            }
            $line->modifiers = $this->buildModifiers($dish, $data['modifiers']);
        }
        if (array_key_exists('course', $data)) {
            self::checkCourse($data['course']);
            $line->course = (int) $data['course'];
        }
        $this->recount($order);

        return $order;
    }

    public function deleteLine(int $orderId, int $lineId, mixed $reasonId): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $line = self::findLine($order, $lineId);
        if ($line->packageNo === null) {
            $order->lines = array_values(array_filter($order->lines, fn (stdClass $item): bool => $item !== $line));
            $this->returnPortions($line);
        } else {
            $reason = $this->deleteReason($reasonId);
            if (! $reason) {
                self::fail(400, 'Нужна причина удаления');
            }
            $line->deleted = true;
            $line->deleteReasonId = $reason->id;
        }
        $this->recount($order);

        return $order;
    }

    public function sendOrder(int $orderId): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $this->sendLines($order);

        return $order;
    }

    public function serveCourse(int $orderId, int $course): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ закрыт');
        }
        self::checkCourse($course);
        $sent = array_filter($order->lines, fn (stdClass $line): bool => $line->course === $course && $line->packageNo !== null && ! $line->deleted);
        if (! $sent) {
            self::fail(409, 'В курсе нет отправленных блюд');
        }
        if (! in_array($course, $order->calledCourses, true)) {
            $order->calledCourses[] = $course;
            sort($order->calledCourses);
        }

        return $order;
    }

    public function applyAdjustment(string $type, int $orderId, mixed $adjustmentId, mixed $managerPin, mixed $lineId): stdClass
    {
        $isDiscount = $type === 'discount';
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $source = self::isInteger($adjustmentId) ? $this->db->find($isDiscount ? 'discounts' : 'markups', (int) $adjustmentId) : null;
        if (! $source) {
            self::fail(404, $isDiscount ? 'Скидка не найдена' : 'Наценка не найдена');
        }
        $appliedBy = $this->confirmedBy($isDiscount ? 'discount.apply' : 'markup.apply', $managerPin);
        $applied = (object) [
            ($isDiscount ? 'discountId' : 'markupId') => $source->id, 'name' => $source->name,
            'kind' => $source->kind, 'value' => $source->value, 'appliedBy' => $appliedBy,
        ];
        $target = self::adjustTarget($order, $lineId) ?? $order;
        $target->{$type} = $applied;
        $this->recount($order);

        return $order;
    }

    public function removeAdjustment(string $type, int $orderId, mixed $lineId): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $target = self::adjustTarget($order, $lineId) ?? $order;
        $target->{$type} = null;
        $this->recount($order);

        return $order;
    }

    public function updateOrder(int $orderId, array $data): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ закрыт');
        }
        if (array_key_exists('tableId', $data) && $data['tableId'] !== $order->tableId) {
            $this->requireRight('order.move');
            if ($order->type === 'delivery') {
                self::fail(409, 'У заказа доставки нет стола');
            }
            if (! $this->findTable($data['tableId'])) {
                self::fail(404, 'Стол не найден');
            }
            $order->tableId = $data['tableId'];
            if (($order->dining ?? null) === 'takeaway') {
                $order->dining = 'inside';
            }
        }
        if (array_key_exists('dining', $data)) {
            $dining = $data['dining'];
            if (! in_array($dining, ['inside', 'takeaway', 'delivery'], true)) {
                self::fail(400, 'Неверный способ обслуживания');
            }
            if ($order->type === 'delivery' && $dining !== 'delivery') {
                self::fail(409, 'У доставки способ обслуживания не меняется');
            }
            if ($dining === 'takeaway' && $order->tableId !== null) {
                self::fail(409, 'Заказ за столом не может быть с собой');
            }
            if ($dining === 'inside' && $order->tableId === null) {
                self::fail(409, 'Для «В зале» выберите стол');
            }
            $order->dining = $dining;
        }
        if (array_key_exists('guests', $data)) {
            if (! self::isInteger($data['guests']) || $data['guests'] < 1) {
                self::fail(400, 'Неверное число гостей');
            }
            $order->guests = (int) $data['guests'];
        }
        if (array_key_exists('waiterId', $data) && $data['waiterId'] !== $order->waiterId) {
            $this->requireRight('order.any');
            $waiter = $this->users()[(int) $data['waiterId']] ?? null;
            if (! $waiter || ! in_array('order.create', $this->access->rightsOf($waiter), true)) {
                self::fail(404, 'Официант не найден');
            }
            $order->waiterId = (int) $waiter->id;
        }

        return $order;
    }

    public function setLineSeat(int $orderId, int $lineId, mixed $seat): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        $line = self::findLine($order, $lineId);
        if ($line->deleted) {
            self::fail(409, 'Строка удалена');
        }
        self::checkSeat($seat);
        $line->seat = (int) $seat;
        if ($seat > $order->guests) {
            $order->guests = (int) $seat;
        }

        return $order;
    }

    /**
     * @param  list<stdClass>  $moved
     */
    private function moveToNewOrder(stdClass $order, array $moved): array
    {
        $target = $this->newOrder($order->tableId, 1, $order->waiterId, $order->shiftId);
        foreach ($moved as $line) {
            $line->seat = 1;
        }
        $target->lines = array_values($moved);
        $target->calledCourses = $order->calledCourses;
        $sentAt = $this->db->meta()->sentAt;
        foreach ($moved as $line) {
            if ($line->packageNo !== null) {
                $key = self::packageKey($order->id, $line->packageNo);
                if (isset($sentAt->{$key})) {
                    $sentAt->{self::packageKey($target->id, $line->packageNo)} = $sentAt->{$key};
                }
            }
        }
        $this->recount($order);
        $this->recount($target);

        return ['from' => $order, 'to' => $target];
    }

    public function splitBySeats(int $orderId, mixed $seats): array
    {
        $this->requireRight('order.split');
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        if ($order->type === 'delivery') {
            self::fail(409, 'Заказ доставки не делится');
        }
        if (! is_array($seats) || ! $seats) {
            self::fail(400, 'Не выбраны места');
        }
        $moved = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted && in_array($line->seat, $seats, true)));
        if (! $moved) {
            self::fail(409, 'На выбранных местах нет блюд');
        }
        $rest = array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted && ! in_array($line->seat, $seats, true));
        if (! $rest) {
            self::fail(409, 'Нельзя перенести все места, перенесите заказ');
        }
        $order->lines = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! in_array($line, $moved, true)));

        return $this->moveToNewOrder($order, $moved);
    }

    public function splitOrder(int $orderId, mixed $items): array
    {
        $this->requireRight('order.split');
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        if ($order->type === 'delivery') {
            self::fail(409, 'Заказ доставки не делится');
        }
        if (! is_array($items) || ! $items) {
            self::fail(400, 'Не выбраны блюда');
        }
        $moved = [];
        foreach ($items as $item) {
            $line = self::findLine($order, $item['lineId'] ?? null);
            if ($line->deleted) {
                self::fail(409, 'Строка удалена');
            }
            $qty = $item['qty'] ?? null;
            if (! self::isNumber($qty) || $qty <= 0 || $qty > $line->qty) {
                self::fail(400, 'Неверное количество');
            }
            if ($qty == $line->qty) {
                $order->lines = array_values(array_filter($order->lines, fn (stdClass $entry): bool => $entry !== $line));
                $moved[] = $line;
            } else {
                $part = PosDb::copy($line);
                $part->id = $this->db->next('line');
                $part->qty = $qty;
                $line->qty = self::round($line->qty - $qty);
                $moved[] = $part;
            }
        }
        if (! array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted)) {
            self::fail(409, 'Нельзя перенести все блюда, перенесите заказ');
        }

        return $this->moveToNewOrder($order, $moved);
    }

    public function moveOrder(int $orderId, mixed $tableId): stdClass
    {
        $this->requireRight('order.move');
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ закрыт');
        }
        if ($order->type === 'delivery') {
            self::fail(409, 'Заказ доставки нельзя пересадить');
        }
        if (! $this->findTable($tableId)) {
            self::fail(404, 'Стол не найден');
        }
        $order->tableId = $tableId;

        return $order;
    }

    public function documents(int $orderId): array
    {
        $this->findOrder($orderId);

        return array_values(array_filter($this->db->all('documents'), fn (stdClass $doc): bool => $doc->orderId === $orderId));
    }

    public function precheck(int $orderId, bool $bySeat): stdClass
    {
        $order = $this->findOrder($orderId);
        self::assertEditable($order);
        if (array_filter($order->lines, fn (stdClass $line): bool => $line->packageNo === null && ! $line->deleted)) {
            self::fail(409, 'Есть неотправленные блюда');
        }
        $order->status = 'precheck';
        $live = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        if ($bySeat) {
            foreach (self::seatsOf($order) as $seat) {
                $lines = array_values(array_filter($live, fn (stdClass $line): bool => $line->seat === $seat));
                $this->addDocument($order, 'precheck', $lines, self::linesAmount($lines), null, $seat);
            }
        } else {
            $this->addDocument($order, 'precheck', $live, (float) $order->total, null, null);
        }

        return $order;
    }

    public function cancelPrecheck(int $orderId, mixed $reasonId): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status !== 'precheck') {
            self::fail(409, 'Пречек не напечатан');
        }
        if (! $this->deleteReason($reasonId)) {
            self::fail(400, 'Нужна причина отмены');
        }
        $order->status = 'open';
        $live = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        $this->addDocument($order, 'precheckCancel', $live, (float) $order->total, null, null);

        return $order;
    }

    public function pay(int $orderId, mixed $payments): stdClass
    {
        $this->requireRight('pay');
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ уже закрыт');
        }
        $payments = self::cleanPayments($payments);
        $this->checkPayments($order, $payments);
        $this->sendLines($order);
        $this->closeOrder($order, $payments);
        $live = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        $this->addDocument($order, 'receipt', $live, (float) $order->total, null, null);

        return $order;
    }

    public function prepay(int $orderId, mixed $payments): stdClass
    {
        $this->requireRight('pay');
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ уже закрыт');
        }
        $payments = self::cleanPayments($payments);
        $sum = 0.0;
        foreach ($payments as $payment) {
            if (! $this->payType($payment['payTypeId']) || ! self::isNumber($payment['amount']) || ! ($payment['amount'] > 0)) {
                self::fail(400, 'Неверный платёж');
            }
            $sum += $payment['amount'];
        }
        if (! ($sum > 0)) {
            self::fail(400, 'Введите сумму предоплаты');
        }
        if (self::round($sum) > self::dueOf($order)) {
            self::fail(400, 'Предоплата больше суммы заказа');
        }
        $list = $order->prepaid ?? [];
        foreach ($payments as $payment) {
            $list[] = (object) $payment;
        }
        $order->prepaid = $list;
        $live = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        $this->addDocument($order, 'prepay', $live, self::round($sum), null, null);

        return $order;
    }

    public function refundOrder(int $orderId, mixed $items, mixed $reasonId, mixed $managerPin): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status !== 'closed') {
            self::fail(409, 'Чек ещё не оплачен');
        }
        if (! empty($order->voided)) {
            self::fail(409, 'Чек аннулирован');
        }
        $reason = $this->deleteReason($reasonId);
        if (! $reason) {
            self::fail(400, 'Нужна причина возврата');
        }
        $by = $this->confirmedBy('order.void', $managerPin);
        if (! is_array($items) || ! $items) {
            self::fail(400, 'Выберите блюда для возврата');
        }
        $goods = self::round($order->total - $order->deliveryFee);
        $factor = $order->subtotal > 0 ? $goods / $order->subtotal : 1;
        $lines = [];
        $back = [];
        $amount = 0.0;
        foreach ($items as $item) {
            $line = null;
            foreach ($order->lines as $entry) {
                if ($entry->id === ($item['lineId'] ?? null) && ! $entry->deleted) {
                    $line = $entry;
                }
            }
            if (! $line) {
                self::fail(404, 'Строка не найдена');
            }
            $left = self::round3($line->qty - self::refundedQty($order, $line->id));
            $qty = $item['qty'] ?? null;
            if (! self::isNumber($qty) || ! ($qty > 0) || $qty > $left) {
                self::fail(400, 'Можно вернуть не больше '.$left.': '.$line->name);
            }
            $sum = self::round(self::lineAmount($line) / $line->qty * $qty * $factor);
            $amount += $sum;
            $lines[] = (object) ['lineId' => $line->id, 'name' => $line->name, 'qty' => $qty, 'amount' => $sum];
            $copy = PosDb::copy($line);
            $copy->qty = $qty;
            $back[] = $copy;
            $this->returnPortions($copy);
        }
        $amount = min(self::round($amount), self::round($order->total - self::refundOf($order)));
        $cashType = null;
        foreach ($this->db->all('payTypes') as $type) {
            if ($type->kind === 'cash' && ! $cashType) {
                $cashType = $type;
            }
        }
        $cashType ??= $this->db->all('payTypes')[0] ?? null;
        $payments = $cashType ? [(object) ['payTypeId' => $cashType->id, 'amount' => $amount]] : [];
        $refunds = $order->refunds ?? [];
        $refunds[] = (object) [
            'id' => count($refunds) + 1, 'at' => self::now(), 'by' => $by, 'byName' => $this->employeeName($by),
            'reasonId' => $reason->id, 'reason' => $reason->name, 'lines' => $lines, 'amount' => $amount, 'payments' => $payments,
        ];
        $order->refunds = $refunds;
        app(PosStock::class)->writeRefundStock($order, $back);
        $document = $this->addDocument($order, 'refund', $back, -$amount, null, null);
        $document->payments = PosDb::copy($payments);

        return $order;
    }

    public function cancelOrder(int $orderId, mixed $reasonId): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status === 'closed') {
            self::fail(409, 'Заказ уже закрыт');
        }
        if ($order->type === 'delivery') {
            self::fail(409, 'Доставку отменяют в разделе «Доставка»');
        }
        if ($order->status === 'precheck') {
            self::fail(409, 'Сначала отмените пречек');
        }
        if (! empty($order->prepaid)) {
            self::fail(409, 'По заказу есть предоплата, его нужно оплатить');
        }
        $lines = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        if ($lines && ! $this->deleteReason($reasonId)) {
            self::fail(400, 'Нужна причина удаления');
        }
        foreach ($lines as $line) {
            $line->deleted = true;
            $line->deleteReasonId = $reasonId;
            if ($line->packageNo === null) {
                $this->returnPortions($line);
            }
        }
        $this->recount($order, false);
        $order->payments = [];
        $order->status = 'closed';
        $order->cancelled = true;
        $order->closedAt = self::now();

        return $order;
    }

    public function voidOrder(int $orderId, mixed $reasonId, mixed $managerPin): stdClass
    {
        $order = $this->findOrder($orderId);
        if ($order->status !== 'closed') {
            self::fail(409, 'Чек ещё не оплачен');
        }
        if (! empty($order->voided)) {
            self::fail(409, 'Чек уже аннулирован');
        }
        if (! empty($order->refunds)) {
            self::fail(409, 'По чеку уже был возврат, оформите возврат остального');
        }
        $shift = $this->db->find('shifts', $order->shiftId);
        if (! $shift || $shift->status !== 'open') {
            self::fail(409, 'Смена чека закрыта, аннулировать нельзя');
        }
        $cash = $this->db->find('cashShifts', $order->cashShiftId);
        if ($cash && $cash->status !== 'open') {
            self::fail(409, 'Кассовая смена чека закрыта, аннулировать нельзя');
        }
        $reason = $this->deleteReason($reasonId);
        if (! $reason) {
            self::fail(400, 'Нужна причина аннулирования');
        }
        $by = $this->confirmedBy('order.void', $managerPin);
        $lines = array_values(array_filter($order->lines, fn (stdClass $line): bool => ! $line->deleted));
        foreach ($lines as $line) {
            $this->returnPortions($line);
        }
        foreach ($this->db->all('stockDocs') as $doc) {
            if ($doc->kind === 'sale' && $doc->orderId === $order->id && $doc->status === 'posted') {
                $doc->status = 'draft';
                $doc->postedAt = null;
                $doc->comment .= ', чек аннулирован';
            }
        }
        $order->voided = (object) [
            'at' => self::now(), 'by' => $by, 'byName' => $this->employeeName($by),
            'reasonId' => $reason->id, 'reason' => $reason->name, 'amount' => $order->total,
        ];
        $this->addDocument($order, 'void', $lines, -$order->total, null, null);

        return $order;
    }

    // ---------------------------------------------------------------- kitchen

    /**
     * @param  list<stdClass>  $lines
     * @return list<stdClass>
     */
    private function stationLines(array $lines, ?int $stationId): array
    {
        if ($stationId === null) {
            return $lines;
        }

        return array_values(array_filter($lines, function (stdClass $line) use ($stationId): bool {
            $dish = $this->dish($line->dishId);

            return $dish ? $dish->stationId === $stationId : $stationId === 1;
        }));
    }

    public function buildTicket(stdClass $order, int $packageNo, array $lines, ?int $stationId = null): array
    {
        $sentAt = $this->db->meta()->sentAt->{self::packageKey($order->id, $packageNo)} ?? $order->openedAt;
        $cookMinutes = 0;
        foreach ($lines as $line) {
            $dish = $this->dish($line->dishId);
            if ($dish && $dish->cookMinutes > $cookMinutes) {
                $cookMinutes = $dish->cookMinutes;
            }
        }
        $due = CarbonImmutable::parse($sentAt)->addSeconds((int) round($cookMinutes * 60));
        $late = CarbonImmutable::now()->greaterThan($due)
            && (bool) array_filter($lines, fn (stdClass $line): bool => in_array($line->kitchenState, ['sent', 'started'], true));

        return [
            'orderId' => $order->id, 'orderNumber' => $order->number, 'orderType' => $order->type,
            'tableName' => $this->ticketPlace($order), 'packageNo' => $packageNo, 'sentAt' => $sentAt,
            'lines' => PosDb::copy(array_values($lines)), 'calledCourses' => $order->calledCourses,
            'stationId' => $stationId, 'cookMinutes' => $cookMinutes, 'dueAt' => self::iso($due), 'late' => $late,
        ];
    }

    public function kitchenQueue(?int $stationId): array
    {
        $this->requireRight('kitchen');
        $tickets = [];
        foreach ($this->db->all('orders') as $order) {
            if (! empty($order->voided) || ($order->type === 'delivery' && $order->status === 'closed')) {
                continue;
            }
            $groups = [];
            foreach ($this->stationLines($order->lines, $stationId) as $line) {
                if ($line->packageNo !== null && ! $line->deleted && $line->kitchenState !== 'taken' && $line->kitchenState !== 'new') {
                    $groups[$line->packageNo][] = $line;
                }
            }
            ksort($groups);
            foreach ($groups as $packageNo => $lines) {
                $tickets[] = $this->buildTicket($order, (int) $packageNo, $lines, $stationId);
            }
        }
        usort($tickets, fn (array $a, array $b): int => strcmp($a['sentAt'], $b['sentAt']));

        return $tickets;
    }

    public function setLineKitchenState(int $lineId, mixed $state): array
    {
        $this->requireRight('kitchen');
        if (! in_array($state, ['new', 'sent', 'started', 'ready', 'taken'], true)) {
            self::fail(400, 'Неверный статус');
        }
        foreach ($this->db->all('orders') as $order) {
            foreach ($order->lines as $line) {
                if ($line->id === $lineId) {
                    if ($line->packageNo === null || $line->deleted) {
                        self::fail(409, 'Строка не на кухне');
                    }
                    $line->kitchenState = $state;
                    $lines = array_values(array_filter($order->lines, fn (stdClass $item): bool => $item->packageNo === $line->packageNo && ! $item->deleted));

                    return $this->buildTicket($order, $line->packageNo, $lines);
                }
            }
        }
        self::fail(404, 'Строка не найдена');
    }

    public function bumpTicket(int $orderId, int $packageNo, ?int $stationId): array
    {
        $this->requireRight('kitchen');
        $order = $this->findOrder($orderId);
        $lines = $this->stationLines(array_values(array_filter(
            $order->lines,
            fn (stdClass $line): bool => $line->packageNo === $packageNo && ! $line->deleted && $line->kitchenState !== 'taken' && $line->kitchenState !== 'new',
        )), $stationId);
        if (! $lines) {
            self::fail(409, 'Нечего отдавать');
        }
        $states = (object) [];
        foreach ($lines as $line) {
            $states->{$line->id} = $line->kitchenState;
            $line->kitchenState = 'taken';
        }
        $meta = $this->db->meta();
        $meta->bumps[] = (object) ['orderId' => $order->id, 'packageNo' => $packageNo, 'stationId' => $stationId, 'states' => $states, 'at' => self::now(), 'by' => $this->userId()];
        if (count($meta->bumps) > 50) {
            $meta->bumps = array_slice($meta->bumps, -50);
        }

        return $this->buildTicket($order, $packageNo, $lines, $stationId);
    }

    public function recallTicket(?int $stationId): array
    {
        $this->requireRight('kitchen');
        $meta = $this->db->meta();
        $index = count($meta->bumps) - 1;
        while ($index >= 0 && $meta->bumps[$index]->stationId !== $stationId) {
            $index--;
        }
        if ($index < 0) {
            self::fail(404, 'Нет отданных заказов');
        }
        $bump = $meta->bumps[$index];
        array_splice($meta->bumps, $index, 1);
        $order = $this->findOrder($bump->orderId);
        $lines = [];
        foreach (get_object_vars($bump->states) as $lineId => $state) {
            foreach ($order->lines as $line) {
                if ($line->id === (int) $lineId && ! $line->deleted) {
                    $line->kitchenState = $state;
                    $lines[] = $line;
                }
            }
        }

        return $this->buildTicket($order, $bump->packageNo, $lines, $stationId);
    }

    // ---------------------------------------------------------------- shift api

    public function startShift(mixed $startCash): stdClass
    {
        if (! $this->hasRight('shift.manage') && ! $this->hasRight('shift.closeGeneral')) {
            self::fail(403, 'Нет права: shift.manage');
        }
        if ($this->openShift()) {
            self::fail(409, 'Смена уже открыта');
        }
        $amount = $startCash === null ? 0 : $startCash;
        if (! self::isNumber($amount) || ! ($amount >= 0)) {
            self::fail(400, 'Неверная сумма');
        }
        $shift = $this->createShift();
        if ($amount > 0) {
            $cash = $this->ensureCashShift();
            $shift->cashMoves[] = (object) [
                'id' => $this->db->next('move'), 'kind' => 'in', 'amount' => $amount, 'comment' => 'Начальная сумма',
                'at' => self::now(), 'by' => $this->userId(), 'cashShiftId' => $cash->id,
            ];
        }

        return $shift;
    }

    public function cashMove(mixed $kind, mixed $amount, mixed $comment): stdClass
    {
        $this->requireRight('shift.manage');
        if (! in_array($kind, ['in', 'out'], true)) {
            self::fail(400, 'Неверный вид операции');
        }
        if (! self::isNumber($amount) || ! ($amount > 0)) {
            self::fail(400, 'Неверная сумма');
        }
        $shift = $this->ensureShift();
        if ($kind === 'out' && $amount > $this->buildShiftReport($shift, 'X')['cashInDrawer']) {
            self::fail(409, 'В кассе недостаточно наличных');
        }
        $cash = $this->ensureCashShift();
        $shift->cashMoves[] = (object) [
            'id' => $this->db->next('move'), 'kind' => $kind, 'amount' => $amount, 'comment' => (string) $comment,
            'at' => self::now(), 'by' => $this->userId(), 'cashShiftId' => $cash->id,
        ];

        return $shift;
    }

    public function xReport(): array
    {
        $this->requireRight('reports');

        return $this->buildShiftReport($this->requireShift(), 'X');
    }

    public function closeCashShift(): array
    {
        $this->requireRight('shift.closeCash');
        $cash = $this->openCash();
        if (! $cash) {
            self::fail(409, 'Кассовая смена не открыта');
        }
        $shift = $this->db->find('shifts', $cash->shiftId);
        if (! $shift) {
            self::fail(404, 'Общая смена не найдена');
        }
        $cash->status = 'closed';
        $cash->closedAt = self::now();
        $cash->closedBy = $this->userId();
        $report = $this->buildShiftReport($shift, 'Z', $cash);
        $this->storeReport('zReports', $report);

        return $report;
    }

    public function closeGeneral(): array
    {
        $this->requireRight('shift.closeGeneral');
        $shift = $this->requireShift();
        $orders = array_filter($this->db->all('orders'), fn (stdClass $order): bool => $order->shiftId === $shift->id);
        $prechecked = array_filter($orders, fn (stdClass $order): bool => $order->status === 'precheck');
        if ($prechecked) {
            self::fail(409, 'Есть заказы с пречеком ('.count($prechecked).'). Оплатите их или отмените пречек');
        }
        $open = array_values(array_filter($orders, fn (stdClass $order): bool => $order->status === 'open'));
        if ($open && ! $this->hasRight('shift.closeWithOpen')) {
            self::fail(409, 'Есть открытые заказы ('.count($open).'). Закройте их или перенесите в следующую смену');
        }
        $now = self::now();
        foreach ($this->db->all('cashShifts') as $cash) {
            if ($cash->status === 'open') {
                $cash->status = 'closed';
                $cash->closedAt = $now;
                $cash->closedBy = $this->userId();
                $this->storeReport('zReports', $this->buildShiftReport($shift, 'Z', $cash));
            }
        }
        $shift->status = 'closed';
        $shift->closedAt = $now;
        $shift->closedBy = $this->userId();
        $report = $this->buildShiftReport($shift, 'general');
        $report['movedOrders'] = count($open);
        $this->storeReport('generalReports', $report);
        $this->db->add('notices', (object) [
            'id' => $this->db->next('notice'), 'kind' => 'shift', 'title' => 'Смена №'.$shift->number.' закрыта',
            'text' => 'Выручка '.$report['revenue'].' с, чеков '.$report['orders'].', продано '.$report['items'].' шт.',
            'shiftId' => $shift->id, 'createdAt' => $now, 'read' => false,
        ]);
        if ($open) {
            $next = $this->createShift();
            foreach ($open as $order) {
                $order->shiftId = $next->id;
            }
        }

        return $report;
    }

    private function storeReport(string $kind, array $report): void
    {
        $item = PosDb::copy($report);
        $item->id = $this->db->next($kind);
        $this->db->add($kind, $item);
    }

    /**
     * Stored reports, newest first, without the storage id.
     */
    public function reports(string $kind): array
    {
        $this->requireRight('reports');

        return array_map(fn (stdClass $report): stdClass => self::withoutId($report), array_reverse($this->db->all($kind)));
    }

    public static function withoutId(stdClass $report): stdClass
    {
        $copy = PosDb::copy($report);
        unset($copy->id);

        return $copy;
    }

    public function ownerShiftReport(int $shiftId): stdClass|array
    {
        $this->requireOwner();
        foreach ($this->db->all('generalReports') as $report) {
            if ($report->shift->id === $shiftId) {
                return self::withoutId($report);
            }
        }
        $shift = $this->db->find('shifts', $shiftId);
        if (! $shift) {
            self::fail(404, 'Смена не найдена');
        }

        return $this->buildShiftReport($shift, 'X');
    }

    // ---------------------------------------------------------------- reports

    private function addTotal(array &$list, int $payTypeId, float $amount): void
    {
        if (! isset($list[$payTypeId])) {
            $type = $this->payType($payTypeId);
            $list[$payTypeId] = ['payTypeId' => $payTypeId, 'name' => $type ? $type->name : (string) $payTypeId, 'amount' => 0.0];
        }
        $list[$payTypeId]['amount'] = self::round($list[$payTypeId]['amount'] + $amount);
    }

    private function isCash(int $payTypeId): bool
    {
        $type = $this->payType($payTypeId);

        return $type !== null && $type->kind === 'cash';
    }

    /**
     * Payments of a closed order by type, with the change taken out of cash first.
     */
    private function paidByType(stdClass $order): array
    {
        $result = [];
        $excess = self::round(self::paymentsSum($order->payments) - $order->total);
        $amounts = array_map(fn (stdClass $payment): float => (float) $payment->amount, $order->payments);
        foreach ([true, false] as $cashFirst) {
            foreach ($order->payments as $index => $payment) {
                if ($excess > 0 && $this->isCash($payment->payTypeId) === $cashFirst) {
                    $cut = min($excess, $amounts[$index]);
                    $amounts[$index] = self::round($amounts[$index] - $cut);
                    $excess = self::round($excess - $cut);
                }
            }
        }
        foreach ($order->payments as $index => $payment) {
            $this->addTotal($result, $payment->payTypeId, $amounts[$index]);
        }

        return $result;
    }

    public function buildShiftReport(stdClass $shift, string $kind, ?stdClass $cashShift = null): array
    {
        $allOrders = $this->db->all('orders');
        $orders = array_values(array_filter($allOrders, fn (stdClass $order): bool => $order->shiftId === $shift->id));
        $moves = $shift->cashMoves;
        $startCash = (float) $shift->startCash;
        $station = null;
        if ($cashShift) {
            $orders = array_values(array_filter($allOrders, fn (stdClass $order): bool => $order->cashShiftId === $cashShift->id));
            $moves = [];
            foreach ($this->db->all('shifts') as $entry) {
                foreach ($entry->cashMoves as $move) {
                    if ($move->cashShiftId === $cashShift->id) {
                        $moves[] = $move;
                    }
                }
            }
            $startCash = 0.0;
            $station = $cashShift->station;
        }
        $closed = array_values(array_filter($orders, fn (stdClass $order): bool => $order->status === 'closed' && empty($order->voided) && empty($order->cancelled)));
        $voided = array_values(array_filter($orders, fn (stdClass $order): bool => $order->status === 'closed' && ! empty($order->voided)));
        $voidAmount = 0.0;
        foreach ($voided as $order) {
            $voidAmount += $order->total;
        }
        $byPayType = [];
        $byWaiter = [];
        $topDishes = [];
        $items = 0.0;
        $revenue = 0.0;
        $subtotal = 0.0;
        $discountCount = 0;
        $discountAmount = 0.0;
        $markupCount = 0;
        $markupAmount = 0.0;
        $refundCount = 0;
        $refundAmount = 0.0;
        foreach ($closed as $order) {
            $back = self::refundOf($order);
            if ($back > 0 && ! empty($order->refunds)) {
                $refundCount += count($order->refunds);
                $refundAmount += $back;
                foreach ($order->refunds as $refund) {
                    foreach ($refund->payments as $pay) {
                        $this->addTotal($byPayType, $pay->payTypeId, -$pay->amount);
                    }
                }
            }
            $revenue += $order->total - $back;
            $subtotal += $order->subtotal;
            if ($order->discount) {
                $discountCount++;
                $discountAmount += $order->discountAmount;
            }
            if ($order->markup) {
                $markupCount++;
                $markupAmount += $order->markupAmount;
            }
            foreach ($this->paidByType($order) as $entry) {
                $this->addTotal($byPayType, $entry['payTypeId'], $entry['amount']);
            }
            $waiterId = $order->waiterId;
            $byWaiter[$waiterId] ??= ['waiterId' => $waiterId, 'name' => $this->employeeName($waiterId), 'orders' => 0, 'amount' => 0.0, 'items' => 0.0];
            $byWaiter[$waiterId]['orders']++;
            $byWaiter[$waiterId]['amount'] = self::round($byWaiter[$waiterId]['amount'] + $order->total - $back);
            foreach ($order->lines as $line) {
                if ($line->deleted) {
                    continue;
                }
                $items += $line->qty;
                $byWaiter[$waiterId]['items'] = self::round($byWaiter[$waiterId]['items'] + $line->qty);
                $topDishes[$line->dishId] ??= ['dishId' => $line->dishId, 'name' => $line->name, 'qty' => 0.0, 'amount' => 0.0];
                $topDishes[$line->dishId]['qty'] = self::round($topDishes[$line->dishId]['qty'] + $line->qty);
                $topDishes[$line->dishId]['amount'] = self::round($topDishes[$line->dishId]['amount'] + self::lineAmount($line));
            }
        }
        $topDishes = array_values($topDishes);
        usort($topDishes, fn (array $a, array $b): int => $b['qty'] <=> $a['qty']);
        $deletions = [];
        $deletedAmount = 0.0;
        foreach ($orders as $order) {
            foreach ($order->lines as $line) {
                if ($line->deleted) {
                    $reason = $this->deleteReason($line->deleteReasonId);
                    $amount = self::round(self::lineAmount($line));
                    $deletedAmount += $amount;
                    $deletions[] = [
                        'orderId' => $order->id, 'orderNumber' => $order->number, 'name' => $line->name, 'qty' => $line->qty,
                        'amount' => $amount, 'reasonId' => $line->deleteReasonId, 'reason' => $reason ? $reason->name : '',
                    ];
                }
            }
        }
        $cashIn = 0.0;
        $cashOut = 0.0;
        foreach ($moves as $move) {
            if ($move->kind === 'in') {
                $cashIn += $move->amount;
            } else {
                $cashOut += $move->amount;
            }
        }
        $prepaidCount = 0;
        $prepaidAmount = 0.0;
        $prepaidCash = 0.0;
        foreach ($orders as $order) {
            if ($order->status !== 'closed' && ! empty($order->prepaid)) {
                $prepaidCount++;
                foreach ($order->prepaid as $payment) {
                    $prepaidAmount += $payment->amount;
                    if ($this->isCash($payment->payTypeId)) {
                        $prepaidCash += $payment->amount;
                    }
                }
            }
        }
        $cashSales = 0.0;
        foreach ($byPayType as $entry) {
            if ($this->isCash($entry['payTypeId'])) {
                $cashSales += $entry['amount'];
            }
        }

        return [
            'kind' => $kind,
            'shift' => PosDb::copy($shift),
            'cashShift' => $cashShift ? PosDb::copy($cashShift) : null,
            'station' => $station,
            'createdAt' => self::now(),
            'orders' => count($closed),
            'openOrders' => count(array_filter($orders, fn (stdClass $order): bool => $order->status !== 'closed')),
            'revenue' => self::round($revenue),
            'subtotal' => self::round($subtotal),
            'avgCheck' => $closed ? self::round($revenue / count($closed)) : 0,
            'byPayType' => array_values($byPayType),
            'byWaiter' => array_values($byWaiter),
            'discounts' => ['count' => $discountCount, 'amount' => self::round($discountAmount)],
            'markups' => ['count' => $markupCount, 'amount' => self::round($markupAmount)],
            'movedOrders' => 0,
            'deletions' => ['count' => count($deletions), 'amount' => self::round($deletedAmount), 'lines' => $deletions],
            'voids' => ['count' => count($voided), 'amount' => self::round($voidAmount)],
            'refunds' => ['count' => $refundCount, 'amount' => self::round($refundAmount)],
            'cashIn' => self::round($cashIn),
            'cashOut' => self::round($cashOut),
            'prepaid' => ['count' => $prepaidCount, 'amount' => self::round($prepaidAmount)],
            'cashInDrawer' => self::round($startCash + $cashSales + $prepaidCash + $cashIn - $cashOut),
            'items' => self::round($items),
            'topDishes' => $topDishes,
        ];
    }

    public static function inPeriod(string $date, array $query): bool
    {
        return $date >= $query['from'] && $date <= $query['to'];
    }

    public static function checkPeriod(array $query): array
    {
        $from = $query['from'] ?? '';
        $to = $query['to'] ?? '';
        if (! is_string($from) || ! is_string($to) || $from === '' || $to === '' || $from > $to) {
            self::fail(400, 'Неверный период');
        }

        return ['from' => $from, 'to' => $to];
    }

    private static function dayKey(string $value): string
    {
        return self::local($value)->format('Y-m-d');
    }

    public function periodReport(array $query): array
    {
        $this->requireRight('reports');
        $query = self::checkPeriod($query);
        $cancelledIds = [];
        foreach ($this->db->all('deliveries') as $record) {
            if ($record->status === 'cancelled') {
                $cancelledIds[] = $record->orderId;
            }
        }
        $orders = $this->db->all('orders');
        $closed = array_values(array_filter($orders, fn (stdClass $order): bool => $order->status === 'closed' && empty($order->voided)
            && empty($order->cancelled) && $order->closedAt && self::inPeriod($order->closedAt, $query) && ! in_array($order->id, $cancelledIds, true)));
        $voided = array_values(array_filter($orders, fn (stdClass $order): bool => $order->status === 'closed' && ! empty($order->voided)
            && self::inPeriod($order->voided->at, $query)));
        $byHour = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $byHour[] = ['hour' => $hour, 'orders' => 0, 'amount' => 0.0];
        }
        $byDay = [];
        $cursor = self::local($query['from'])->startOfDay();
        $last = self::dayKey($query['to']);
        while ($cursor->format('Y-m-d') <= $last && count($byDay) < 400) {
            $byDay[$cursor->format('Y-m-d')] = ['date' => $cursor->format('Y-m-d'), 'orders' => 0, 'revenue' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];
            $cursor = $cursor->addDay();
        }
        $day = function (string $value) use (&$byDay): string {
            $key = self::dayKey($value);
            $byDay[$key] ??= ['date' => $key, 'orders' => 0, 'revenue' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];

            return $key;
        };
        $byPayType = [];
        $dishTotals = [];
        $revenue = 0.0;
        $discountSum = 0.0;
        foreach ($closed as $order) {
            $back = self::refundOf($order);
            $revenue += $order->total - $back;
            $key = $day($order->closedAt);
            $byDay[$key]['orders']++;
            $byDay[$key]['revenue'] = self::round($byDay[$key]['revenue'] + $order->total - $back);
            $discountSum += $order->discountAmount;
            $hour = (int) self::local($order->closedAt)->format('G');
            $byHour[$hour]['orders']++;
            $byHour[$hour]['amount'] = self::round($byHour[$hour]['amount'] + $order->total);
            foreach ($this->paidByType($order) as $entry) {
                $this->addTotal($byPayType, $entry['payTypeId'], $entry['amount']);
            }
            foreach ($order->lines as $line) {
                if (! $line->deleted) {
                    $dishTotals[$line->dishId] ??= ['dishId' => $line->dishId, 'name' => $line->name, 'qty' => 0.0, 'amount' => 0.0];
                    $dishTotals[$line->dishId]['qty'] = self::round($dishTotals[$line->dishId]['qty'] + $line->qty);
                    $dishTotals[$line->dishId]['amount'] = self::round($dishTotals[$line->dishId]['amount'] + self::lineAmount($line));
                }
            }
        }
        $dishTotals = array_values($dishTotals);
        usort($dishTotals, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        $expensesByCategory = [];
        $expenseSum = 0.0;
        foreach ($this->db->all('expenses') as $expense) {
            if (self::inPeriod($expense->date, $query)) {
                $expenseSum += $expense->amount;
                $key = $day($expense->date);
                $byDay[$key]['expenses'] = self::round($byDay[$key]['expenses'] + $expense->amount);
                $expensesByCategory[$expense->category] ??= ['category' => $expense->category, 'amount' => 0.0];
                $expensesByCategory[$expense->category]['amount'] = self::round($expensesByCategory[$expense->category]['amount'] + $expense->amount);
            }
        }
        $expensesByCategory = array_values($expensesByCategory);
        usort($expensesByCategory, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        foreach ($byDay as $key => $entry) {
            $byDay[$key]['profit'] = self::round($entry['revenue'] - $entry['expenses']);
        }
        $byDay = array_values($byDay);
        usort($byDay, fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
        $voidsAmount = 0.0;
        foreach ($voided as $order) {
            $voidsAmount += $order->total;
        }

        return [
            'from' => $query['from'], 'to' => $query['to'], 'orders' => count($closed), 'revenue' => self::round($revenue),
            'avgCheck' => $closed ? self::round($revenue / count($closed)) : 0, 'discounts' => self::round($discountSum),
            'voids' => count($voided), 'voidsAmount' => self::round($voidsAmount), 'expenses' => self::round($expenseSum),
            'profit' => self::round($revenue - $expenseSum), 'topDishes' => array_slice($dishTotals, 0, 10), 'byHour' => $byHour,
            'byPayType' => array_values($byPayType), 'expensesByCategory' => $expensesByCategory, 'byDay' => $byDay,
            'delivery' => app(PosDelivery::class)->totals($query),
        ];
    }

    // ---------------------------------------------------------------- expenses

    public function expenses(array $query): array
    {
        $this->requireRight('expenses');
        $query = self::checkPeriod($query);
        $list = array_values(array_filter($this->db->all('expenses'), fn (stdClass $expense): bool => self::inPeriod($expense->date, $query)));
        usort($list, fn (stdClass $a, stdClass $b): int => strcmp($b->date, $a->date));

        return $list;
    }

    public function createExpense(array $data): stdClass
    {
        $this->requireRight('expenses');
        if (empty($data['category']) || ! is_string($data['category'])) {
            self::fail(400, 'Нужна категория');
        }
        if (! self::isNumber($data['amount'] ?? null) || ! ($data['amount'] > 0)) {
            self::fail(400, 'Неверная сумма');
        }
        if (empty($data['date']) || ! is_string($data['date'])) {
            self::fail(400, 'Нужна дата');
        }

        return $this->db->add('expenses', (object) [
            'id' => $this->db->next('expense'), 'category' => $data['category'], 'amount' => self::round($data['amount']),
            'comment' => (string) ($data['comment'] ?? ''), 'date' => $data['date'], 'createdBy' => $this->userId(),
        ]);
    }

    public function deleteExpense(int $id): void
    {
        $this->requireRight('expenses');
        $expense = $this->db->find('expenses', $id);
        if (! $expense) {
            self::fail(404, 'Расход не найден');
        }
        $this->db->remove('expenses', $expense);
    }

    // ---------------------------------------------------------------- notices

    public function notices(): array
    {
        $this->requireOwner();

        return array_reverse($this->db->all('notices'));
    }

    public function readNotice(int $id): stdClass
    {
        $this->requireOwner();
        $notice = $this->db->find('notices', $id);
        if (! $notice) {
            self::fail(404, 'Уведомление не найдено');
        }
        $notice->read = true;

        return $notice;
    }

    // ---------------------------------------------------------------- printing

    public function printDocument(int $printerId, mixed $document): array
    {
        $printer = $this->db->find('printers', $printerId);
        if (! $printer) {
            self::fail(404, 'Принтер не найден');
        }
        if (! $printer->active) {
            self::fail(503, 'Принтер «'.$printer->name.'» не отвечает');
        }
        if (! is_array($document) || empty($document['title'])) {
            self::fail(400, 'Нечего печатать');
        }
        [$host, $port] = self::printerAddress((string) $printer->address);
        $payments = [];
        foreach ($document['payments'] ?? [] as $payment) {
            $payments[] = ['name' => $this->payType($payment['payTypeId'] ?? null)?->name ?? 'Оплата', 'amount' => (float) ($payment['amount'] ?? 0)];
        }
        try {
            app(ReceiptPrinterService::class)->printDocument($document, $payments, $host, $port);
        } catch (\Throwable $error) {
            report($error);
            self::fail(503, 'Принтер «'.$printer->name.'» не отвечает');
        }

        return ['printerId' => $printer->id, 'printerName' => $printer->name];
    }

    /**
     * Network address of a printer: "host" or "host:port" from the reference,
     * otherwise the printer from config/printer.php.
     *
     * @return array{0: string, 1: int}
     */
    public static function printerAddress(string $address): array
    {
        $defaultPort = (int) config('printer.port');
        if (preg_match('/^([\w.-]+\.[\w.-]+|localhost)(?::(\d+))?$/', trim($address), $match)) {
            return [$match[1], isset($match[2]) ? (int) $match[2] : $defaultPort];
        }

        return [(string) config('printer.host'), $defaultPort];
    }

    public function stopList(): array
    {
        $list = [];
        foreach ($this->db->all('dishes') as $dish) {
            if ($dish->stop || $dish->remaining !== null) {
                $list[] = $this->stopView($dish);
            }
        }

        return $list;
    }

    public function setStop(int $dishId, array $data): array
    {
        $this->requireRight('stoplist.edit');
        $dish = $this->dish($dishId);
        if (! $dish) {
            self::fail(404, 'Блюдо не найдено');
        }
        $remaining = null;
        if (isset($data['remaining'])) {
            if (! self::isInteger($data['remaining']) || $data['remaining'] < 0) {
                self::fail(400, 'Остаток: целое число от 0');
            }
            $remaining = (int) $data['remaining'];
        }
        $dish->remaining = $remaining;
        $dish->stop = ! empty($data['stop']);
        if ($remaining === 0) {
            $dish->stop = true;
        }

        return $this->stopView($dish);
    }
}
