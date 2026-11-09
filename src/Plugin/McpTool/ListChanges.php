<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Plugin\McpTool;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_gateway\Attribute\McpTool;
use Drupal\mcp_gateway\ContentWriteToolBase;

/**
 * Lists the receipts for one content item, so changes can be verified.
 */
#[McpTool(
  id: 'list_changes',
  label: new TranslatableMarkup('List AI changes'),
  description: 'List the receipts of changes made through this server to one content item, newest first: tool, revisions before and after, changed fields, and whether each was undone. Use it to verify what was changed or to find a receipt_id for undo_change.',
)]
final class ListChanges extends ContentWriteToolBase {

  /**
   * {@inheritdoc}
   */
  public function getInputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'nid' => ['type' => 'integer', 'minimum' => 1],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Default 20.'],
      ],
      'required' => ['nid'],
      'additionalProperties' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, AccountInterface $account): array {
    $node = $this->loadNode((int) $arguments['nid'], $account);
    $receipts = $this->receipts->forNode((int) $node->id(), (int) ($arguments['limit'] ?? 20));
    return [
      'nid' => (int) $node->id(),
      'current_revision' => (int) $node->getRevisionId(),
      'count' => count($receipts),
      'receipts' => $receipts,
    ];
  }

}
