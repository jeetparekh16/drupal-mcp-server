<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_gateway\Functional;

use Drupal\mcp_gateway\OAuth\OAuthServer;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the OAuth 2.1 sign in flow end to end, as an MCP client would.
 */
#[Group('mcp_gateway')]
#[RunTestsInSeparateProcesses]
final class OAuthFlowTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'mcp_gateway'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

  /**
   * Sends an HTTP request without following redirects.
   */
  private function request(string $method, string $path, array $options = []): ResponseInterface {
    $url = str_starts_with($path, 'http') ? $path : $this->baseUrl . $path;
    return $this->getHttpClient()->request($method, $url, $options + ['http_errors' => FALSE, 'allow_redirects' => FALSE]);
  }

  /**
   * Decodes a JSON response.
   */
  private static function json(ResponseInterface $response): array {
    return json_decode((string) $response->getBody(), TRUE);
  }

  /**
   * Calls the MCP endpoint with a bearer token.
   */
  private function mcp(string $token, string $method, array $params = []): ResponseInterface {
    return $this->request('POST', '/mcp', [
      'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
      'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]),
    ]);
  }

  /**
   * Tests discovery, registration, consent, tokens, scoped access and refresh.
   */
  public function testFullFlow(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $user = $this->drupalCreateUser([
      'use mcp gateway', 'access content', 'create article content',
      'use mcp tool search_content', 'use mcp tool get_node', 'use mcp tool create_draft',
    ]);

    // 1. Unauthenticated MCP request points to the resource metadata.
    $challenge = $this->request('POST', '/mcp', ['body' => '{}'])->getHeaderLine('WWW-Authenticate');
    $this->assertMatchesRegularExpression('#resource_metadata="([^"]+)"#', $challenge);
    preg_match('#resource_metadata="([^"]+)"#', $challenge, $m);

    // 2. Discovery documents.
    $resource = self::json($this->request('GET', $m[1]));
    $this->assertSame($this->baseUrl . '/mcp', $resource['resource']);
    $issuer = $resource['authorization_servers'][0];
    $as = self::json($this->request('GET', $issuer . '/.well-known/oauth-authorization-server'));
    $this->assertSame($issuer, $as['issuer']);
    $this->assertSame(['S256'], $as['code_challenge_methods_supported']);
    $this->assertContains('tool:create_draft', $as['scopes_supported']);

    // 3. Dynamic client registration.
    $redirect = $this->baseUrl . '/oauth-test-callback';
    $registration = $this->request('POST', parse_url($as['registration_endpoint'], PHP_URL_PATH), [
      'headers' => ['Content-Type' => 'application/json'],
      'body' => json_encode(['client_name' => 'Test Assistant', 'redirect_uris' => [$redirect]]),
    ]);
    $this->assertSame(201, $registration->getStatusCode());
    $client_id = self::json($registration)['client_id'];

    // 4. Authorization request: anonymous users are sent to log in first.
    $query = [
      'response_type' => 'code',
      'client_id' => $client_id,
      'redirect_uri' => $redirect,
      'scope' => 'mcp:read',
      'state' => 'xyz123',
      'code_challenge' => OAuthServer::challengeFor(self::VERIFIER),
      'code_challenge_method' => 'S256',
      'resource' => $this->baseUrl . '/mcp',
    ];
    $anonymous = $this->request('GET', '/oauth/authorize?' . http_build_query($query));
    $this->assertSame(302, $anonymous->getStatusCode());
    $this->assertStringContainsString('/user/login?destination=', $anonymous->getHeaderLine('Location'));

    // 5. The logged-in user sees the consent screen and approves.
    $this->drupalLogin($user);
    $this->drupalGet('oauth/authorize', ['query' => $query]);
    $this->assertSession()->pageTextContains('Allow Test Assistant to use');
    $this->assertSession()->pageTextContains('Search and read content you can see');
    $this->assertSession()->pageTextMatches('/Tools it will be able to use: (search_content, get_node|get_node, search_content)\./');
    $this->submitForm([], 'Allow');
    $callback = parse_url($this->getSession()->getCurrentUrl());
    parse_str($callback['query'], $params);
    $this->assertSame('/oauth-test-callback', substr($callback['path'], -strlen('/oauth-test-callback')));
    $this->assertSame('xyz123', $params['state']);
    $this->assertSame($issuer, $params['iss']);

    // 6. Token exchange with the PKCE verifier.
    $token_response = $this->request('POST', '/oauth/token', ['form_params' => [
      'grant_type' => 'authorization_code',
      'code' => $params['code'],
      'redirect_uri' => $redirect,
      'client_id' => $client_id,
      'code_verifier' => self::VERIFIER,
      'resource' => $this->baseUrl . '/mcp',
    ]]);
    $this->assertSame(200, $token_response->getStatusCode(), (string) $token_response->getBody());
    $tokens = self::json($token_response);
    $this->assertSame('mcp:read', $tokens['scope']);

    // The code cannot be replayed.
    $replay = $this->request('POST', '/oauth/token', ['form_params' => [
      'grant_type' => 'authorization_code', 'code' => $params['code'], 'redirect_uri' => $redirect,
      'client_id' => $client_id, 'code_verifier' => self::VERIFIER,
    ]]);
    $this->assertSame('invalid_grant', self::json($replay)['error']);

    // 7. The token works on /mcp, limited to read tools by its scope.
    $tools = array_column(self::json($this->mcp($tokens['access_token'], 'tools/list'))['result']['tools'], 'name');
    $this->assertEqualsCanonicalizing(['search_content', 'get_node'], $tools);
    $denied = self::json($this->mcp($tokens['access_token'], 'tools/call', ['name' => 'create_draft', 'arguments' => ['type' => 'article', 'title' => 'x']]));
    $this->assertTrue($denied['result']['isError']);

    // 8. Refresh rotates the refresh token.
    $refreshed = self::json($this->request('POST', '/oauth/token', ['form_params' => [
      'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client_id,
    ]]));
    $this->assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
    $this->assertSame(200, $this->mcp($refreshed['access_token'], 'ping')->getStatusCode());

    // 9. The user sees the app and can disconnect it.
    $this->drupalGet('user/' . $user->id() . '/mcp-tokens');
    $this->assertSession()->pageTextContains('Connected apps (OAuth)');
    $this->assertSession()->pageTextContains('Test Assistant');
    $this->getSession()->getPage()->find('css', 'input[name^="connected["]')->check();
    $this->submitForm([], 'Disconnect selected apps');
    $this->assertSession()->pageTextContains('Disconnected 1 app.');
    $this->assertSame(401, $this->mcp($refreshed['access_token'], 'ping')->getStatusCode());
  }

  /**
   * Tests that bad requests never redirect to unregistered addresses.
   */
  public function testAuthorizationRequestValidation(): void {
    $user = $this->drupalCreateUser(['use mcp gateway']);
    $this->drupalLogin($user);
    $redirect = $this->baseUrl . '/oauth-test-callback';
    $client_id = self::json($this->request('POST', '/oauth/register', [
      'headers' => ['Content-Type' => 'application/json'],
      'body' => json_encode(['redirect_uris' => [$redirect]]),
    ]))['client_id'];
    $base = ['response_type' => 'code', 'client_id' => $client_id, 'redirect_uri' => $redirect, 'state' => 's1', 'code_challenge' => OAuthServer::challengeFor(self::VERIFIER), 'code_challenge_method' => 'S256'];

    // Unknown client or unregistered redirect: an error page, not a redirect.
    $this->drupalGet('oauth/authorize', ['query' => ['client_id' => 'mcpc_nope'] + $base]);
    $this->assertSession()->pageTextContains('This app is not registered with the site.');
    $this->drupalGet('oauth/authorize', ['query' => ['redirect_uri' => 'https://evil.example/steal'] + $base]);
    $this->assertSession()->pageTextContains('redirect address it did not register');
    $this->assertSame(parse_url($this->baseUrl, PHP_URL_HOST), parse_url($this->getSession()->getCurrentUrl(), PHP_URL_HOST));

    // Missing PKCE: redirected back with an error, as RFC 6749 requires.
    $this->drupalGet('oauth/authorize', ['query' => ['code_challenge_method' => 'plain'] + $base]);
    $this->assertStringContainsString('error=invalid_request', $this->getSession()->getCurrentUrl());

    // Denying sends access_denied back to the client.
    $this->drupalGet('oauth/authorize', ['query' => $base]);
    $this->submitForm([], 'Deny');
    $this->assertStringContainsString('error=access_denied', $this->getSession()->getCurrentUrl());
    $this->assertStringContainsString('state=s1', $this->getSession()->getCurrentUrl());

    // With OAuth turned off, discovery disappears and tokens stop working.
    $this->config('mcp_gateway.settings')->set('oauth.enabled', FALSE)->save();
    $this->assertSame(404, $this->request('GET', '/.well-known/oauth-authorization-server')->getStatusCode());
    $this->assertStringNotContainsString('resource_metadata', $this->request('POST', '/mcp', ['body' => '{}'])->getHeaderLine('WWW-Authenticate'));
  }

}
