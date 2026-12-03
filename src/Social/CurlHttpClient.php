<?php

namespace App\Social;

final class CurlHttpClient implements HttpClient
{
    public function post(string $url, array $fields): array
    {
        return $this->send($url, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields, '', '&'), CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    }

    public function get(string $url, array $headers = []): array
    {
        $lines = ['Accept: application/json'];

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $this->send($url, [CURLOPT_HTTPHEADER => $lines]);
    }

    private function send(string $url, array $options): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('social_error_failed');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException('social_error_failed');
        }

        $json = json_decode((string) $body, true);

        return ['status' => $status, 'json' => is_array($json) ? $json : null];
    }
}
