<?php

namespace App\Http\Controllers;

use App\Services\Pos\PosRefs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReferenceController extends Controller
{
    public function __construct(private readonly PosRefs $refs) {}

    public function index(string $kind): JsonResponse|Response
    {
        return $this->json($this->refs->list($kind));
    }

    public function store(Request $request, string $kind): JsonResponse|Response
    {
        return $this->json($this->refs->save($kind, null, $this->body($request)), 201);
    }

    public function update(Request $request, string $kind, int $id): JsonResponse|Response
    {
        return $this->json($this->refs->save($kind, $id, $this->body($request)));
    }

    public function destroy(string $kind, int $id): Response
    {
        $this->refs->delete($kind, $id);

        return response()->noContent();
    }

    public function employees(): JsonResponse|Response
    {
        return $this->json($this->refs->staff());
    }

    public function storeEmployee(Request $request): JsonResponse|Response
    {
        return $this->json($this->refs->createEmployee($this->body($request)), 201);
    }

    public function updateEmployee(Request $request, int $id): JsonResponse|Response
    {
        return $this->json($this->refs->updateEmployee($id, $this->body($request)));
    }

    public function roles(): JsonResponse|Response
    {
        return $this->json($this->refs->roles());
    }

    public function updateRole(Request $request, string $id): JsonResponse|Response
    {
        return $this->json($this->refs->updateRole($id, $this->body($request)['rights'] ?? []));
    }
}
