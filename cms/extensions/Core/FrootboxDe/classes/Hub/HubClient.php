<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * Talks to frootbox.de over HTTPS: no redirects, 15 seconds, every request
 * signed with the key of the website. With cURL, else over the stream
 * wrapper of PHP (allow_url_fopen), as some hosters leave out cURL.
 */
class HubClient
{
    public const DEFAULT_URL = 'https://hub.frootbox.de';

    public function __construct(
        private readonly \Frootbox\Config\Config $config,
    ) {}

    /**
     * The hub from "Ext.Core.FrootboxDe.hubUrl" in localconfig.php, by
     * default hub.frootbox.de; http only for a hub on this computer.
     */
    public function url(): string
    {
        $url = rtrim((string) ($this->config->get('Ext.Core.FrootboxDe.hubUrl') ?? self::DEFAULT_URL), '/');

        if (preg_match('#^https?://[^/?\#]+$#', $url) !== 1 || (parse_url($url, PHP_URL_SCHEME) !== 'https' && !HubAddress::isLocal($url))) {
            throw HubException::badHubUrl($url);
        }

        return $url;
    }

    /**
     * The public keys of the hub, read over TLS.
     *
     * @return list<string>
     */
    public function keys(string $hubUrl): array
    {
        $data = $this->request('GET', $hubUrl . '/.well-known/frootbox/keys');
        $keys = [];

        foreach (is_array($data['keys'] ?? null) ? $data['keys'] : [] as $entry) {
            $key = is_array($entry) ? ($entry['key'] ?? null) : $entry;

            if (is_string($key) && preg_match(StandardWebhooks::PUBLIC_KEY_PATTERN, $key) === 1) {
                $keys[] = $key;
            }
        }

        if ($keys === []) {
            throw HubException::badAnswer('keys');
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    public function send(string $secretKey, string $hubUrl, string $method, string $path, array $body = []): array
    {
        $json = json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = StandardWebhooks::headers($secretKey, 'msg_' . bin2hex(random_bytes(12)), $json);

        return $this->request($method, $hubUrl . $path, ['Content-Type' => 'application/json'] + $headers, $json);
    }

    /**
     * Any JSON document of the hub, e.g. discovery or keys.
     *
     * @return array<mixed>
     */
    public function json(string $url): array
    {
        return $this->request('GET', $url);
    }

    /**
     * A form posted to the hub, e.g. to the token endpoint.
     *
     * @param array<string, string> $fields
     *
     * @return array<mixed>
     */
    public function form(string $url, array $fields): array
    {
        return $this->request('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Whether PHP can reach the hub at all: cURL, or the stream wrapper for
     * https (allow_url_fopen and openssl).
     */
    public static function canRequest(): bool
    {
        return function_exists('curl_init') || self::canStream();
    }

    /**
     * cURL if PHP has it, else the stream wrapper.
     */
    protected function useCurl(): bool
    {
        return function_exists('curl_init');
    }

    private static function canStream(): bool
    {
        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL) && in_array('https', stream_get_wrappers(), true);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     */
    protected function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $lines = ['Accept: application/json'];

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        [$content, $status, $error] = $this->useCurl()
            ? $this->viaCurl($method, $url, $lines, $body)
            : $this->viaStream($method, $url, $lines, $body);

        if (!is_string($content)) {
            throw HubException::unreachable($url, $error !== '' ? $error : 'keine Antwort');
        }

        $data = $content === '' ? [] : json_decode($content, true);

        if ($status >= 400) {
            $detail = 'ohne Begründung';

            foreach (['detail', 'title', 'error_description', 'error'] as $field) {
                if (is_array($data) && is_string($data[$field] ?? null)) {
                    $detail = $data[$field];
                    break;
                }
            }

            throw HubException::refused($status, $detail);
        }

        if ($status >= 300 || !is_array($data)) {
            throw HubException::badAnswer('JSON');
        }

        return $data;
    }

    /**
     * @param list<string> $lines
     *
     * @return array{0: string|false, 1: int, 2: string}
     */
    private function viaCurl(string $method, string $url, array $lines, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'Frootbox 1 (frootbox.de Connect v1)',
        ]);

        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $content = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        return [is_string($content) ? $content : false, $status, $error];
    }

    /**
     * The same request over the stream wrapper: certificates checked, no
     * redirects, the body of an error answer read as well.
     *
     * @param list<string> $lines
     *
     * @return array{0: string|false, 1: int, 2: string}
     */
    private function viaStream(string $method, string $url, array $lines, ?string $body): array
    {
        if (!self::canStream()) {
            return [false, 0, 'PHP braucht die Erweiterung curl oder allow_url_fopen mit openssl'];
        }

        $lines[] = 'User-Agent: Frootbox 1 (frootbox.de Connect v1)';
        $lines[] = 'Connection: close';

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body ?? '',
                'timeout' => 15,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $error = '';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = preg_replace('/^file_get_contents\([^)]*\): /', '', $message) ?? $message;

            return true;
        });

        try {
            $http_response_header = null;
            $content = file_get_contents($url, false, $context);
            $response = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
        } finally {
            restore_error_handler();
        }

        $status = 0;

        if (is_array($response) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($response[0] ?? ''), $match) === 1) {
            $status = (int) $match[1];
        }

        if ($status === 0) {
            return [false, 0, $error];
        }

        return [is_string($content) ? $content : false, $status, $error];
    }
}
