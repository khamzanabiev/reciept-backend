<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function pay(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->pay($id, $this->body($request)['payments'] ?? null));
    }

    public function prepay(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->prepay($id, $this->body($request)['payments'] ?? null));
    }

    public function refund(Request $request, int $id): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->pos->refundOrder($id, $data['items'] ?? null, $data['reasonId'] ?? null, $data['managerPin'] ?? null));
    }

    public function void(Request $request, int $id): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->pos->voidOrder($id, $data['reasonId'] ?? null, $data['managerPin'] ?? null));
    }
}
