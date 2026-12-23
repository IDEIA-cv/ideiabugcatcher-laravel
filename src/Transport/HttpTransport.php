<?php

namespace IdeiaCv\BugCatcher\Transport;

/**
 * POSTs batches to {endpoint}/api/v1/events with the project key. Uses cURL when available
 * (hard timeout), PHP streams otherwise. Errors are swallowed: reporting must never break the
 * application that is reporting.
 */
class HttpTransport implements Transport
{
    public ?string $lastError = null;

    public function __construct(
        private string $endpoint,
        private string $apiKey,
        private float $timeout = 3.0,
        private string $userAgent = 'ideiabugcatcher-laravel',
    ) {
    }

    public function url(): string
    {
        return rtrim($this->endpoint, '/').'/api/v1/events';
    }

    public function send(array $events): int
    {
        $this->lastError = null;

        try {
            $body = json_encode(['events' => $events], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($body === false) {
                $this->lastError = 'json_encode: '.json_last_error_msg();

                return 0;
            }

            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-IdeiaBug-Key: '.$this->apiKey,
                'User-Agent: '.$this->userAgent,
            ];

            if (function_exists('gzencode')) {
                $gzipped = gzencode($body, 6);
                if ($gzipped !== false) {
                    $body = $gzipped;
                    $headers[] = 'Content-Encoding: gzip';
                }
            }

            return $this->request($this->url(), $body, $headers)[0];
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();

            return 0;
        }
    }

    /**
     * POSTs JSON to another path of the server, without the project key. Never throws.
     *
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>} HTTP status (0 = unreachable) and decoded body
     */
    public function post(string $path, array $payload): array
    {
        $this->lastError = null;

        try {
            [$status, $response] = $this->request(
                rtrim($this->endpoint, '/').$path,
                (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: '.$this->userAgent]
            );
            $decoded = json_decode($response, true);

            return [$status, is_array($decoded) ? $decoded : []];
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();

            return [0, []];
        }
    }

    /** @return array{0: int, 1: string} HTTP status (0 = unreachable) and body */
    private function request(string $url, string $body, array $headers): array
    {
        return function_exists('curl_init') ? $this->viaCurl($url, $body, $headers) : $this->viaStream($url, $body, $headers);
    }

    /** @return array{0: int, 1: string} */
    private function viaCurl(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) min(2000, $this->timeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_NOSIGNAL => true,
        ]);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($response === false) {
            $this->lastError = curl_error($ch);
        } elseif ($status >= 300) {
            $this->lastError = 'HTTP '.$status.': '.mb_substr((string) $response, 0, 300);
        }
        curl_close($ch);

        return [$status, (string) $response];
    }

    /** @return array{0: int, 1: string} */
    private function viaStream(string $url, string $body, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            // Like cURL here: a redirect comes back as its 3xx status (a followed POST may turn into a GET).
            'follow_location' => 0,
        ]]);

        $response = @file_get_contents($url, false, $context);
        $statusLine = $http_response_header[0] ?? '';
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $m) ? (int) $m[1] : 0;

        if ($response === false || $status === 0) {
            $this->lastError = error_get_last()['message'] ?? 'Sem resposta do servidor.';
        } elseif ($status >= 300) {
            $this->lastError = 'HTTP '.$status.': '.mb_substr((string) $response, 0, 300);
        }

        return [$status, (string) $response];
    }
}
