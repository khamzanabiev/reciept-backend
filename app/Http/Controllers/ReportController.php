<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use App\Services\Pos\PosDb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly Pos $pos,
        private readonly PosDb $db,
    ) {}

    public function xReport(): JsonResponse|Response
    {
        return $this->json($this->pos->xReport());
    }

    public function generalReports(): JsonResponse|Response
    {
        return $this->json($this->pos->reports('generalReports'));
    }

    public function zReports(): JsonResponse|Response
    {
        return $this->json($this->pos->reports('zReports'));
    }

    public function ownerShiftReport(int $id): JsonResponse|Response
    {
        return $this->json($this->pos->ownerShiftReport($id));
    }

    public function period(Request $request): JsonResponse|Response
    {
        return $this->json($this->pos->periodReport($request->query()));
    }

    public function expenseCategories(): JsonResponse|Response
    {
        return $this->json($this->db->meta()->expenseCategories ?? []);
    }

    public function expenses(Request $request): JsonResponse|Response
    {
        if ($request->isMethod('POST')) {
            return $this->json($this->pos->createExpense($this->body($request)), 201);
        }

        return $this->json($this->pos->expenses($request->query()));
    }

    public function destroyExpense(int $id): Response
    {
        $this->pos->deleteExpense($id);

        return response()->noContent();
    }
}
