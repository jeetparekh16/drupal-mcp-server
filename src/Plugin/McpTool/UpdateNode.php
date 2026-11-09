<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Plugin\McpTool;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_gateway\Attribute\McpTool;
use Drupal\mcp_gateway\Exception\McpToolException;
use Drupal\mcp_gateway\ContentWriteToolBase;
use Drupal\mcp_gateway\ReceiptStore;

/**
 * Edits the title or body of existing content as a new revision.
 */
#[McpTool(
  id: 'update_node',
  label: new TranslatableMarkup('Update content item'),
  description: 'Change the title and/or body of an existing content item you are allowed to edit. Saves a new revision with a log message and returns a receipt; undo_change can restore the previous revision. Does not change publication status.',
  readOnly: FALSE,
)]
final class UpdateNode extends ContentWriteToolBase {

  /**
   * {@inheritdoc}
   */
  public function getInputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'nid' => ['type' => 'integer', 'minimum' => 1],
        'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
        'body' => ['type' => 'string', 'description' => 'Replacement body text. Basic HTML allowed.'],
        'revision_log' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Why the change was made. Shown in the revision history.'],
      ],
      'required' => ['nid'],
      'additionalProperties' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, AccountInterface $account): array {
    if (!isset($arguments['title']) && !isset($arguments['body'])) {
      throw new McpToolException('Nothing to update: provide "title", "body" or both.');
    }
    $node = $this->loadNode((int) $arguments['nid'], $account, 'update');
    $revision_before = (int) $node->getRevisionId();

    $changed = [];
    if (isset($arguments['title']) && $arguments['title'] !== $node->label()) {
      $node->setTitle(trim((string) $arguments['title']));
      $changed[] = 'title';
    }
    if (isset($arguments['body'])) {
      if (!$node->hasField('body')) {
        throw new McpToolException(sprintf('Content type "%s" has no body field.', $node->bundle()));
      }
      if (!$node->get('body')->access('edit', $account)) {
        throw McpToolException::accessDenied('You are not allowed to edit the body field.');
      }
      $format = $node->get('body')->format ?: $this->fallbackFormat();
      $node->set('body', ['value' => $arguments['body'], 'format' => $format]);
      $changed[] = 'body';
    }
    if (!$changed) {
      return ['updated' => FALSE, 'nid' => (int) $node->id(), 'message' => 'No changes: the values were already the same.'];
    }

    $this->saveRevision($node, (int) $account->id(), 'Edited by an AI assistant via MCP. ' . ($arguments['revision_log'] ?? ''));
    $receipt = $this->receipts->record($account, $this->getPluginId(), ReceiptStore::UPDATE, $node, $revision_before, $changed);

    return [
      'updated' => TRUE,
      'nid' => (int) $node->id(),
      'changed_fields' => $changed,
      'revision_id' => (int) $node->getRevisionId(),
      'url' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(),
      'receipt' => $receipt,
    ];
  }

}
