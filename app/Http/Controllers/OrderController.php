<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrderController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function index(Request $request): JsonResponse|Response
    {
        if ($request->query('status') === 'closed') {
            return $this->json($this->pos->closedOrders());
        }

        return $this->json($this->pos->openOrders());
    }

    public function store(Request $request): JsonResponse|Response
    {
        return $this->json($this->pos->createOrder($this->body($request)), 201);
    }

    public function show(int $id): JsonResponse|Response
    {
        return $this->json($this->pos->findOrder($id));
    }

    public function update(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->updateOrder($id, $this->body($request)));
    }

    public function storeLine(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->addLine($id, $this->body($request)));
    }

    public function updateLine(Request $request, int $id, int $lineId): JsonResponse|Response
    {
        return $this->json($this->pos->updateLine($id, $lineId, $this->body($request)));
    }

    public function updateLineSeat(Request $request, int $id, int $lineId): JsonResponse|Response
    {
        return $this->json($this->pos->setLineSeat($id, $lineId, $this->body($request)['seat'] ?? null));
    }

    public function destroyLine(Request $request, int $id, int $lineId): JsonResponse|Response
    {
        return $this->json($this->pos->deleteLine($id, $lineId, $this->queryId($request, 'reason')));
    }

    public function send(int $id): JsonResponse|Response
    {
        return $this->json($this->pos->sendOrder($id));
    }

    public function serveCourse(int $id, int $course): JsonResponse|Response
    {
        return $this->json($this->pos->serveCourse($id, $course));
    }

    public function precheck(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->precheck($id, ($this->body($request)['bySeat'] ?? false) === true));
    }

    public function cancelPrecheck(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->cancelPrecheck($id, $this->body($request)['reasonId'] ?? null));
    }

    public function documents(int $id): JsonResponse|Response
    {
        return $this->json($this->pos->documents($id));
    }

    public function discount(Request $request, int $id): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->pos->applyAdjustment('discount', $id, $data['discountId'] ?? null, $data['managerPin'] ?? null, $data['lineId'] ?? null));
    }

    public function deleteDiscount(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->removeAdjustment('discount', $id, $this->queryId($request, 'lineId')));
    }

    public function markup(Request $request, int $id): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->pos->applyAdjustment('markup', $id, $data['markupId'] ?? null, $data['managerPin'] ?? null, $data['lineId'] ?? null));
    }

    public function deleteMarkup(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->removeAdjustment('markup', $id, $this->queryId($request, 'lineId')));
    }

    public function split(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->splitOrder($id, $this->body($request)['items'] ?? null));
    }

    public function splitSeats(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->splitBySeats($id, $this->body($request)['seats'] ?? null));
    }

    public function move(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->moveOrder($id, $this->body($request)['tableId'] ?? null));
    }

    public function cancel(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->cancelOrder($id, $this->body($request)['reasonId'] ?? null));
    }
}
