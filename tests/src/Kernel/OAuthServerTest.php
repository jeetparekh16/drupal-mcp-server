<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_gateway\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_gateway\Authentication\ScopedAccount;
use Drupal\mcp_gateway\OAuth\OAuthException;
use Drupal\mcp_gateway\OAuth\OAuthServer;
use Drupal\mcp_gateway\OAuth\ScopeResolver;
use Drupal\mcp_gateway\Server\McpServer;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the OAuth 2.1 authorization server, scopes and scoped accounts.
 */
#[Group('mcp_gateway')]
#[RunTestsInSeparateProcesses]
final class OAuthServerTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'mcp_gateway'];

  private OAuthServer $oauth;
  private ScopeResolver $scopes;
  private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
  private const REDIRECT = 'http://127.0.0.1:33418/callback';
  private const RESOURCE = 'https://example.com/mcp';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('mcp_gateway', ['mcp_gateway_token', 'mcp_gateway_audit', 'mcp_gateway_receipt', 'mcp_gateway_oauth_client', 'mcp_gateway_oauth_code', 'mcp_gateway_oauth_token']);
    $this->installConfig(['mcp_gateway']);
    $this->oauth = $this->container->get(OAuthServer::class);
    $this->scopes = $this->container->get(ScopeResolver::class);
  }

  /**
   * Registers a client and returns its ID.
   */
  private function client(): string {
    return $this->oauth->registerClient(['client_name' => 'Test client', 'redirect_uris' => [self::REDIRECT]])['client_id'];
  }

  /**
   * Runs the code flow and returns the token response.
   */
  private function tokens(string $client_id, array $scopes = ['mcp:read'], int $uid = 7): array {
    $code = $this->oauth->issueCode($client_id, $uid, self::REDIRECT, $scopes, OAuthServer::challengeFor(self::VERIFIER), self::RESOURCE);
    return $this->oauth->exchangeCode($code, $client_id, self::REDIRECT, self::VERIFIER, self::RESOURCE);
  }

  /**
   * Asserts that a callable throws an OAuth error with the given code.
   */
  private function assertOauthError(string $error, callable $callable): void {
    try {
      $callable();
      $this->fail("Expected OAuth error $error");
    }
    catch (OAuthException $e) {
      $this->assertSame($error, $e->error, $e->getMessage());
    }
  }

  /**
   * Tests that registration only accepts safe public clients.
   */
  public function testRegistrationValidation(): void {
    $client = $this->oauth->registerClient(['client_name' => 'Research Assistant', 'redirect_uris' => ['https://assistant.example.com/oauth/callback', 'http://localhost:6274/cb']]);
    $this->assertStringStartsWith('mcpc_', $client['client_id']);
    $this->assertSame('none', $client['token_endpoint_auth_method']);
    $this->assertSame('Research Assistant', $this->oauth->loadClient($client['client_id'])['name']);

    foreach ([[], ['http://evil.example/cb'], ['javascript:alert(1)'], ['https://ok.example/cb#frag'], ['custom-scheme://cb']] as $uris) {
      $this->assertOauthError('invalid_redirect_uri', fn() => $this->oauth->registerClient(['redirect_uris' => $uris]));
    }
    $this->assertOauthError('invalid_client_metadata', fn() => $this->oauth->registerClient(['redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'client_secret_basic']));
    $this->assertOauthError('invalid_client_metadata', fn() => $this->oauth->registerClient(['redirect_uris' => [self::REDIRECT], 'grant_types' => ['password']]));
  }

  /**
   * Tests the code exchange, PKCE and single use.
   */
  public function testCodeExchangeAndPkce(): void {
    $client = $this->client();
    $tokens = $this->tokens($client, ['mcp:read', 'tool:create_draft']);
    $this->assertStringStartsWith(OAuthServer::ACCESS_PREFIX, $tokens['access_token']);
    $this->assertStringStartsWith(OAuthServer::REFRESH_PREFIX, $tokens['refresh_token']);
    $this->assertSame('Bearer', $tokens['token_type']);
    $this->assertSame('mcp:read tool:create_draft', $tokens['scope']);
    $this->assertSame(['uid' => 7, 'scopes' => ['mcp:read', 'tool:create_draft'], 'client_id' => $client], $this->oauth->validateAccessToken($tokens['access_token']));

    $challenge = OAuthServer::challengeFor(self::VERIFIER);
    // RFC 7636 appendix B test vector.
    $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $challenge);

    $code = $this->oauth->issueCode($client, 7, self::REDIRECT, ['mcp:read'], $challenge, self::RESOURCE);
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->exchangeCode($code, $client, self::REDIRECT, str_repeat('a', 43), NULL));
    // A failed attempt still burns the code.
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->exchangeCode($code, $client, self::REDIRECT, self::VERIFIER, NULL));

    $code = $this->oauth->issueCode($client, 7, self::REDIRECT, ['mcp:read'], $challenge, self::RESOURCE);
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->exchangeCode($code, $client, 'http://127.0.0.1:1/other', self::VERIFIER, NULL));
    $code = $this->oauth->issueCode($client, 7, self::REDIRECT, ['mcp:read'], $challenge, self::RESOURCE);
    $this->assertOauthError('invalid_target', fn() => $this->oauth->exchangeCode($code, $client, self::REDIRECT, self::VERIFIER, 'https://other.example/mcp'));
    $code = $this->oauth->issueCode($client, 7, self::REDIRECT, ['mcp:read'], $challenge, self::RESOURCE);
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->exchangeCode($code, 'mcpc_someone_else', self::REDIRECT, self::VERIFIER, NULL));

    $this->assertNull($this->oauth->validateAccessToken('mcpat_' . str_repeat('0', 64)));
    $this->assertNull($this->oauth->validateAccessToken($tokens['refresh_token']), 'A refresh token is not an access token.');
  }

  /**
   * Tests refresh token rotation, scope narrowing and reuse detection.
   */
  public function testRefreshRotationAndReuseDetection(): void {
    $client = $this->client();
    $first = $this->tokens($client, ['mcp:read', 'tool:create_draft']);

    $this->assertOauthError('invalid_scope', fn() => $this->oauth->refresh($first['refresh_token'], $client, 'mcp:write'));
    $second = $this->oauth->refresh($first['refresh_token'], $client, 'mcp:read');
    $this->assertSame('mcp:read', $second['scope']);
    $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
    $this->assertNotNull($this->oauth->validateAccessToken($second['access_token']));

    // Replaying the rotated token revokes everything from this sign in.
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->refresh($first['refresh_token'], $client, NULL));
    $this->assertNull($this->oauth->validateAccessToken($first['access_token']));
    $this->assertNull($this->oauth->validateAccessToken($second['access_token']));
    $this->assertOauthError('invalid_grant', fn() => $this->oauth->refresh($second['refresh_token'], $client, NULL));
  }

  /**
   * Tests listing and revoking a user's connected apps.
   */
  public function testGrantsAndRevocation(): void {
    $client = $this->client();
    $tokens = $this->tokens($client, ['mcp:read']);
    $grants = $this->oauth->grantsForUser(7);
    $this->assertSame([[$client, 'Test client', ['mcp:read']]], array_map(fn($g) => [$g['client_id'], $g['name'], $g['scopes']], $grants));

    $this->assertSame(2, $this->oauth->revokeClientForUser($client, 7));
    $this->assertNull($this->oauth->validateAccessToken($tokens['access_token']));
    $this->assertSame([], $this->oauth->grantsForUser(7));
  }

  /**
   * Tests that scopes resolve to tools and narrow a user's tools.
   */
  public function testScopesNarrowTools(): void {
    $this->assertSame(['mcp:read'], $this->scopes->parse(NULL), 'No scope means least privilege.');
    $this->assertSame(['tool:get_node'], $this->scopes->parse('tool:get_node tool:unknown admin'));
    $this->assertEqualsCanonicalizing(['site_info', 'list_content_types', 'search_content', 'get_node', 'list_changes'], $this->scopes->tools(['mcp:read']));
    $this->assertContains('undo_change', $this->scopes->tools(['mcp:write']));
    $this->assertSame(['create_draft'], $this->scopes->tools(['tool:create_draft']));

    // UID 1 is a superuser; burn it.
    $this->createUser();
    $user = $this->createUser(['use mcp gateway', 'access content', 'use mcp tool search_content', 'use mcp tool create_draft']);
    $server = $this->container->get(McpServer::class);
    $list = fn($account) => array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $account)['result']['tools'], 'name');

    $this->assertEqualsCanonicalizing(['search_content', 'create_draft'], $list($user));
    $read_only = new ScopedAccount($user, $this->scopes->tools(['mcp:read']), ['mcp:read']);
    $this->assertSame(['search_content'], $list($read_only), 'mcp:read hides write tools even though the user has them.');
    $everything = new ScopedAccount($user, $this->scopes->tools(['mcp:write']), ['mcp:write']);
    $this->assertEqualsCanonicalizing(['search_content', 'create_draft'], $list($everything), 'Scopes never add tools the user lacks.');
    $this->assertTrue($read_only->hasPermission('access content'), 'Other permissions pass through.');

    $call = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'create_draft', 'arguments' => ['type' => 'x', 'title' => 'x']]], $read_only);
    $this->assertTrue($call['result']['isError']);
    $this->assertStringContainsString('this connection was not granted the "create_draft" tool', $call['result']['content'][0]['text']);
  }

}
