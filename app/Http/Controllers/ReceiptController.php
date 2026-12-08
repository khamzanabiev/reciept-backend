<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTO\ReceiptData;
use App\Services\ReceiptPrinterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class ReceiptController extends Controller
{
    public function print(
        Request $request,
        ReceiptPrinterService $printer
    ): JsonResponse {
        $data = $request->validate([
            'receipt_number' => ['required', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:100'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:200'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.price' => ['required', 'numeric', 'min:0'],

            'total' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $receipt = ReceiptData::fromArray($data);

            $printer->print($receipt);

            return response()->json([
                'success' => true,
                'message' => 'Чек отправлен на печать',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Не удалось распечатать чек',
            ], 500);
        }
    }
}