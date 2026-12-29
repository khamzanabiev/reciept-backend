<?php

namespace App\Http\Controllers;

use App\Services\Pos\Pos;
use App\Services\Pos\PosDb;
use App\Services\Pos\PosRefs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CatalogController extends Controller
{
    public function __construct(
        private readonly PosDb $db,
        private readonly Pos $pos,
        private readonly PosRefs $refs,
    ) {}

    public function menu(): JsonResponse|Response
    {
        return $this->json([
            'categories' => $this->db->all('categories'),
            'dishes' => $this->db->all('dishes'),
            'modifierGroups' => $this->db->all('modifierGroups'),
        ]);
    }

    public function deleteReasons(): JsonResponse|Response
    {
        return $this->json($this->db->all('deleteReasons'));
    }

    public function payTypes(): JsonResponse|Response
    {
        return $this->json($this->db->all('payTypes'));
    }

    public function discounts(): JsonResponse|Response
    {
        return $this->json($this->db->all('discounts'));
    }

    public function markups(): JsonResponse|Response
    {
        return $this->json($this->db->all('markups'));
    }

    public function taxes(): JsonResponse|Response
    {
        return $this->json($this->db->all('taxes'));
    }

    public function printers(): JsonResponse|Response
    {
        return $this->json($this->db->all('printers'));
    }

    public function stations(): JsonResponse|Response
    {
        return $this->json($this->refs->stations());
    }

    public function halls(): JsonResponse|Response
    {
        return $this->json($this->db->all('halls'));
    }

    public function stoplist(): JsonResponse|Response
    {
        return $this->json($this->pos->stopList());
    }

    public function updateStoplist(Request $request, int $dishId): JsonResponse|Response
    {
        return $this->json($this->pos->setStop($dishId, $this->body($request)));
    }
}
