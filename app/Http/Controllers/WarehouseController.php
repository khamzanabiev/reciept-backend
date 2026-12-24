<?php

namespace App\Http\Controllers;

use App\Services\AccessService;
use App\Services\ApiRecordStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly ApiRecordStore $records,
    ) {}

    public function index(Request $request, string $resource): JsonResponse
    {
        $this->access->requireRight($request, $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit');

        return response()->json($this->records->all('warehouse_'.$resource));
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.edit');
        $data = $request->all();
        $data['id'] = $data['id'] ?? $this->records->nextId('warehouse_'.$resource);
        $this->records->insert('warehouse_'.$resource, $data);

        return response()->json($data, 201);
    }

    public function update(Request $request, string $resource, int $id): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.edit');
        foreach ($this->records->all('warehouse_'.$resource) as $record) {
            if ($record['id'] === $id) {
                $found = array_merge($record, $request->all());
                $found['id'] = $id;
                $this->records->replace('warehouse_'.$resource, $found);

                return response()->json($found);
            }
        }

        return response()->json(['message' => 'Не найдено'], 404);
    }

    public function recipe(Request $request, ?int $dishId = null): JsonResponse
    {
        $this->access->requireRight($request, $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit');
        if ($request->isMethod('GET')) {
            return response()->json($this->records->all('warehouse_recipes'));
        }

        $data = $request->all();
        $data['dishId'] = $dishId;
        $this->records->replace('warehouse_recipes', $data);

        return response()->json($data);
    }

    public function docs(Request $request, ?int $id = null): JsonResponse
    {
        $this->access->requireRight($request, $request->isMethod('GET') ? 'warehouse.view' : 'warehouse.edit');
        $docs = $this->records->all('warehouse_docs');

        if ($request->isMethod('GET')) {
            if ($id) {
                $doc = collect($docs)->firstWhere('id', $id);

                return $doc
                    ? response()->json($doc)
                    : response()->json(['message' => 'Документ не найден'], 404);
            }

            return response()->json($docs);
        }

        if ($request->isMethod('DELETE')) {
            $this->records->delete('warehouse_docs', (int) $id);

            return response()->json(null);
        }

        $data = $request->all();
        $data['id'] = $id ?? $this->records->nextId('warehouse_docs');
        $data['status'] = $data['status'] ?? 'draft';
        if ($id) {
            $this->records->replace('warehouse_docs', $data);
        } else {
            $this->records->insert('warehouse_docs', $data);
        }

        return response()->json($data);
    }

    public function docAction(Request $request, int $id, string $action): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.edit');
        $doc = collect($this->records->all('warehouse_docs'))->firstWhere('id', $id);
        if (! $doc) {
            return response()->json(['message' => 'Документ не найден'], 404);
        }

        $doc['status'] = $action === 'post' ? 'posted' : 'draft';
        $this->records->replace('warehouse_docs', $doc);

        return response()->json($doc);
    }

    public function stock(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.view');

        return response()->json($this->records->all('warehouse_stock'));
    }

    public function lowStock(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.view');

        return response()->json($this->records->all('warehouse_low_stock'));
    }

    public function movement(Request $request): JsonResponse
    {
        $this->access->requireRight($request, 'warehouse.view');

        return response()->json($this->records->all('warehouse_movement'));
    }
}
