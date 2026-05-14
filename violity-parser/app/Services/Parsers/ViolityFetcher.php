<?php

namespace App\Services\Parsers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

class ViolityFetcher
{
    private readonly Client $client;
    private readonly string $endpoint;
    private readonly int $maxTimeoutMs;

    public function __construct(
        string $flaresolverrUrl,
        int $timeoutMs = 60000,
    ) {
        $this->endpoint = rtrim($flaresolverrUrl, '/');
        $this->maxTimeoutMs = $timeoutMs;
        $this->client = new Client([
            'timeout' => (int) ceil($timeoutMs / 1000) + 30,
        ]);
    }

    public function get(string $url): string
    {
        try {
            $response = $this->client->post($this->endpoint, [
                'json' => [
                    'cmd' => 'request.get',
                    'url' => $url,
                    'maxTimeout' => $this->maxTimeoutMs,
                ],
                'headers' => ['Content-Type' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException(
                "FlareSolverr request failed: {$e->getMessage()}",
                previous: $e,
            );
        }

        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if (!is_array($data) || ($data['status'] ?? null) !== 'ok') {
            $msg = $data['message'] ?? 'unknown';
            throw new RuntimeException("FlareSolverr returned non-ok: {$msg}");
        }

        $solution = $data['solution'] ?? [];
        $httpStatus = (int) ($solution['status'] ?? 0);
        $html = (string) ($solution['response'] ?? '');

        if ($httpStatus !== 200) {
            throw new RuntimeException("violity returned HTTP {$httpStatus}");
        }

        if (str_contains($html, 'Just a moment')) {
            throw new RuntimeException('Cloudflare challenge not bypassed');
        }

        return $html;
    }
}
