<?php

declare(strict_types=1);

namespace App\Support;

use InflateContext;
use RuntimeException;

/**
 * Unpacks a gzip or deflate response body a server sent without being asked,
 * refusing it as soon as the unpacked size passes a cap. Input is fed in small
 * slices, so one step can expand to a few MiB at most (deflate tops out near
 * 1032:1) and a compression bomb never reaches memory or disk whole.
 */
class BoundedContentDecoder
{
    private const int SLICE_BYTES = 4096;

    /**
     * @throws RuntimeException when the encoding is unsupported, the body is corrupt, or it unpacks past $cap.
     */
    public function decode(string $bytes, string $contentEncoding, int $cap, string $tooLargeMessage): string
    {
        $context = $this->inflater($contentEncoding);

        if ($context === null) {
            return $bytes;
        }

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
        $context = $this->inflater($contentEncoding);

        if ($context === null) {
            return;
        }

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
     * Null when the body is not encoded.
     *
     * @throws RuntimeException
     */
    private function inflater(string $contentEncoding): ?InflateContext
    {
        $encoding = match (strtolower(trim($contentEncoding))) {
            '', 'identity' => null,
            'gzip', 'x-gzip' => ZLIB_ENCODING_GZIP,
            'deflate' => ZLIB_ENCODING_DEFLATE,
            default => throw new RuntimeException('The response uses an unsupported content encoding.'),
        };

        if ($encoding === null) {
            return null;
        }

        $context = inflate_init($encoding);

        if ($context === false) {
            throw new RuntimeException('The response body could not be unpacked.');
        }

        return $context;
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
