<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ConnectedAccount;
use App\Support\ApiCursor;
use App\Support\ConnectedAccountView;
use App\Support\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConnectedAccountsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

        $paginator = ConnectedAccount::query()
            ->orderBy('id', 'desc')
            ->cursorPaginate($validated['per_page'] ?? 25, ['*'], 'cursor', ApiCursor::check($validated['cursor'] ?? null, ['id' => ApiCursor::UUID]))
            ->through(ConnectedAccountView::make(...));

        return response()->json(CursorPage::make($paginator));
    }
}
