<?php

declare(strict_types=1);

namespace App\Api;

use App\AppErrors;
use App\Database;

/**
 * Centralized request handling for JSON endpoints: bounded body reading, JSON/form decoding, and the legacy
 * {ok, ...} success/error envelope with a request id in meta (added alongside the legacy fields, so existing
 * consumers keep working byte-for-byte apart from the extra meta key).
 *
 * This does NOT force JSON onto non-JSON responses: HTML, XML, feeds, downloads and binary endpoints keep their
 * own output (see docs/engineering/API_INVENTORY.md). Only the JSON emitters use this.
 */
final class Json
{
    /** Hard cap for JSON/form request bodies read by endpoints through here (1 MiB). Uploads use $_FILES instead. */
    public const MAX_BODY = 1048576;

    /**
     * Read the raw request body, refusing it (413) before it is decoded when it exceeds $max bytes.
     * Returns '' for an empty body or when the limit is exceeded (after emitting the error via $tooLarge).
     * The length is checked against Content-Length first, then against what was actually read.
     */
    public static function rawBody(int $max = self::MAX_BODY): string
    {
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > $max) {
            return "\x00TOO_LARGE";
        }
        $raw = (string) @file_get_contents('php://input', false, null, 0, $max + 1);
        return strlen($raw) > $max ? "\x00TOO_LARGE" : $raw;
    }

    public static function tooLarge(string $raw): bool
    {
        return $raw === "\x00TOO_LARGE";
    }

    /**
     * Decoded input for a POST: JSON body when the content type says so (or the body is a JSON object/array),
     * otherwise the parsed form fields. Invalid JSON under an application/json content type is a 400 handled by
     * the caller ($onBadJson), never silently treated as empty input.
     *
     * @return array<string,mixed>
     */
    public static function input(string $raw, ?callable $onBadJson = null): array
    {
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($type === 'application/json' && trim($raw) !== '') {
            $j = json_decode($raw, true);
            if (!is_array($j)) {
                if ($onBadJson !== null) {
                    $onBadJson();
                }
                return [];
            }
            return $j;
        }
        if ($type === 'application/x-www-form-urlencoded' || $type === 'multipart/form-data' || $type === '') {
            return $_POST;
        }
        // any other content type with a JSON-looking body: accept it, else form fields
        $j = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($j) ? $j : $_POST;
    }

    /** Legacy envelope: {ok:true, ...$data, meta:{request_id}} with the given status. Exits. */
    public static function ok(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        $data['meta'] = ($data['meta'] ?? []) + ['request_id' => AppErrors::requestId()];
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** Legacy error envelope: {ok:false, error|message, meta:{request_id}}. Exits. */
    public static function fail(string $message, int $code = 400, string $key = 'error', ?string $errorCode = null): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        // 'error' stays a plain string on the legacy endpoints that already return it that way; endpoints that
        // used ['code'=>…,'message'=>…] keep that shape when $errorCode is given.
        $body = ['ok' => false, $key => $errorCode !== null ? ['code' => $errorCode, 'message' => $message] : $message,
                 'meta' => ['request_id' => AppErrors::requestId()]];
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** ApiError exception → the standard public-API error envelope. Used by the v1 API error path. */
    public static function apiError(int $status, string $code, string $message): never
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        $body = (string) json_encode(
            ['ok' => false, 'error' => ['code' => $code, 'message' => $message], 'meta' => ['request_id' => AppErrors::requestId()]],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        header('Content-Length: ' . strlen($body));
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo $body;
        }
        exit;
    }

    /**
     * Log a transient database failure once per request for a JSON endpoint and answer 503 with Retry-After.
     * Returns false when $e is not transient (the caller then handles it as a 500). Never retries a write.
     */
    public static function transientOrNull(\Throwable $e, string $route): bool
    {
        if (!Database::isTransient($e)) {
            return false;
        }
        AppErrors::event('api', 'warning', 'API transient database failure: ' . $e->getMessage(), ['route' => $route], 503);
        header('Retry-After: 30');
        self::apiError(503, 'service_unavailable', 'Service temporarily unavailable. Please try again shortly.');
        return true; // unreachable (apiError exits), kept for the return type
    }
}
