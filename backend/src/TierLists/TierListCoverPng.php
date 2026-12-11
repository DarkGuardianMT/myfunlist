<?php

declare(strict_types=1);

namespace MyFunList\TierLists;

use MyFunList\Http\ApiException;

final class TierListCoverPng
{
    public const MAX_BYTES = 1048576;
    private const WIDTH = 960;
    private const HEIGHT = 540;
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    public static function read(): string
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BYTES) {
            throw new ApiException(413, 'request_too_large', 'The cover exceeds 1 MiB.');
        }
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'image/png') {
            throw new ApiException(415, 'unsupported_image', 'Send a PNG cover.');
        }
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BYTES + 1);
        return self::validate($body === false ? '' : $body);
    }

    public static function validate(string $png): string
    {
        $size = strlen($png);
        if ($size > self::MAX_BYTES) {
            throw new ApiException(413, 'request_too_large', 'The cover exceeds 1 MiB.');
        }
        if (!str_starts_with($png, self::SIGNATURE)) {
            throw self::invalid();
        }

        $header = null;
        $compressed = '';
        $hasData = false;
        $dataEnded = false;
        $offset = 8;
        for ($count = 0; $count < 256 && $offset + 12 <= $size; $count++) {
            $length = unpack('N', $png, $offset)[1];
            $type = substr($png, $offset + 4, 4);
            if ($length > $size - $offset - 12 || preg_match('/^[A-Za-z]{2}[A-Z][A-Za-z]$/D', $type) !== 1) {
                throw self::invalid();
            }
            $data = substr($png, $offset + 8, $length);
            if (hash('crc32b', $type . $data, true) !== substr($png, $offset + 8 + $length, 4)) {
                throw self::invalid();
            }
            $offset += 12 + $length;
            if ($count === 0 && $type === 'IHDR' && $length === 13) {
                $header = $data;
            } elseif ($header !== null && $type === 'IDAT' && !$dataEnded) {
                $hasData = true;
                $compressed .= $data;
            } elseif ($header !== null && $type === 'IEND' && $length === 0 && $offset === $size) {
                self::validatePixels($header, $compressed);
                // Bewaar alleen gevalideerde beeldgegevens. Metadata en profielen worden verwijderd.
                return self::SIGNATURE . self::chunk('IHDR', $header) . self::chunk('IDAT', $compressed) . self::chunk('IEND', '');
            } elseif ($header !== null && ctype_lower($type[0]) && !in_array($type, ['acTL', 'fcTL', 'fdAT', 'tRNS'], true)) {
                $dataEnded = $hasData;
            } else {
                throw self::invalid();
            }
        }
        throw self::invalid();
    }

    private static function validatePixels(string $header, string $compressed): void
    {
        $dimensions = pack('NN', self::WIDTH, self::HEIGHT);
        $format = substr($header, 8);
        $channels = match ($format) {
            "\x08\x02\0\0\0" => 3,
            "\x08\x06\0\0\0" => 4,
            default => 0,
        };
        if (!str_starts_with($header, $dimensions) || $channels === 0 || $compressed === '') {
            throw self::invalid();
        }
        $stride = self::WIDTH * $channels + 1;
        $limit = $stride * self::HEIGHT;
        // Controleer de bovengrens vóór het decoderen waarmee we de volledige zlib-stream verifiëren.
        $pixels = @gzuncompress($compressed, $limit);
        if ($pixels === false || strlen($pixels) !== $limit) {
            throw self::invalid();
        }
        $inflater = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($inflater === false || @inflate_add($inflater, $compressed, ZLIB_FINISH) === false
            || inflate_get_status($inflater) !== ZLIB_STREAM_END || inflate_get_read_len($inflater) !== strlen($compressed)) {
            throw self::invalid();
        }
        for ($offset = 0; $offset < $limit; $offset += $stride) {
            if (ord($pixels[$offset]) > 4) {
                throw self::invalid();
            }
        }
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
    }

    private static function invalid(): ApiException
    {
        return new ApiException(422, 'invalid_cover', 'Send a valid 960 × 540 static RGB or RGBA PNG.');
    }
}
