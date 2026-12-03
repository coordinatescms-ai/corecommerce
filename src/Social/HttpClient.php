<?php

namespace App\Social;

/** The only door to the network of the social login: tests replace it, the real one is CurlHttpClient. */
interface HttpClient
{
    /**
     * @param array<string,string> $fields sent as application/x-www-form-urlencoded
     * @return array{status:int, json:?array}
     */
    public function post(string $url, array $fields): array;

    /**
     * @param array<string,string> $headers
     * @return array{status:int, json:?array}
     */
    public function get(string $url, array $headers = []): array;
}
