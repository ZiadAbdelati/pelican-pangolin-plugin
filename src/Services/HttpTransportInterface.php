<?php

namespace ZiadAbdelati\PangolinSync\Services;

interface HttpTransportInterface
{
    /**
     * Execute an HTTP request and return its status code and raw response body.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $jsonBody
     * @return array{status: int, body: string}
     */
    public function send(string $method, string $url, array $headers = [], ?array $jsonBody = null): array;
}
