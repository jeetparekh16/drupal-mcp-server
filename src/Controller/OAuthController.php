<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\mcp_gateway\Form\OAuthConsentForm;
use Drupal\mcp_gateway\OAuth\OAuthException;
use Drupal\mcp_gateway\OAuth\OAuthServer;
use Drupal\mcp_gateway\OAuth\ScopeResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * OAuth 2.1 endpoints required by the MCP authorization specification.
 *
 * @see https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization
 */
final class OAuthController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Registrations allowed per IP address per hour.
   */
  private const REGISTRATION_LIMIT = 20;

  public function __construct(
    private readonly OAuthServer $oauth,
    private readonly ScopeResolver $scopes,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly FormBuilderInterface $formBuilder,
    private readonly FloodInterface $flood,
  ) {}

  /**
   * Protected resource metadata for the MCP endpoint (RFC 9728).
   */
  public function protectedResource(Request $request): Response {
    if (!$this->enabled()) {
      return self::json(['error' => 'OAuth is disabled on this site.'], 404);
    }
    return self::json([
      'resource' => self::resource($request),
      'authorization_servers' => [self::issuer($request)],
      'scopes_supported' => $this->scopes->supported(),
      'bearer_methods_supported' => ['header'],
      'resource_name' => (string) $this->configFactory->get('system.site')->get('name'),
    ]);
  }

  /**
   * Authorization server metadata (RFC 8414).
   */
  public function authorizationServer(Request $request): Response {
    if (!$this->enabled()) {
      return self::json(['error' => 'OAuth is disabled on this site.'], 404);
    }
    return self::json([
      'issuer' => self::issuer($request),
      'authorization_endpoint' => Url::fromRoute('mcp_gateway.oauth_authorize', [], ['absolute' => TRUE])->toString(),
      'token_endpoint' => Url::fromRoute('mcp_gateway.oauth_token', [], ['absolute' => TRUE])->toString(),
      'registration_endpoint' => Url::fromRoute('mcp_gateway.oauth_register', [], ['absolute' => TRUE])->toString(),
      'scopes_supported' => $this->scopes->supported(),
      'response_types_supported' => ['code'],
      'grant_types_supported' => ['authorization_code', 'refresh_token'],
      'code_challenge_methods_supported' => ['S256'],
      'token_endpoint_auth_methods_supported' => ['none'],
      'authorization_response_iss_parameter_supported' => TRUE,
    ]);
  }

  /**
   * Dynamic client registration (RFC 7591).
   */
  public function register(Request $request): Response {
    if (!$this->enabled()) {
      return self::json(['error' => 'invalid_request', 'error_description' => 'OAuth is disabled on this site.'], 404);
    }
    if (!$this->flood->isAllowed('mcp_gateway.oauth_register', self::REGISTRATION_LIMIT, 3600)) {
      return self::json(['error' => 'invalid_request', 'error_description' => 'Too many registrations from this address. Try again later.'], 429);
    }
    $this->flood->register('mcp_gateway.oauth_register', 3600);
    try {
      $metadata = json_decode((string) $request->getContent(), TRUE, 16, JSON_THROW_ON_ERROR);
      if (!is_array($metadata)) {
        throw new OAuthException('invalid_client_metadata', 'The body must be a JSON object.');
      }
      return self::json($this->oauth->registerClient($metadata), 201);
    }
    catch (\JsonException) {
      return self::json(['error' => 'invalid_client_metadata', 'error_description' => 'The body is not valid JSON.'], 400);
    }
    catch (OAuthException $e) {
      return self::json($e->toArray(), $e->status);
    }
  }

  /**
   * Authorization endpoint: validates the request, then asks the user.
   *
   * Errors about the client or redirect URI are shown here and never
   * redirected, so this endpoint cannot be used as an open redirector.
   */
  public function authorize(Request $request): array|Response {
    if (!$this->enabled()) {
      return self::errorPage('OAuth sign in is disabled on this site.');
    }
    $q = $request->query;
    $client = $this->oauth->loadClient((string) $q->get('client_id'));
    if ($client === NULL) {
      return self::errorPage('This app is not registered with the site.');
    }
    $redirect_uri = (string) $q->get('redirect_uri');
    if (!in_array($redirect_uri, $client['redirect_uris'], TRUE)) {
      return self::errorPage('The app sent a redirect address it did not register.');
    }

    $state = $q->get('state');
    $fail = fn(string $error, string $description) => self::redirectWithParams($redirect_uri, array_filter([
      'error' => $error,
      'error_description' => $description,
      'state' => $state,
      'iss' => self::issuer($request),
    ], fn($v) => $v !== NULL));

    if ($q->get('response_type') !== 'code') {
      return $fail('unsupported_response_type', 'Only response_type=code is supported.');
    }
    if ($q->get('code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/', (string) $q->get('code_challenge'))) {
      return $fail('invalid_request', 'PKCE is required: send code_challenge with code_challenge_method=S256.');
    }
    $resource = self::resource($request);
    if ($q->has('resource') && rtrim((string) $q->get('resource'), '/') !== $resource) {
      return $fail('invalid_target', 'Tokens from this server are only valid for ' . $resource . '.');
    }
    $scopes = $this->scopes->parse($q->get('scope'));
    if ($scopes === []) {
      return $fail('invalid_scope', 'None of the requested scopes are supported.');
    }

    if ($this->currentUser->isAnonymous()) {
      // Sign in first, then come back to this exact request.
      return new RedirectResponse(Url::fromRoute('user.login', [], ['query' => ['destination' => $request->getRequestUri()]])->toString());
    }
    if (!$this->currentUser->hasPermission('use mcp gateway')) {
      return $fail('access_denied', 'This Drupal account is not allowed to connect AI assistants.');
    }

    return $this->formBuilder->getForm(OAuthConsentForm::class, [
      'client_id' => $client['client_id'],
      'client_name' => $client['name'],
      'redirect_uri' => $redirect_uri,
      'scopes' => $scopes,
      'state' => $state,
      'code_challenge' => (string) $q->get('code_challenge'),
      'resource' => $resource,
    ]);
  }

  /**
   * Token endpoint (RFC 6749 section 3.2).
   */
  public function token(Request $request): Response {
    if (!$this->enabled()) {
      return self::json(['error' => 'invalid_request', 'error_description' => 'OAuth is disabled on this site.'], 404);
    }
    $p = $request->request;
    try {
      if ((string) $p->get('client_id') === '' || $this->oauth->loadClient((string) $p->get('client_id')) === NULL) {
        throw new OAuthException('invalid_client', 'Unknown client_id.', 401);
      }
      $result = match ($p->get('grant_type')) {
        'authorization_code' => $this->oauth->exchangeCode(
          (string) $p->get('code'),
          (string) $p->get('client_id'),
          (string) $p->get('redirect_uri'),
          (string) $p->get('code_verifier'),
          $p->has('resource') ? rtrim((string) $p->get('resource'), '/') : NULL,
        ),
        'refresh_token' => $this->oauth->refresh(
          (string) $p->get('refresh_token'),
          (string) $p->get('client_id'),
          $p->has('scope') ? (string) $p->get('scope') : NULL,
        ),
        default => throw new OAuthException('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
      };
      return self::json($result);
    }
    catch (OAuthException $e) {
      return self::json($e->toArray(), $e->status);
    }
  }

  /**
   * The authorization server's issuer identifier: the site's base URL.
   */
  public static function issuer(Request $request): string {
    return $request->getSchemeAndHttpHost() . $request->getBasePath();
  }

  /**
   * The canonical URL of the MCP endpoint, which tokens are bound to.
   */
  public static function resource(Request $request): string {
    return self::issuer($request) . '/mcp';
  }

  /**
   * Builds a redirect back to the client with query parameters.
   */
  public static function redirectWithParams(string $uri, array $params): TrustedRedirectResponse {
    $separator = str_contains($uri, '?') ? '&' : '?';
    $response = new TrustedRedirectResponse($uri . $separator . http_build_query($params));
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * Whether the site administrator enabled OAuth.
   */
  private function enabled(): bool {
    return (bool) $this->configFactory->get('mcp_gateway.settings')->get('oauth.enabled');
  }

  /**
   * A JSON response that browsers may read cross-origin and never caches.
   */
  private static function json(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $response->headers->set('Cache-Control', 'no-store');
    // Metadata, registration and token endpoints are used by browser-based
    // MCP clients too; they carry no cookies, so a wildcard origin is safe.
    $response->headers->set('Access-Control-Allow-Origin', '*');
    return $response;
  }

  /**
   * An error page for requests that must not be redirected.
   */
  private static function errorPage(string $message): array {
    return [
      '#title' => t('Cannot connect this app'),
      'message' => ['#markup' => '<p>' . htmlspecialchars($message) . '</p>'],
      '#cache' => ['max-age' => 0],
    ];
  }

}
