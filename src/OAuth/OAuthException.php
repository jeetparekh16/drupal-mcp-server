<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\OAuth;

/**
 * An OAuth error with an RFC 6749 error code, returned to the client.
 */
class OAuthException extends \RuntimeException {

  public function __construct(
    public readonly string $error,
    string $description,
    public readonly int $status = 400,
  ) {
    parent::__construct($description);
  }

  /**
   * The JSON body defined by RFC 6749 section 5.2.
   *
   * @return array<string, string>
   *   Error body.
   */
  public function toArray(): array {
    return ['error' => $this->error, 'error_description' => $this->getMessage()];
  }

}
