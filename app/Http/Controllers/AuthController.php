<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly AccessService $access) {}

    public function pin(Request $request): JsonResponse
    {
        $user = User::where('pin', (string) $request->input('pin'))
            ->where('active', true)
            ->first();

        if (! $user) {
            return response()->json(['message' => 'Неверный PIN'], 401);
        }

        return response()->json([
            'token' => $user->createToken('r-checker')->plainTextToken,
            'employee' => $this->access->employee($user),
        ]);
    }
}
