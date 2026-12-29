<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use App\Services\StatisticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly ApiRecordStore $records,
        private readonly StatisticsService $statistics,
    ) {}

    public function xReport(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        $shift = $row ? json_decode($row->data, true) : ['status' => 'open', 'cashMoves' => [], 'startCash' => 0];

        return response()->json($this->shiftReport($shift, 'X'));
    }

    public function generalReports(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'general')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'general'))->values());
    }

    public function zReports(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');
        $rows = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'closed')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => $this->shiftReport(json_decode($row->data, true), 'Z'))->values());
    }

    public function ownerShiftReport(Request $request, int $id): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return response()->json(['message' => 'Нет права'], 403);
        }
        $row = DB::table('api_shifts')->find($id);

        return $row
            ? response()->json($this->shiftReport(json_decode($row->data, true), 'general'))
            : response()->json(['message' => 'Смена не найдена'], 404);
    }

    public function period(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'reports');

        return response()->json($this->statistics->period());
    }

    public function expenseCategories(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');

        return response()->json(['Закупка', 'Хозтовары', 'Транспорт']);
    }

    public function expenses(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');
        if ($request->isMethod('POST')) {
            $data = $request->validate([
                'category' => 'required|string',
                'amount' => 'required|numeric',
                'comment' => 'nullable|string',
                'date' => 'required|string',
            ]);
            $data['id'] = $this->records->nextId('expenses');
            $this->records->insert('expenses', $data);

            return response()->json($data, 201);
        }

        return response()->json($this->records->all('expenses'));
    }

    public function destroyExpense(Request $request, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'expenses');
        $this->records->delete('expenses', $id);

        return response()->json(null);
    }

    /**
     * @param  array<string, mixed>  $shift
     * @return array<string, mixed>
     */
    public function shiftReport(array $shift, string $kind): array
    {
        return $this->statistics->shiftReport($shift, $kind);
    }
}
