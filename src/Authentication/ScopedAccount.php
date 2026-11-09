<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Authentication;

use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_gateway\McpPermissions;

/**
 * A user account narrowed to the tools an OAuth token's scopes allow.
 *
 * Everything is delegated to the real user, except "use mcp tool X"
 * permissions, which also require the token to carry a scope covering X.
 * Because tool access is checked through hasPermission(), the scopes apply
 * everywhere tools are listed or called, with no separate code path.
 */
final class ScopedAccount implements AccountInterface {

  /**
   * Constructs a ScopedAccount.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The real user.
   * @param string[] $allowedTools
   *   Tool IDs the token's scopes cover.
   * @param string[] $scopes
   *   The token's scopes, for display and auditing.
   */
  public function __construct(
    private readonly AccountInterface $account,
    private readonly array $allowedTools,
    public readonly array $scopes,
  ) {}

  /**
   * The wrapped user account.
   */
  public function getAccount(): AccountInterface {
    return $this->account;
  }

  /**
   * {@inheritdoc}
   */
  public function hasPermission(string $permission): bool {
    $prefix = McpPermissions::permissionFor('');
    if (str_starts_with($permission, $prefix) && !in_array(substr($permission, strlen($prefix)), $this->allowedTools, TRUE)) {
      return FALSE;
    }
    return $this->account->hasPermission($permission);
  }

  /**
   * {@inheritdoc}
   */
  public function id() {
    return $this->account->id();
  }

  /**
   * {@inheritdoc}
   */
  public function getRoles($exclude_locked_roles = FALSE) {
    return $this->account->getRoles($exclude_locked_roles);
  }

  /**
   * {@inheritdoc}
   */
  public function hasRole(string $rid) {
    return $this->account->hasRole($rid);
  }

  /**
   * {@inheritdoc}
   */
  public function isAuthenticated() {
    return $this->account->isAuthenticated();
  }

  /**
   * {@inheritdoc}
   */
  public function isAnonymous() {
    return $this->account->isAnonymous();
  }

  /**
   * {@inheritdoc}
   */
  public function getPreferredLangcode($fallback_to_default = TRUE) {
    return $this->account->getPreferredLangcode($fallback_to_default);
  }

  /**
   * {@inheritdoc}
   */
  public function getPreferredAdminLangcode($fallback_to_default = TRUE) {
    return $this->account->getPreferredAdminLangcode($fallback_to_default);
  }

  /**
   * {@inheritdoc}
   */
  public function getAccountName() {
    return $this->account->getAccountName();
  }

  /**
   * {@inheritdoc}
   */
  public function getDisplayName() {
    return $this->account->getDisplayName();
  }

  /**
   * {@inheritdoc}
   */
  public function getEmail() {
    return $this->account->getEmail();
  }

  /**
   * {@inheritdoc}
   */
  public function getTimeZone() {
    return $this->account->getTimeZone();
  }

  /**
   * {@inheritdoc}
   */
  public function getLastAccessedTime() {
    return $this->account->getLastAccessedTime();
  }

}
