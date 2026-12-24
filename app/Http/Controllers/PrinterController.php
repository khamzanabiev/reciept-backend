<?php

namespace App\Http\Controllers;

use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;

class PrinterController extends Controller
{
    public function __construct(private readonly ApiRecordStore $records) {}

    public function print(int $id): JsonResponse
    {
        $printer = collect($this->records->all('printers'))->firstWhere('id', $id);
        if (! $printer || ! ($printer['active'] ?? true)) {
            return response()->json(['message' => 'Принтер недоступен'], 503);
        }

        return response()->json([
            'printerId' => $id,
            'printerName' => $printer['name'] ?? 'Принтер',
        ]);
    }
}
