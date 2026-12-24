<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly ApiRecordStore $records,
    ) {}

    public function zones(): JsonResponse
    {
        return response()->json($this->records->all('deliveryZones'));
    }

    public function cancelReasons(): JsonResponse
    {
        return response()->json($this->records->all('cancelReasons'));
    }

    public function resource(Request $request, string $resource): JsonResponse
    {
        $this->access->requireRight($request, 'delivery.manage');
        $kind = 'delivery_'.$resource;
        if ($request->isMethod('GET')) {
            return response()->json($this->records->all($kind));
        }

        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->records->nextId($kind);
        $this->records->insert($kind, $data);

        return response()->json($data, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'delivery.manage');
        $delivery = collect($this->records->all('deliveries'))->firstWhere('id', $id);

        return $delivery
            ? response()->json($delivery)
            : response()->json(['message' => 'Доставка не найдена'], 404);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'delivery.manage');
        foreach ($this->records->all('deliveries') as $delivery) {
            if ($delivery['id'] === $id) {
                $found = array_merge($delivery, $request->all());
                $found['id'] = $id;
                $this->records->replace('deliveries', $found);

                return response()->json($found);
            }
        }

        return response()->json(['message' => 'Доставка не найдена'], 404);
    }

    public function action(Request $request, int $id, string $action): JsonResponse
    {
        $this->access->requireAnyRight($request, ['delivery.manage', 'delivery.courier']);
        $delivery = collect($this->records->all('deliveries'))->firstWhere('id', $id);
        if (! $delivery) {
            return response()->json(['message' => 'Доставка не найдена'], 404);
        }

        if ($action === 'status') {
            $delivery['status'] = $request->input('status');
        }
        if ($action === 'courier') {
            $delivery['courierId'] = (int) $request->input('courierId');
        }
        $this->records->replace('deliveries', $delivery);

        return response()->json($delivery);
    }

    public function courierDeliveries(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'delivery.courier');

        return response()->json($this->records->all('deliveries'));
    }

    public function take(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'delivery.courier');
        $delivery = collect($this->records->all('deliveries'))->firstWhere('id', $id);
        if (! $delivery) {
            return response()->json(['message' => 'Доставка не найдена'], 404);
        }

        $delivery['status'] = 'taken';
        $delivery['courierId'] = $request->user()->id;
        $this->records->replace('deliveries', $delivery);

        return response()->json($delivery);
    }
}
