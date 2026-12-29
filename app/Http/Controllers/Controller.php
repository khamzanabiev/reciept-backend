<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

abstract class Controller
{
    /**
     * JSON response that keeps null as null: response()->json(null) sends {}.
     */
    protected function json(mixed $data, int $status = 200): JsonResponse|Response
    {
        if ($data === null) {
            return response('null', $status, ['Content-Type' => 'application/json']);
        }

        return response()->json($data, $status, [], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The JSON body as decoded by the frontend: numbers stay numbers.
     *
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        $data = $request->json()->all();

        return is_array($data) ? $data : [];
    }

    /**
     * An optional numeric query parameter, as int or null.
     */
    protected function queryId(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        return $value === null || $value === '' ? null : (int) $value;
    }
}
