<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\OAuth;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * A minimal OAuth 2.1 authorization server for MCP clients.
 *
 * Implements what the MCP authorization specification needs:
 * - dynamic client registration (RFC 7591) for public clients,
 * - authorization code grant with mandatory PKCE (S256),
 * - refresh tokens with rotation and reuse detection,
 * - resource indicators (RFC 8707) binding tokens to this server's endpoint.
 *
 * Codes and tokens are random 256-bit values; only SHA-256 hashes are stored.
 */
class OAuthServer {

  public const ACCESS_PREFIX = 'mcpat_';
  public const REFRESH_PREFIX = 'mcprt_';
  public const CODE_TTL = 600;
  public const ACCESS_TTL = 3600;
  public const REFRESH_TTL = 30 * 86400;

  private const CLIENTS = 'mcp_gateway_oauth_client';
  private const CODES = 'mcp_gateway_oauth_code';
  private const TOKENS = 'mcp_gateway_oauth_token';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Registers a public client (RFC 7591) and returns its registration.
   *
   * @param array<string, mixed> $metadata
   *   Client metadata from the registration request.
   *
   * @return array<string, mixed>
   *   The client information response.
   */
  public function registerClient(array $metadata): array {
    $redirect_uris = $metadata['redirect_uris'] ?? NULL;
    if (!is_array($redirect_uris) || $redirect_uris === [] || count($redirect_uris) > 10) {
      throw new OAuthException('invalid_redirect_uri', 'Provide between 1 and 10 redirect_uris.');
    }
    foreach ($redirect_uris as $uri) {
      if (!is_string($uri) || !self::isAllowedRedirect($uri)) {
        throw new OAuthException('invalid_redirect_uri', 'Redirect URIs must use https, or http on a loopback address (localhost, 127.0.0.1, [::1]), and must not contain a fragment.');
      }
    }
    $auth_method = $metadata['token_endpoint_auth_method'] ?? 'none';
    if ($auth_method !== 'none') {
      throw new OAuthException('invalid_client_metadata', 'Only public clients are supported: token_endpoint_auth_method must be "none".');
    }
    foreach ((array) ($metadata['grant_types'] ?? ['authorization_code']) as $grant) {
      if (!in_array($grant, ['authorization_code', 'refresh_token'], TRUE)) {
        throw new OAuthException('invalid_client_metadata', sprintf('Grant type "%s" is not supported.', $grant));
      }
    }

    $name = is_string($metadata['client_name'] ?? NULL) ? trim($metadata['client_name']) : '';
    $client_id = 'mcpc_' . bin2hex(random_bytes(16));
    $now = $this->time->getRequestTime();
    $this->database->insert(self::CLIENTS)
      ->fields([
        'client_id' => $client_id,
        'name' => mb_substr($name !== '' ? $name : 'Unnamed MCP client', 0, 128),
        'redirect_uris' => json_encode(array_values($redirect_uris)),
        'created' => $now,
      ])
      ->execute();

    return [
      'client_id' => $client_id,
      'client_id_issued_at' => $now,
      'client_name' => $name !== '' ? $name : NULL,
      'redirect_uris' => array_values($redirect_uris),
      'token_endpoint_auth_method' => 'none',
      'grant_types' => ['authorization_code', 'refresh_token'],
      'response_types' => ['code'],
    ];
  }

  /**
   * Loads a registered client, or NULL.
   *
   * @return array{client_id: string, name: string, redirect_uris: string[]}|null
   *   The client.
   */
  public function loadClient(string $client_id): ?array {
    $row = $this->database->select(self::CLIENTS, 'c')
      ->fields('c', ['client_id', 'name', 'redirect_uris'])
      ->condition('client_id', $client_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $row['redirect_uris'] = json_decode($row['redirect_uris'], TRUE) ?: [];
    return $row;
  }

  /**
   * Issues a single-use authorization code after the user consents.
   *
   * @param string $client_id
   *   The registered client.
   * @param int $uid
   *   The user who approved.
   * @param string $redirect_uri
   *   The redirect URI from the request, which the token request must repeat.
   * @param string[] $scopes
   *   Scopes the user approved.
   * @param string $code_challenge
   *   The PKCE S256 challenge.
   * @param string $resource
   *   The MCP endpoint the tokens will be bound to.
   */
  public function issueCode(string $client_id, int $uid, string $redirect_uri, array $scopes, string $code_challenge, string $resource): string {
    $code = bin2hex(random_bytes(32));
    $this->database->insert(self::CODES)
      ->fields([
        'code_hash' => self::hash($code),
        'client_id' => $client_id,
        'uid' => $uid,
        'redirect_uri' => $redirect_uri,
        'scope' => implode(' ', $scopes),
        'code_challenge' => $code_challenge,
        'resource' => $resource,
        'expires' => $this->time->getRequestTime() + self::CODE_TTL,
      ])
      ->execute();
    return $code;
  }

  /**
   * Exchanges an authorization code for tokens (RFC 6749 4.1.3 + PKCE).
   *
   * @return array<string, mixed>
   *   The token response.
   */
  public function exchangeCode(string $code, string $client_id, string $redirect_uri, string $code_verifier, ?string $resource): array {
    if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $code_verifier)) {
      throw new OAuthException('invalid_grant', 'code_verifier must be 43 to 128 unreserved characters.');
    }
    $hash = self::hash($code);
    $row = $this->database->select(self::CODES, 'c')
      ->fields('c')
      ->condition('code_hash', $hash)
      ->execute()
      ->fetchAssoc();
    // Single use: delete before checking, so a replayed code never works.
    $this->database->delete(self::CODES)->condition('code_hash', $hash)->execute();

