<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * The bearer token of a request. PHP as CGI or FastCGI under Apache often
 * does not see the header Authorization in $_SERVER; then the headers of
 * the request itself are the fallback. If neither has it, the web server
 * drops the header and needs a rule in .htaccess (see README).
 */
final class BearerToken
{
    /**
     * The header Authorization as it reached PHP, null if it did not.
     *
     * @param array<mixed>      $server  like $_SERVER
     * @param array<mixed>|null $headers the headers of the request, by default getallheaders()
     */
    public static function header(array $server, ?array $headers = null): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (is_string($server[$key] ?? null) && trim($server[$key]) !== '') {
                return trim($server[$key]);
            }
        }

        $headers ??= function_exists('getallheaders') ? (getallheaders() ?: []) : [];

        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'Authorization') === 0 && is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * The token after "Bearer", an empty string without one.
     */
    public static function token(?string $header): string
    {
        return $header !== null && preg_match('~^Bearer\s+(\S+)$~i', $header, $match) === 1 ? $match[1] : '';
    }
}
