<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Support\McpServerCard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ServerCardController extends Controller
{
    public function card(Request $request): Response
    {
        return $this->respond($request, McpServerCard::card(), 'application/mcp-server-card+json');
    }

    public function catalog(Request $request): Response
    {
        return $this->respond($request, McpServerCard::catalog(), 'application/ai-catalog+json');
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function respond(Request $request, array $document, string $contentType): Response
    {
        $body = (string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $response = response($body, 200, [
            'Content-Type' => $contentType,
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET',
            'Access-Control-Allow-Headers' => 'Content-Type, If-None-Match',
            'Access-Control-Expose-Headers' => 'ETag',
            'Cache-Control' => 'public, max-age=3600',
        ]);
        $response->setEtag(sha1($body));
        $response->isNotModified($request);

        return $response;
    }
}
