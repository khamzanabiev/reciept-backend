<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class KitchenController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function index(Request $request): JsonResponse|Response
    {
        return $this->json($this->pos->kitchenQueue($this->queryId($request, 'stationId')));
    }

    public function updateLine(Request $request, int $lineId): JsonResponse|Response
    {
        return $this->json($this->pos->setLineKitchenState($lineId, $this->body($request)['state'] ?? null));
    }

    public function bump(Request $request, int $orderId, int $packageNo): JsonResponse|Response
    {
        return $this->json($this->pos->bumpTicket($orderId, $packageNo, $this->stationOf($request)));
    }

    public function recall(Request $request): JsonResponse|Response
    {
        return $this->json($this->pos->recallTicket($this->stationOf($request)));
    }

    private function stationOf(Request $request): ?int
    {
        $stationId = $this->body($request)['stationId'] ?? null;

        return $stationId === null ? null : (int) $stationId;
    }
}
