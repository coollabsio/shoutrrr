<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Services\Posts\MediaStorageService;
use Illuminate\Http\JsonResponse;

/**
 * The web response shape of the presigned video upload handshake (a post draft,
 * an engagement reply, a DM). The checks themselves live in MediaStorageService.
 */
trait StoresPresignedVideo
{
    private function signVideoUpload(string $workspaceId): JsonResponse
    {
        return response()->json(app(MediaStorageService::class)->uploadTarget($workspaceId));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $logContext  Identifies the owner in rejection logs.
     */
    private function storeUploadedVideo(array $validated, string $workspaceId, array $logContext = []): JsonResponse
    {
        $media = app(MediaStorageService::class)->storeUploadedVideo($validated, $workspaceId, $logContext);

        return response()->json(['media' => $media->toView()], 201);
    }
}
