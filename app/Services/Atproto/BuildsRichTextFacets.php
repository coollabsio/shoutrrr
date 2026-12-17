<?php

declare(strict_types=1);

namespace App\Services\Atproto;

use App\Support\ConnectionFailure;
use App\Support\Links;
use Illuminate\Http\Client\ConnectionException;

/** Needs `$this->http` and `self::DEFAULT_PDS`. */
trait BuildsRichTextFacets
{
    /**
     * @return list<array<string, mixed>>
     */
    private function richTextFacets(string $text): array
    {
        $facets = $this->linkFacets($text);

        if (preg_match_all('/(?<![A-Za-z0-9._-])@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z][A-Za-z0-9.-]*)(?![A-Za-z0-9._-])/', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $facets;
        }

        foreach ($matches[0] as $index => [$mention, $offset]) {
            $byteStart = $offset;
            $byteEnd = $offset + strlen($mention);

            if ($this->overlapsFacet($facets, $byteStart, $byteEnd)) {
                continue;
            }

            $did = $this->resolveHandle((string) $matches[1][$index][0]);
            if ($did === null) {
                continue;
            }

            $facets[] = [
                'index' => ['byteStart' => $byteStart, 'byteEnd' => $byteEnd],
                'features' => [['$type' => 'app.bsky.richtext.facet#mention', 'did' => $did]],
            ];
        }

        usort($facets, static fn (array $left, array $right): int => $left['index']['byteStart'] <=> $right['index']['byteStart']);

        return $facets;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linkFacets(string $text): array
    {
        $facets = [];

        if (preg_match_all(Links::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $facets;
        }

        foreach ($matches[1] as [$url, $offset]) {
            $url = rtrim($url, '.,!?;:');

            $facets[] = [
                'index' => ['byteStart' => $offset, 'byteEnd' => $offset + strlen($url)],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => preg_match('#^https?://#i', $url) === 1 ? $url : 'https://'.$url]],
            ];
        }

        return $facets;
    }

    /**
     * @param  list<array<string, mixed>>  $facets
     */
    private function overlapsFacet(array $facets, int $byteStart, int $byteEnd): bool
    {
        foreach ($facets as $facet) {
            $index = (array) ($facet['index'] ?? []);
            $facetStart = (int) ($index['byteStart'] ?? 0);
            $facetEnd = (int) ($index['byteEnd'] ?? 0);

            if ($byteStart < $facetEnd && $byteEnd > $facetStart) {
                return true;
            }
        }

        return false;
    }

    private function resolveHandle(string $handle): ?string
    {
        try {
            $response = $this->http
                ->acceptJson()
                ->get(self::DEFAULT_PDS.'/xrpc/com.atproto.identity.resolveHandle', ['handle' => $handle]);
        } catch (ConnectionException $e) {
            // The text still sends, with this mention left unlinked.
            ConnectionFailure::report($e);

            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $did = (string) $response->json('did', '');

        return $did !== '' ? $did : null;
    }
}
