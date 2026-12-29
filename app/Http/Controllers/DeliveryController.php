<?php

namespace App\Http\Controllers;

use App\Services\Pos\PosDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DeliveryController extends Controller
{
    public function __construct(private readonly PosDelivery $delivery) {}

    public function zones(): JsonResponse|Response
    {
        return $this->json($this->delivery->zones());
    }

    public function couriers(): JsonResponse|Response
    {
        return $this->json($this->delivery->couriers());
    }

    public function customers(Request $request): JsonResponse|Response
    {
        return $this->json($this->delivery->findCustomers((string) $request->query('search', '')));
    }

    public function customerByPhone(Request $request): JsonResponse|Response
    {
        return $this->json($this->delivery->customerByPhoneView((string) $request->query('phone', '')));
    }

    public function customerHistory(int $id): JsonResponse|Response
    {
        return $this->json($this->delivery->customerHistory($id));
    }

    public function cancelReasons(): JsonResponse|Response
    {
        return $this->json($this->delivery->cancelReasons());
    }

    public function index(Request $request): JsonResponse|Response
    {
        return $this->json($this->delivery->list($request->query()));
    }

    public function store(Request $request): JsonResponse|Response
    {
        return $this->json($this->delivery->create($this->body($request)), 201);
    }

    public function show(int $id): JsonResponse|Response
    {
        return $this->json($this->delivery->show($id));
    }

    public function update(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->delivery->update($id, $this->body($request)));
    }

    public function status(Request $request, int $id): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->delivery->setStatus($id, $data['status'] ?? null, $data['cancelReasonId'] ?? null));
    }

    public function courier(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->delivery->assignCourier($id, $this->body($request)['courierId'] ?? null));
    }

    public function mine(): JsonResponse|Response
    {
        return $this->json($this->delivery->mine());
    }

    public function available(): JsonResponse|Response
    {
        return $this->json($this->delivery->available());
    }

    public function take(int $id): JsonResponse|Response
    {
        return $this->json($this->delivery->take($id));
    }
}
