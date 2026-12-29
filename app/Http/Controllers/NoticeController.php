<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class NoticeController extends Controller
{
    public function __construct(private readonly Pos $pos) {}

    public function index(): JsonResponse|Response
    {
        return $this->json($this->pos->notices());
    }

    public function read(int $id): JsonResponse|Response
    {
        return $this->json($this->pos->readNotice($id));
    }
}
