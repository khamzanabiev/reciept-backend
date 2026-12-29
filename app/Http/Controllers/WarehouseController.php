<?php

namespace App\Http\Controllers;

use App\Services\Pos\PosStock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WarehouseController extends Controller
{
    public function __construct(private readonly PosStock $stock) {}

    public function products(): JsonResponse|Response
    {
        return $this->json($this->stock->products());
    }

    public function storeProduct(Request $request): JsonResponse|Response
    {
        return $this->json($this->stock->createProduct($this->body($request)), 201);
    }

    public function updateProduct(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->stock->updateProduct($id, $this->body($request)));
    }

    public function warehouses(): JsonResponse|Response
    {
        return $this->json($this->stock->warehouses());
    }

    public function suppliers(): JsonResponse|Response
    {
        return $this->json($this->stock->suppliers());
    }

    public function storeSupplier(Request $request): JsonResponse|Response
    {
        return $this->json($this->stock->createSupplier($this->body($request)), 201);
    }

    public function recipes(): JsonResponse|Response
    {
        return $this->json($this->stock->recipes());
    }

    public function saveRecipe(Request $request, int $dishId): JsonResponse|Response
    {
        return $this->json($this->stock->saveRecipe($dishId, $this->body($request)['items'] ?? []));
    }

    public function docs(Request $request): JsonResponse|Response
    {
        return $this->json($this->stock->docs($request->query()));
    }

    public function doc(int $id): JsonResponse|Response
    {
        return $this->json($this->stock->doc($id));
    }

    public function storeDoc(Request $request): JsonResponse|Response
    {
        return $this->json($this->stock->createDoc($this->body($request)), 201);
    }

    public function updateDoc(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->stock->updateDoc($id, $this->body($request)));
    }

    public function destroyDoc(int $id): Response
    {
        $this->stock->deleteDoc($id);

        return response()->noContent();
    }

    public function docAction(int $id, string $action): JsonResponse|Response
    {
        return $this->json($action === 'post' ? $this->stock->post($id) : $this->stock->unpost($id));
    }

    public function stock(Request $request): JsonResponse|Response
    {
        return $this->json($this->stock->stock($this->queryId($request, 'warehouseId')));
    }

    public function lowStock(): JsonResponse|Response
    {
        return $this->json($this->stock->lowStock());
    }

    public function movement(Request $request): JsonResponse|Response
    {
        $query = $request->query();
        $query['productId'] = $this->queryId($request, 'productId');
        $query['warehouseId'] = $this->queryId($request, 'warehouseId');

        return $this->json($this->stock->movement($query));
    }
}
