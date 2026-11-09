<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\OAuth;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_gateway\McpToolPluginManager;

/**
 * Defines OAuth scopes and resolves them to MCP tools.
 *
 * Scopes:
 * - "tool:<id>" grants one tool, for example "tool:search_content".
 * - "mcp:read" grants every read-only tool.
 * - "mcp:write" grants every tool, including ones that change content.
 *
 * A scope never grants more than the user's Drupal permissions: the
 * effective tools are the intersection of enabled tools, the user's tool
 * permissions and the token's scopes.
 */
class ScopeResolver {

  public const READ = 'mcp:read';
  public const WRITE = 'mcp:write';
  public const TOOL_PREFIX = 'tool:';

  /**
   * Scope used when a client does not ask for one: least privilege.
   */
  public const DEFAULT_SCOPE = self::READ;

  public function __construct(
    private readonly McpToolPluginManager $toolManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Every scope this server understands, for metadata documents.
   *
   * @return string[]
   *   Scope names.
   */
  public function supported(): array {
    $scopes = [self::READ, self::WRITE];
    foreach ($this->enabledTools() as $id => $definition) {
      $scopes[] = self::TOOL_PREFIX . $id;
    }
    return $scopes;
  }

  /**
   * Splits a scope string and drops scopes this server does not know.
   *
   * @return string[]
   *   Known scopes, deduplicated, in request order.
   */
  public function parse(?string $scope): array {
    $requested = preg_split('/\s+/', trim((string) $scope), -1, PREG_SPLIT_NO_EMPTY) ?: [self::DEFAULT_SCOPE];
    return array_values(array_unique(array_intersect($requested, $this->supported())));
  }

  /**
   * The tool IDs a set of scopes covers.
   *
   * @param string[] $scopes
   *   Granted scopes.
   *
   * @return string[]
   *   Tool IDs.
   */
  public function tools(array $scopes): array {
    $tools = [];
    foreach ($this->enabledTools() as $id => $definition) {
      $read_only = !empty($definition['readOnly']);
      if (in_array(self::WRITE, $scopes, TRUE)
        || ($read_only && in_array(self::READ, $scopes, TRUE))
        || in_array(self::TOOL_PREFIX . $id, $scopes, TRUE)) {
        $tools[] = $id;
      }
    }
    return $tools;
  }

  /**
   * Whether a set of scopes covers one tool.
   */
  public function allowsTool(array $scopes, string $tool_id): bool {
    return in_array($tool_id, $this->tools($scopes), TRUE);
  }

  /**
   * Human-readable descriptions of scopes, for the consent screen.
   *
   * @return array<string, string>
   *   Descriptions keyed by scope.
   */
  public function describe(array $scopes): array {
    $tools = $this->enabledTools();
    $out = [];
    foreach ($scopes as $scope) {
      $out[$scope] = match (TRUE) {
        $scope === self::READ => 'Search and read content you can see',
        $scope === self::WRITE => 'Read content, and create drafts, edit and undo changes where you are allowed to',
        str_starts_with($scope, self::TOOL_PREFIX) => 'Use the "' . ($tools[substr($scope, strlen(self::TOOL_PREFIX))]['label'] ?? $scope) . '" tool',
        default => $scope,
      };
    }
    return $out;
  }

  /**
   * Tool definitions the administrator enabled, keyed by ID.
   *
   * @return array<string, array<string, mixed>>
   *   Plugin definitions.
   */
  private function enabledTools(): array {
    $enabled = (array) $this->configFactory->get('mcp_gateway.settings')->get('enabled_tools');
    return array_intersect_key($this->toolManager->getDefinitions(), array_flip($enabled));
  }

}
