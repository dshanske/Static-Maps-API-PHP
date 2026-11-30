<?php

/**
 * Who may draw which maps.
 */

namespace StaticMaps;

/**
 * Applies the install's access mode to a request (#28).
 *
 * - `open` (default): anyone may draw free maps; maps whose tiles use a
 *   server-held provider key, maps with `requires_auth`, and URL features
 *   (icon, attribution and tile URLs) need a client key.
 * - `restricted`: every map needs a client key.
 *
 * The key comes in the `key` parameter (`token` is a deprecated alias), or a
 * signed URL proves the request comes from a client (#12).
 */
final class Access
{
    /** @var list<string> Values of `access.mode`. */
    public const MODES = ['open', 'restricted'];

    /** @var list<string> Values of `access.credentials`: plain keys, signed URLs, or both. */
    public const CREDENTIALS = ['key', 'signed', 'either'];

    /**
     * @param Clients $clients     The install's clients.
     * @param bool    $restricted  Whether every map needs a client key.
     * @param string  $credentials Which credentials are accepted: one of CREDENTIALS.
     * @param \Closure(string): mixed|null $logger Where rejected credentials are logged
     *                                             (a message without prefix); null for error_log().
     */
    public function __construct(
        private Clients $clients,
        public readonly bool $restricted,
        public readonly string $credentials = 'either',
        private ?\Closure $logger = null
    ) {
    }

    /**
     * The access rules of an install.
     *
     * @param array<string, mixed> $config Configuration from Config::load().
     *
     * @return self The rules.
     *
     * @throws \RuntimeException If the clients file can't be read.
     */
    public static function fromConfig(array $config): self
    {
        $clients = Clients::fromConfig($config);
        if ($clients->legacy > 0) {
            error_log(
                'Static Maps API: the token file (token_file, ' . $config['token_file'] . ') is deprecated; '
                . 'move its tokens with "php bin/clients.php import"'
            );
        }

        return new self(
            $clients,
            ($config['access']['mode'] ?? 'open') === 'restricted',
            (string) ($config['access']['credentials'] ?? 'either')
        );
    }

    /**
     * The client a request comes from.
     *
     * - A **signed URL** has `key=<client id>` and ends in `&signature=<base64url
     *   HMAC-SHA256 of everything before it>`, made with the client's secret; an
     *   optional signed `expires=<Unix time>` limits how long it works. It must be
     *   a GET request.
     * - Otherwise `key` is the client's **plain key** (`token` is a deprecated alias).
     *
     * A signature that doesn't check out, an expired one, a credential type this
     * install doesn't accept (`access.credentials`), or a plain key of a client
     * with `must_sign` is an error (HTTP 403), so the caller learns why. An
     * unknown plain key simply means "no client".
     *
     * @param Request $request The request.
     *
     * @return array{Client|null, list<string>, string|null} The client (null if none), headers
     *         to send (deprecation notice for `token`), and an error for a 403, or null.
     */
    public function client(Request $request): array
    {
        if ($request->get('signature') !== false) {
            [$client, $error] = $this->signed($request);

            return [$client, [], $error];
        }

        $key = $request->get('key');
        $headers = [];
        if ($key === false && $request->get('token') !== false) {
            $key = $request->get('token');
            $headers = Deprecation::headers();
        }
        $client = $this->clients->find($key);
        if ($client !== null && ($this->credentials === 'signed' || $this->clients->mustSign($client->id))) {
            $this->log("client '{$client->id}' sent its key unsigned, but must sign; answered 403");

            return [null, $headers, 'This key must be used in a signed URL'];
        }
        if ($client === null && is_string($key) && $key !== '') {
            // Not an error for the client (the map is drawn as for anyone), but
            // a mistyped or revoked key otherwise goes unnoticed.
            $this->log('a key that matches no enabled client was sent; the map is drawn without a client');
        }

        return [$client, $headers, null];
    }

    /**
     * Check a signed URL.
     *
     * @param Request $request The request.
     *
     * @return array{Client|null, string|null} The signed client, or null and an error.
     */
    private function signed(Request $request): array
    {
        [$client, $error, $detail] = $this->checkSigned($request);
        if ($error !== null) {
            $id = self::logId($request->get('key'));
            $this->log("rejected a signed URL for client $id: " . ($detail ?? $error) . '; answered 403');
        }

        return [$client, $error];
    }

    /**
     * Check a signed URL, saying for the log what exactly is wrong.
     *
     * @param Request $request The request.
     *
     * @return array{Client|null, string|null, string|null} The signed client (or null), the error
     *         sent to the client (or null), and a more precise reason for the log only (or null to
     *         log the error itself). The response never says whether the client exists.
     */
    private function checkSigned(Request $request): array
    {
        if ($this->credentials === 'key') {
            return [null, 'Signed URLs are not accepted on this server; use the key', null];
        }
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return [null, 'Signed URLs must be GET requests', null];
        }
        // The signature signs everything before it, so it must come last.
        if (!preg_match('/^(.+)[?&]signature=([A-Za-z0-9_-]+)$/', $request->uri, $m)) {
            return [null, 'The signature must be the last parameter of a signed URL', null];
        }

        $id = $request->get('key');
        $secret = $this->clients->secret($id);
        $valid = hash_equals(Clients::sign($m[1], $secret ?? random_bytes(32)), $m[2]);
        if ($secret === null) {
            // The same answer for an unknown client and a wrong signature; only the log tells them apart.
            return [null, 'The signature is not valid', 'no such client, or it is disabled or has no secret'];
        }
        if (!$valid) {
            return [null, 'The signature is not valid', 'the signature does not match the client\'s secret'];
        }

        $expires = $request->get('expires');
        if ($expires !== false) {
            if (!is_string($expires) || !ctype_digit($expires)) {
                return [null, 'expires must be a Unix time', null];
            }
            if ((int) $expires < time()) {
                return [null, 'This signed URL has expired', null];
            }
        }

        return [$this->clients->signedClient((string) $id), null, null];
    }

    /**
     * Log a rejected credential.
     *
     * @param string $message What happened (no secrets, keys or signatures).
     *
     * @return void
     */
    private function log(string $message): void
    {
        ($this->logger ?? 'error_log')('Static Maps API: ' . $message);
    }

    /**
     * A client id from the request, safe to put in a log line.
     *
     * @param mixed $id The `key` parameter of a signed URL.
     *
     * @return string The id in quotes, or `(none)` / `(invalid id)`.
     */
    private static function logId(mixed $id): string
    {
        if (!is_string($id) || $id === '') {
            return '(none)';
        }

        return preg_match('/^[a-z0-9-]{1,64}$/', $id) ? "'$id'" : '(invalid id)';
    }
}
