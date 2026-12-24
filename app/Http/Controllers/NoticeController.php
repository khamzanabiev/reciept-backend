<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return response()->json(['message' => 'Нет права'], 403);
        }

        $rows = DB::table('api_notices')->latest('id')->get();

        return response()->json($rows->map(fn ($row) => json_decode($row->data, true))->values());
    }

    public function read(Request $request, int $id): JsonResponse
    {
        if ($request->user()->role !== 'owner') {
            return response()->json(['message' => 'Нет права'], 403);
        }

        $row = DB::table('api_notices')->find($id);
        if (! $row) {
            return response()->json(['message' => 'Уведомление не найдено'], 404);
        }

        $notice = json_decode($row->data, true);
        $notice['read'] = true;
        DB::table('api_notices')->where('id', $id)->update(['data' => json_encode($notice)]);

        return response()->json($notice);
    }
}
