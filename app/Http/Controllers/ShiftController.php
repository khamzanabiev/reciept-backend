<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShiftController extends Controller
{
    public function __construct(private readonly AccessService $access) {}

    public function current(): JsonResponse
    {
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();

        return response()->json($row ? json_decode($row->data, true) : null);
    }

    public function store(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'shift.manage');
        $number = DB::table('api_shifts')->count() + 1;
        $shift = [
            'id' => $number,
            'number' => $number,
            'status' => 'open',
            'openedAt' => now()->toIso8601String(),
            'closedAt' => null,
            'startCash' => (float) $request->input('startCash', 0),
            'cashMoves' => [],
        ];
        DB::table('api_shifts')->insert([
            'status' => 'open', 'kind' => 'general', 'data' => json_encode($shift),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json($shift, 201);
    }

    public function cashMove(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'shift.manage');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        if (! $row) {
            return response()->json(['message' => 'Смена не открыта'], 409);
        }

        $shift = json_decode($row->data, true);
        $shift['cashMoves'][] = [
            'kind' => $request->input('kind'),
            'amount' => (float) $request->input('amount'),
            'comment' => $request->input('comment'),
        ];
        DB::table('api_shifts')->where('id', $row->id)->update(['data' => json_encode($shift)]);

        return response()->json($shift);
    }

    public function close(Request $request, ReportController $reports): JsonResponse
    {
        $this->access->requireRight($request, 'shift.closeGeneral');
        $row = DB::table('api_shifts')->where('kind', 'general')->where('status', 'open')->latest('id')->first();
        if (! $row) {
            return response()->json(['message' => 'Смена не открыта'], 409);
        }

        $shift = json_decode($row->data, true);
        $shift['status'] = 'closed';
        $shift['closedAt'] = now()->toIso8601String();
        DB::table('api_shifts')->where('id', $row->id)->update([
            'status' => 'closed', 'data' => json_encode($shift), 'updated_at' => now(),
        ]);

        $report = $reports->shiftReport($shift, 'general');
        DB::table('api_notices')->insert([
            'data' => json_encode([
                'id' => DB::table('api_notices')->count() + 1,
                'kind' => 'shift',
                'title' => 'Смена №'.$shift['number'].' закрыта',
                'text' => 'Выручка '.($report['revenue'] ?? 0).' с, чеков '.$report['orders'].', продано '.$report['items'].' шт.',
                'shiftId' => $shift['id'],
                'createdAt' => now()->toIso8601String(),
                'read' => false,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json($report);
    }

    public function currentCash(): JsonResponse
    {
        $row = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'open')->latest('id')->first();

        return response()->json($row ? json_decode($row->data, true) : null);
    }

    public function closeCash(Request $request, ReportController $reports): JsonResponse
    {
        $this->access->requireRight($request, 'shift.closeCash');
        $row = DB::table('api_shifts')->where('kind', 'cash')->where('status', 'open')->latest('id')->first();
        $shift = $row
            ? json_decode($row->data, true)
            : ['id' => 1, 'number' => 1, 'status' => 'open', 'openedAt' => now()->toIso8601String(), 'startCash' => 0, 'cashMoves' => []];
        $shift['status'] = 'closed';
        $shift['closedAt'] = now()->toIso8601String();

        if ($row) {
            DB::table('api_shifts')->where('id', $row->id)->update([
                'status' => 'closed', 'data' => json_encode($shift), 'updated_at' => now(),
            ]);
        }

        return response()->json($reports->shiftReport($shift, 'Z'));
    }
}
