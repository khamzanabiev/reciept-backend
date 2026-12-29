<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PrinterController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function print(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->pos->printDocument($id, $this->body($request)['document'] ?? null));
    }
}
