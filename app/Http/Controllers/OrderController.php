<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use App\Services\OrderStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderStore $orders,
        private readonly ApiRecordStore $records,
        private readonly AccessService $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'open');
        if ($status === 'closed') {
            $this->access->requireAnyRight($request, ['pay', 'order.void']);
        }

        return response()->json($this->orders->list($status));
    }

    public function store(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $data = $request->validate([
            'tableId' => 'nullable|integer',
            'guests' => 'nullable|integer',
            'dining' => 'nullable|string',
        ]);

        return response()->json($this->orders->create($request->user(), $data), 201);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->orders->find($id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->access->requireAnyRight($request, ['order.move', 'order.any']);
        $order = $this->orders->find($id);
        foreach (['tableId', 'guests', 'waiterId'] as $field) {
            if ($request->has($field)) {
                $order[$field] = $request->input($field);
            }
        }
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function storeLine(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $data = $request->validate([
            'dishId' => 'required|integer',
            'qty' => 'required|numeric|min:0.01',
            'modifiers' => 'nullable|array',
            'course' => 'nullable|integer',
            'seat' => 'nullable|integer',
            'variantId' => 'nullable|integer',
        ]);
        $order = $this->orders->find($id);
        $dish = collect($this->records->all('dishes'))->firstWhere('id', (int) $data['dishId']);
        $order['lines'][] = [
            'id' => (int) ((microtime(true) * 1000) % 10000000),
            'dishId' => (int) $data['dishId'],
            'name' => $dish['name'] ?? 'Блюдо',
            'price' => $dish['price'] ?? 0,
            'qty' => (float) $data['qty'],
            'packageNo' => $order['packageNo'] ?? 1,
            'kitchenState' => 'new',
            'deleted' => false,
            'deleteReasonId' => null,
            'createdBy' => $request->user()->id,
            'modifiers' => $data['modifiers'] ?? [],
            'course' => $data['course'] ?? 1,
            'seat' => $data['seat'] ?? null,
            'discount' => null,
            'discountAmount' => 0,
            'markup' => null,
            'markupAmount' => 0,
        ];
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function updateLine(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $order = $this->orders->find($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                foreach (['qty', 'modifiers', 'course'] as $field) {
                    if ($request->has($field)) {
                        $line[$field] = $request->input($field);
                    }
                }
            }
        }
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function updateLineSeat(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $order = $this->orders->find($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                $line['seat'] = (int) $request->input('seat');
            }
        }
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function destroyLine(Request $request, int $id, int $lineId): JsonResponse
    {
        $this->access->requireRight($request, 'line.delete');
        $order = $this->orders->find($id);
        foreach ($order['lines'] as &$line) {
            if ($line['id'] === $lineId) {
                $line['deleted'] = true;
                $line['deleteReasonId'] = $request->query('reason');
            }
        }
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $order = $this->orders->find($id);
        foreach ($order['lines'] as &$line) {
            if (! $line['deleted'] && $line['kitchenState'] === 'new') {
                $line['kitchenState'] = 'sent';
            }
        }
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function serveCourse(Request $request, int $id, int $course): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $order = $this->orders->find($id);
        $order['calledCourses'][] = $course;
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function precheck(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'precheck.print');
        $order = $this->orders->find($id);
        $order['status'] = 'precheck';
        $order['documents'][] = $this->orders->document($order, 'precheck', 'Пречек', $request->user());
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function cancelPrecheck(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'precheck.cancel');
        $order = $this->orders->find($id);
        $order['status'] = 'open';
        $order['documents'][] = $this->orders->document($order, 'precheckCancel', 'Отмена пречека', $request->user());
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function documents(int $id): JsonResponse
    {
        $order = $this->orders->find($id);

        return response()->json($order['documents'] ?? []);
    }

    public function discount(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'discount.apply');
        $order = $this->orders->find($id);
        $discountId = (int) $request->input('discountId');
        $discount = collect($this->records->all('discounts'))->firstWhere('id', $discountId);
        $order['discount'] = $discountId;
        $order['discountAmount'] = (float) ($discount['value'] ?? 0);
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function deleteDiscount(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'discount.apply');
        $order = $this->orders->find($id);
        $order['discount'] = null;
        $order['discountAmount'] = 0;
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function markup(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'markup.apply');
        $order = $this->orders->find($id);
        $markupId = (int) $request->input('markupId');
        $markup = collect($this->records->all('markups'))->firstWhere('id', $markupId);
        $order['markup'] = $markupId;
        $order['markupAmount'] = (float) ($markup['value'] ?? 0);
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function deleteMarkup(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'markup.apply');
        $order = $this->orders->find($id);
        $order['markup'] = null;
        $order['markupAmount'] = 0;
        $this->orders->recalculate($order);
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function split(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.split');
        $from = $this->orders->find($id);
        $to = $this->orders->create($request->user(), ['tableId' => $from['tableId'], 'guests' => 1]);
        foreach ((array) $request->input('items', []) as $item) {
            foreach ($from['lines'] as &$line) {
                if ($line['id'] === (int) $item['lineId']) {
                    $moved = $line;
                    $moved['qty'] = (float) $item['qty'];
                    $to['lines'][] = $moved;
                    $line['qty'] = max(0, (float) $line['qty'] - (float) $item['qty']);
                }
            }
        }
        $this->orders->recalculate($from);
        $this->orders->recalculate($to);
        $this->orders->save($id, $from);
        $this->orders->save($to['id'], $to);

        return response()->json(['from' => $from, 'to' => $to]);
    }

    public function splitSeats(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.split');
        $from = $this->orders->find($id);
        $items = [];
        foreach ($from['lines'] as $line) {
            if (in_array($line['seat'], $request->input('seats', []), true)) {
                $items[] = ['lineId' => $line['id'], 'qty' => $line['qty']];
            }
        }
        $request->merge(['items' => $items]);

        return $this->split($request, $id);
    }

    public function move(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.move');
        $order = $this->orders->find($id);
        $order['tableId'] = (int) $request->input('tableId');
        $this->orders->save($id, $order);

        return response()->json($order);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'order.create');
        $order = $this->orders->find($id);
        $order['status'] = 'cancelled';
        $order['documents'][] = $this->orders->document($order, 'void', 'Отмена заказа', $request->user());
        $this->orders->save($id, $order);

        return response()->json($order);
    }
}
