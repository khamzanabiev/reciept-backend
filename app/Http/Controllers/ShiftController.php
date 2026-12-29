<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShiftController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function current(): JsonResponse|Response
    {
        return $this->json($this->pos->openShift());
    }

    public function store(Request $request): JsonResponse|Response
    {
        return $this->json($this->pos->startShift($this->body($request)['startCash'] ?? null), 201);
    }

    public function cashMove(Request $request): JsonResponse|Response
    {
        $data = $this->body($request);

        return $this->json($this->pos->cashMove($data['kind'] ?? null, $data['amount'] ?? null, $data['comment'] ?? ''));
    }

    public function close(): JsonResponse|Response
    {
        return $this->json($this->pos->closeGeneral());
    }

    public function currentCash(): JsonResponse|Response
    {
        return $this->json($this->pos->openCash());
    }

    public function closeCash(): JsonResponse|Response
    {
        return $this->json($this->pos->closeCashShift());
    }
}
