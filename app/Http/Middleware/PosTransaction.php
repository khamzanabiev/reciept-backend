<?php

namespace App\Http\Middleware;

use App\Services\Pos\Pos;
use App\Services\Pos\PosDb;
use App\Services\Pos\PosDelivery;
use App\Services\Pos\PosRefs;
use App\Services\Pos\PosSeed;
use App\Services\Pos\PosStock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs every API request against a fresh view of the POS data.
 *
 * Writes are serialized with a lock and run in a transaction. The changed
 * documents are saved only when the response succeeds; an error response
 * rolls everything back, so a rejected action leaves no partial changes.
 * Printing changes no data and may wait for a printer, so it takes no lock.
 */
class PosTransaction
{
    private const SERVICES = [PosDb::class, Pos::class, PosStock::class, PosDelivery::class, PosRefs::class, PosSeed::class];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::SERVICES as $service) {
            app()->forgetInstance($service);
        }
        if ($request->isMethodSafe() || $request->is('api/printers/*/print', 'api/receipts/print')) {
            app(PosSeed::class)->ensure();

            return $next($request);
        }

        return Cache::lock('pos-write', 30)->block(30, function () use ($request, $next): Response {
            DB::beginTransaction();
            try {
                app(PosSeed::class)->ensure();
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    DB::rollBack();

                    return $response;
                }
                app(PosDb::class)->save();
                DB::commit();

                return $response;
            } catch (\Throwable $error) {
                DB::rollBack();

                throw $error;
            }
        });
    }
}