    if (!$row || (int) $row['expires'] < $this->time->getRequestTime()) {
      throw new OAuthException('invalid_grant', 'The authorization code is invalid, expired or already used.');
    }
    if (!hash_equals($row['client_id'], $client_id) || !hash_equals($row['redirect_uri'], $redirect_uri)) {
      throw new OAuthException('invalid_grant', 'client_id or redirect_uri does not match the authorization request.');
    }
    if (!hash_equals($row['code_challenge'], self::challengeFor($code_verifier))) {
      throw new OAuthException('invalid_grant', 'PKCE verification failed.');
    }
    if ($resource !== NULL && $resource !== $row['resource']) {
      throw new OAuthException('invalid_target', 'The resource does not match the authorization request.');
    }

    return $this->issueTokens($client_id, (int) $row['uid'], explode(' ', $row['scope']), $row['resource'], bin2hex(random_bytes(16)));
  }

  /**
   * Exchanges a refresh token for new tokens, rotating the refresh token.
   *
   * Reusing a refresh token that was already rotated revokes the whole
   * token family, since that means the token leaked (OAuth 2.1 4.3.1).
   *
   * @return array<string, mixed>
   *   The token response.
   */
  public function refresh(string $refresh_token, string $client_id, ?string $scope): array {
    $row = $this->database->select(self::TOKENS, 't')
      ->fields('t')
      ->condition('token_hash', self::hash($refresh_token))
      ->condition('type', 'refresh')
      ->execute()
      ->fetchAssoc();
    if (!$row || !hash_equals($row['client_id'], $client_id)) {
      throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
    }
    if ((int) $row['revoked']) {
      $this->revokeFamily($row['family']);
      throw new OAuthException('invalid_grant', 'This refresh token was already used. All tokens from this sign in have been revoked; sign in again.');
    }
    if ((int) $row['expires'] < $this->time->getRequestTime()) {
      throw new OAuthException('invalid_grant', 'The refresh token has expired; sign in again.');
    }

    $granted = explode(' ', $row['scope']);
    $scopes = $granted;
    if ($scope !== NULL && trim($scope) !== '') {
      $scopes = preg_split('/\s+/', trim($scope)) ?: [];
      if (array_diff($scopes, $granted)) {
        throw new OAuthException('invalid_scope', 'A refresh can only keep or narrow the scopes originally granted.');
      }
    }
    $this->database->update(self::TOKENS)->fields(['revoked' => 1])->condition('token_hash', $row['token_hash'])->execute();
    return $this->issueTokens($client_id, (int) $row['uid'], $scopes, $row['resource'], $row['family']);
  }

  /**
   * Validates an access token.
   *
   * @return array{uid: int, scopes: string[], client_id: string}|null
   *   The grant, or NULL when the token is invalid, expired or revoked.
   */
  public function validateAccessToken(string $token): ?array {
    if (!str_starts_with($token, self::ACCESS_PREFIX)) {
      return NULL;
    }
    $row = $this->database->select(self::TOKENS, 't')
      ->fields('t', ['uid', 'scope', 'client_id', 'expires', 'revoked', 'family'])
      ->condition('token_hash', self::hash($token))
      ->condition('type', 'access')
      ->execute()
      ->fetchAssoc();
    if (!$row || (int) $row['revoked'] || (int) $row['expires'] < $this->time->getRequestTime()) {
      return NULL;
    }
    $this->database->update(self::CLIENTS)->fields(['last_used' => $this->time->getRequestTime()])->condition('client_id', $row['client_id'])->execute();
    return ['uid' => (int) $row['uid'], 'scopes' => explode(' ', $row['scope']), 'client_id' => $row['client_id']];
  }

  /**
   * Apps a user has authorized, with their scopes, for the account page.
   *
   * @return list<array<string, mixed>>
   *   One entry per client.
   */
  public function grantsForUser(int $uid): array {
    $query = $this->database->select(self::TOKENS, 't');
    $query->join(self::CLIENTS, 'c', 'c.client_id = t.client_id');
    $query->fields('c', ['client_id', 'name', 'last_used'])
      ->fields('t', ['scope'])
      ->condition('t.uid', $uid)
      ->condition('t.type', 'refresh')
      ->condition('t.revoked', 0)
      ->condition('t.expires', $this->time->getRequestTime(), '>=')
      ->orderBy('t.created', 'DESC');
    $grants = [];
    foreach ($query->execute()->fetchAll() as $row) {
      $grants[$row->client_id] ??= [
        'client_id' => $row->client_id,
        'name' => $row->name,
        'scopes' => explode(' ', $row->scope),
        'last_used' => (int) $row->last_used,
      ];
    }
    return array_values($grants);
  }

  /**
   * Revokes every token a user granted to one client.
   */
  public function revokeClientForUser(string $client_id, int $uid): int {
    return (int) $this->database->update(self::TOKENS)
      ->fields(['revoked' => 1])
      ->condition('client_id', $client_id)
      ->condition('uid', $uid)
      ->condition('revoked', 0)
      ->execute();
  }

  /**
   * Revokes all OAuth tokens of a user (for example when the user is deleted).
   */
  public function revokeAllForUser(int $uid): void {
    $this->database->update(self::TOKENS)->fields(['revoked' => 1])->condition('uid', $uid)->execute();
    $this->database->delete(self::CODES)->condition('uid', $uid)->execute();
  }

  /**
   * Deletes expired codes and tokens.
   */
  public function purgeExpired(): void {
    $now = $this->time->getRequestTime();
    $this->database->delete(self::CODES)->condition('expires', $now, '<')->execute();
    $this->database->delete(self::TOKENS)->condition('expires', $now, '<')->execute();
  }

  /**
   * Whether a redirect URI is acceptable for a public client.
   */
  public static function isAllowedRedirect(string $uri): bool {
    $parts = parse_url($uri);
    if ($parts === FALSE || empty($parts['scheme']) || empty($parts['host']) || isset($parts['fragment'])) {
      return FALSE;
    }
    $host = strtolower(trim($parts['host'], '[]'));
    return match (strtolower($parts['scheme'])) {
      'https' => TRUE,
      'http' => in_array($host, ['localhost', '127.0.0.1', '::1'], TRUE),
      default => FALSE,
    };
  }

  /**
   * The S256 code challenge for a verifier (RFC 7636).
   */
  public static function challengeFor(string $verifier): string {
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=');
  }

  /**
   * Issues an access token and a refresh token in one family.
   *
   * @return array<string, mixed>
   *   The token response (RFC 6749 5.1).
   */
  private function issueTokens(string $client_id, int $uid, array $scopes, string $resource, string $family): array {
    $now = $this->time->getRequestTime();
    $access = self::ACCESS_PREFIX . bin2hex(random_bytes(32));
    $refresh = self::REFRESH_PREFIX . bin2hex(random_bytes(32));
    foreach ([['access', $access, self::ACCESS_TTL], ['refresh', $refresh, self::REFRESH_TTL]] as [$type, $value, $ttl]) {
      $this->database->insert(self::TOKENS)
        ->fields([
          'token_hash' => self::hash($value),
          'type' => $type,
          'client_id' => $client_id,
          'uid' => $uid,
          'scope' => implode(' ', $scopes),
          'resource' => $resource,
          'family' => $family,
          'created' => $now,
          'expires' => $now + $ttl,
          'revoked' => 0,
        ])
        ->execute();
    }
    return [
      'access_token' => $access,
      'token_type' => 'Bearer',
      'expires_in' => self::ACCESS_TTL,
      'refresh_token' => $refresh,
      'scope' => implode(' ', $scopes),
    ];
  }

  /**
   * Revokes every token issued from one authorization.
   */
  private function revokeFamily(string $family): void {
    $this->database->update(self::TOKENS)->fields(['revoked' => 1])->condition('family', $family)->execute();
  }

  /**
   * Hashes a code or token for storage.
   */
  private static function hash(string $value): string {
    return hash('sha256', $value);
  }

}
