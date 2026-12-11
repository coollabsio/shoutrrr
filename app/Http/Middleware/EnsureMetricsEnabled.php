<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\InstanceSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMetricsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app(InstanceSettings::class)->metricsEnabled(), 404, 'Analytics are disabled on this instance.');

        return $next($request);
    }
}
