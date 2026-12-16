<?php

declare(strict_types=1);

namespace App\Support;

use InflateContext;
use RuntimeException;

/**
 * Unpacks a gzip or deflate response body a server sent without being asked,
 * refusing it as soon as the unpacked size passes a cap. Input is fed in small
 * slices, so one step can expand to a few MiB at most (deflate tops out near
 * 1032:1) and a compression bomb never reaches memory or disk whole. A
 * "deflate" body may be zlib-wrapped (as the HTTP spec says) or raw (as some
 * servers send it); the first two bytes tell which.
 */
class BoundedContentDecoder
{
    private const int SLICE_BYTES = 4096;

    /**
     * @throws RuntimeException when the encoding is unsupported, the body is corrupt, or it unpacks past $cap.
     */
    public function decode(string $bytes, string $contentEncoding, int $cap, string $tooLargeMessage): string
    {
        $encoding = $this->encoding($contentEncoding);

        if ($encoding === null) {
            return $bytes;
        }

        $context = $this->inflater($encoding, $bytes);
        $decoded = '';
        $length = strlen($bytes);

        for ($offset = 0; $offset < $length; $offset += self::SLICE_BYTES) {
            $decoded .= $this->inflate($context, substr($bytes, $offset, self::SLICE_BYTES));

            if (strlen($decoded) > $cap) {
                throw new RuntimeException($tooLargeMessage);
            }
        }

        $this->assertComplete($context);

        return $decoded;
    }

    /**
     * Unpack the file at $path in place, writing the result next to it first.
     *
     * @throws RuntimeException when the encoding is unsupported, the body is corrupt, or it unpacks past $cap.
     */
    public function decodeFile(string $path, string $contentEncoding, int $cap, string $tooLargeMessage): void
    {
        $encoding = $this->encoding($contentEncoding);

        if ($encoding === null) {
            return;
        }

        $context = $this->inflater($encoding, (string) @file_get_contents($path, length: 2));

        $target = $path.'.decoded';
        $in = fopen($path, 'rb');
        $out = fopen($target, 'wb');

        try {
            if ($in === false || $out === false) {
                throw new RuntimeException('The downloaded file could not be unpacked.');
            }

            $written = 0;

            while (($slice = fread($in, self::SLICE_BYTES)) !== false && $slice !== '') {
                $chunk = $this->inflate($context, $slice);
                $written += strlen($chunk);

                if ($written > $cap) {
                    throw new RuntimeException($tooLargeMessage);
                }

                fwrite($out, $chunk);
            }

            $this->assertComplete($context);
        } catch (RuntimeException $e) {
            @unlink($target);

            throw $e;
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }

            if (is_resource($out)) {
                fclose($out);
            }
        }

        rename($target, $path);
    }

    /**
     * The zlib encoding for a Content-Encoding header, null when the body is not encoded.
     *
     * @throws RuntimeException
     */
    private function encoding(string $contentEncoding): ?int
    {
        return match (strtolower(trim($contentEncoding))) {
            '', 'identity' => null,
            'gzip', 'x-gzip' => ZLIB_ENCODING_GZIP,
            'deflate' => ZLIB_ENCODING_DEFLATE,
            default => throw new RuntimeException('The response uses an unsupported content encoding.'),
        };
    }

    /**
     * A deflate body without a zlib header (compression method 8, header
     * checksum a multiple of 31) is read as raw deflate.
     *
     * @throws RuntimeException
     */
    private function inflater(int $encoding, string $head): InflateContext
    {
        if ($encoding === ZLIB_ENCODING_DEFLATE && ! $this->hasZlibHeader($head)) {
            $encoding = ZLIB_ENCODING_RAW;
        }

        $context = inflate_init($encoding);

        if ($context === false) {
            throw new RuntimeException('The response body could not be unpacked.');
        }

        return $context;
    }

    private function hasZlibHeader(string $head): bool
    {
        if (strlen($head) < 2) {
            return false;
        }

        $cmf = ord($head[0]);

        return ($cmf & 0x0F) === 8 && (($cmf << 8) | ord($head[1])) % 31 === 0;
    }

    /**
     * @throws RuntimeException
     */
    private function inflate(InflateContext $context, string $slice): string
    {
        $chunk = @inflate_add($context, $slice, ZLIB_SYNC_FLUSH);

        if ($chunk === false) {
            throw new RuntimeException('The response body could not be unpacked.');
        }

        return $chunk;
    }

    /**
     * @throws RuntimeException when the compressed stream was cut short.
     */
    private function assertComplete(InflateContext $context): void
    {
        if (inflate_get_status($context) !== ZLIB_STREAM_END) {
            throw new RuntimeException('The response body could not be unpacked.');
        }
    }
}
