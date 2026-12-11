<?php

namespace App\Support;

/**
 * When PHP itself dies mid-request (out of memory, out of time), Laravel never gets to send its response, so the CORS
 * header is missing too. The browser then reports a CORS error and the app can only say "Could not reach the server",
 * which hides the real problem. This adds the header and a short JSON message on the way out so the app shows what
 * actually happened.
 */
class FatalErrorCors
{
    private const FATAL = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

    public static function register(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        // Keep a little memory aside so the handler can still run after an out-of-memory error.
        $reserve = str_repeat(' ', 64 * 1024);
        register_shutdown_function(function () use (&$reserve) {
            $reserve = null;
            $out = self::response(error_get_last(), $_SERVER['HTTP_ORIGIN'] ?? null, headers_sent());
            if ($out === null) {
                return;
            }
            http_response_code($out['status']);
            foreach ($out['headers'] as $k => $v) {
                header("$k: $v");
            }
            echo $out['body'];
        });
    }

    /**
     * What to send for a request that died, or null to leave it alone.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public static function response(?array $error, ?string $origin, bool $headersSent): ?array
    {
        if ($headersSent || ! $error || ! in_array($error['type'] ?? 0, self::FATAL, true) || ! $origin || ! self::allowed($origin)) {
            return null;
        }
        $msg = (string) ($error['message'] ?? '');
        $why = str_contains($msg, 'Allowed memory size') ? 'it ran out of memory'
            : (str_contains($msg, 'Maximum execution time') ? 'it took too long' : 'of an error on the server');

        return [
            'status' => 500,
            'headers' => ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin', 'Content-Type' => 'application/json'],
            'body' => (string) json_encode(['message' => "The server stopped before finishing because {$why}. Please try again; if it keeps happening, send this message to support."]),
        ];
    }

    private static function allowed(string $origin): bool
    {
        try {
            $cors = config('cors');
        } catch (\Throwable) {
            return false;
        }
        if (in_array('*', $cors['allowed_origins'] ?? [], true) || in_array($origin, $cors['allowed_origins'] ?? [], true)) {
            return true;
        }
        foreach ($cors['allowed_origins_patterns'] ?? [] as $p) {
            if (@preg_match($p, $origin)) {
                return true;
            }
        }

        return false;
    }
}
