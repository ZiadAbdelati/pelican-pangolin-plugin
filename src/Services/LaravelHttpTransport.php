<?php

namespace ZiadAbdelati\PangolinSync\Services;

use Illuminate\Support\Facades\Http;

class LaravelHttpTransport implements HttpTransportInterface
{
    public function __construct(private readonly int $timeoutSeconds = 15) {}

    public function send(string $method, string $url, array $headers = [], ?array $jsonBody = null): array
    {
        $pending = Http::withHeaders($headers)
            ->timeout($this->timeoutSeconds)
            ->acceptJson();

        $options = [];
        if ($jsonBody !== null) {
            $options['json'] = $jsonBody;
        }

        $response = $pending->send(strtoupper($method), $url, $options);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }
}
