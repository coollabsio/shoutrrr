<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Analytics\AnalyticsResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class AnalyticsController extends Controller
{
    public function summary(Request $request, AnalyticsResponses $responses): JsonResponse
    {
        return response()->json($responses->summary($request->validate(AnalyticsResponses::rules())));
    }

    public function accounts(Request $request, AnalyticsResponses $responses): JsonResponse
    {
        return response()->json($responses->accounts($request->validate(AnalyticsResponses::rules(account: true))));
    }

    public function posts(Request $request, AnalyticsResponses $responses): JsonResponse
    {
        return response()->json($responses->posts($request->validate(AnalyticsResponses::rules(account: true, paginated: true))));
    }

    public function bestTimes(Request $request, AnalyticsResponses $responses): JsonResponse
    {
        return response()->json($responses->bestTimes(
            (string) Context::get('workspace_id'),
            $request->validate(AnalyticsResponses::rules(account: true)),
        ));
    }
}
