<?php

namespace App\Http\Middleware;

use App\Support\InventorySettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePurchasesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(InventorySettings::purchasesEnabled(), 403);

        return $next($request);
    }
}
