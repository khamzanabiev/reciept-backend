<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function __construct(
        private readonly ApiRecordStore $records,
        private readonly AccessService $access,
    ) {}

    public function menu(): JsonResponse
    {
        $this->records->seed();

        return response()->json([
            'categories' => $this->records->all('categories'),
            'dishes' => $this->records->all('dishes'),
            'modifierGroups' => $this->records->all('modifierGroups'),
        ]);
    }

    public function deleteReasons(): JsonResponse
    {
        return response()->json($this->records->all('deleteReasons'));
    }

    public function payTypes(): JsonResponse
    {
        return response()->json($this->records->all('payTypes'));
    }

    public function discounts(): JsonResponse
    {
        return response()->json($this->records->all('discounts'));
    }

    public function markups(): JsonResponse
    {
        return response()->json($this->records->all('markups'));
    }

    public function taxes(): JsonResponse
    {
        return response()->json($this->records->all('taxes'));
    }

    public function printers(): JsonResponse
    {
        return response()->json($this->records->all('printers'));
    }

    public function stations(): JsonResponse
    {
        return response()->json($this->records->all('kitchenStations'));
    }

    public function halls(): JsonResponse
    {
        return response()->json($this->records->all('halls'));
    }

    public function stoplist(): JsonResponse
    {
        $result = array_map(fn (array $dish) => [
            'dishId' => $dish['id'],
            'name' => $dish['name'],
            'categoryId' => $dish['categoryId'] ?? null,
            'stop' => (bool) ($dish['stop'] ?? false),
            'remaining' => $dish['remaining'] ?? null,
        ], $this->records->all('dishes'));

        return response()->json($result);
    }

    public function updateStoplist(Request $request, int $dishId): JsonResponse
    {
        $this->access->requireRight($request, 'stoplist.edit');

        foreach ($this->records->all('dishes') as $dish) {
            if ($dish['id'] === $dishId) {
                $dish['stop'] = $request->boolean('stop');
                $dish['remaining'] = $request->input('remaining');
                $this->records->replace('dishes', $dish);

                return response()->json($dish);
            }
        }

        return response()->json(['message' => 'Блюдо не найдено'], 404);
    }
}
