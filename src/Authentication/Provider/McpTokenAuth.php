<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Authentication\Provider;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_gateway\Authentication\ScopedAccount;
use Drupal\mcp_gateway\OAuth\OAuthServer;
use Drupal\mcp_gateway\OAuth\ScopeResolver;
use Drupal\mcp_gateway\TokenRepository;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authenticates MCP bearer tokens as a Drupal user.
 *
 * Accepts personal tokens ("mcp_...", the user's full tool permissions) and
 * OAuth access tokens ("mcpat_...", narrowed to the token's scopes).
 *
 * Plugged into Drupal's authentication system, so the AI assistant acts as a
 * real user and every access check (roles, node grants, field access) applies
 * exactly as it would in the browser.
 */
final class McpTokenAuth implements AuthenticationProviderInterface {

  public function __construct(
    private readonly TokenRepository $tokens,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly OAuthServer $oauth,
    private readonly ScopeResolver $scopes,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request): bool {
    return self::bearerToken($request) !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request): ?AccountInterface {
    $token = self::bearerToken($request);
    if ($token === NULL) {
      return NULL;
    }
    if (str_starts_with($token, OAuthServer::ACCESS_PREFIX)) {
      if (!$this->configFactory->get('mcp_gateway.settings')->get('oauth.enabled')) {
        return NULL;
      }
      $grant = $this->oauth->validateAccessToken($token);
      $user = $grant ? $this->activeUser($grant['uid']) : NULL;
      return $user ? new ScopedAccount($user, $this->scopes->tools($grant['scopes']), $grant['scopes']) : NULL;
    }
    $uid = $this->tokens->verify($token);
    return $uid === NULL ? NULL : $this->activeUser($uid);
  }

  /**
   * Loads a user who is still active; blocked users lose access immediately.
   */
  private function activeUser(int $uid): ?UserInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return ($user instanceof UserInterface && $user->isActive()) ? $user : NULL;
  }

  /**
   * Extracts an MCP token from the Authorization header.
   */
  private static function bearerToken(Request $request): ?string {
    $header = (string) $request->headers->get('Authorization', '');
    if (preg_match('/^Bearer\s+((?:' . preg_quote(TokenRepository::PREFIX, '/') . '|' . preg_quote(OAuthServer::ACCESS_PREFIX, '/') . ')\S+)$/i', $header, $m)) {
      return $m[1];
    }
    return NULL;
  }

}
