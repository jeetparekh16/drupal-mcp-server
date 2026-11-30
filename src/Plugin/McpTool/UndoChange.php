<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Plugin\McpTool;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_gateway\Attribute\McpTool;
use Drupal\mcp_gateway\ContentWriteToolBase;
use Drupal\mcp_gateway\Exception\McpToolException;
use Drupal\mcp_gateway\ReceiptStore;
use Drupal\node\NodeInterface;

/**
 * Reverses an AI change using its receipt.
 *
 * Edits are reverted by saving the previous revision as a new revision, so
 * history is never rewritten. Drafts created by AI are deleted, but only
 * while nobody has touched them since. A change is never undone if the
 * content was edited afterwards, because that would silently discard
 * someone else's work.
 */
#[McpTool(
  id: 'undo_change',
  label: new TranslatableMarkup('Undo change'),
  description: 'Reverse a change made through this server, using the receipt_id returned by create_draft or update_node. An edit is reverted to the previous revision (as a new revision); a draft is deleted. Refuses if the content changed after the receipt, so later edits are never lost.',
  readOnly: FALSE,
  idempotent: FALSE,
)]
final class UndoChange extends ContentWriteToolBase {

  /**
   * {@inheritdoc}
   */
  public function getInputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'receipt_id' => [
          'type' => 'string',
          'minLength' => 36,
          'maxLength' => 36,
          'description' => 'The receipt_id from the change to reverse.',
        ],
        'reason' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Why the change is being reversed. Saved in the revision log.'],
      ],
      'required' => ['receipt_id'],
      'additionalProperties' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, AccountInterface $account): array {
    $receipt = $this->receipts->load((string) $arguments['receipt_id']);
    if ($receipt === NULL) {
      throw McpToolException::notFound(sprintf('Receipt %s was not found.', $arguments['receipt_id']));
    }
    if ($receipt['undone_by'] !== NULL) {
      throw new McpToolException(sprintf('This change was already undone (receipt %s).', $receipt['undone_by']));
    }

    $node = $this->loadNode($receipt['entity_id'], $account);
    if ((int) $node->getRevisionId() !== $receipt['revision_after']) {
      throw new McpToolException(sprintf(
        'Node %d has changed since this receipt (now at revision %d, receipt is for revision %d). Undoing it would discard later edits; an editor can revert from the revision history instead.',
        $node->id(),
        $node->getRevisionId(),
        $receipt['revision_after'],
      ));
    }

    $reason = isset($arguments['reason']) ? ' Reason: ' . $arguments['reason'] : '';
    return $receipt['revision_before'] === NULL
      ? $this->deleteDraft($node, $receipt, $account, $reason)
      : $this->revert($node, $receipt, $account, $reason);
  }

  /**
   * Saves the revision before the change as the new current revision.
   *
   * @return array<string, mixed>
   *   The tool result.
   */
  private function revert(NodeInterface $current, array $receipt, AccountInterface $account, string $reason): array {
    if (!$current->access('update', $account)) {
      throw McpToolException::accessDenied(sprintf('You are not allowed to update node %d.', $current->id()));
    }
    /** @var \Drupal\node\NodeInterface|null $previous */
    $previous = $this->entityTypeManager->getStorage('node')->loadRevision($receipt['revision_before']);
    if (!$previous || (int) $previous->id() !== (int) $current->id()) {
      throw McpToolException::notFound(sprintf('Revision %d no longer exists, so this change cannot be undone.', $receipt['revision_before']));
    }

    $changed = [];
    foreach (['title', 'body'] as $field) {
      if ($previous->hasField($field) && $previous->get($field)->getValue() !== $current->get($field)->getValue()) {
        $changed[] = $field;
      }
    }
    $previous->setNewRevision();
    $previous->isDefaultRevision(TRUE);
    // Publication status is never changed by AI tools; keep it as it is now.
    $previous->setPublished($current->isPublished());
    // The old revision carries its old changed time, which Drupal's
    // EntityChanged constraint would read as a stale edit. Mark the restore as
    // a fresh change, as core's revision revert form does.
    $previous->setChangedTime(max($this->time->getRequestTime(), $current->getChangedTime()));
    $this->saveRevision($previous, (int) $account->id(), sprintf('Undo of MCP change %s, restoring revision %d.%s', $receipt['receipt_id'], $receipt['revision_before'], $reason));

    $undo = $this->receipts->record($account, $this->getPluginId(), ReceiptStore::UNDO, $previous, $receipt['revision_after'], $changed, $receipt['receipt_id']);
    $this->receipts->markUndone($receipt['receipt_id'], $undo['receipt_id']);

    return [
      'undone' => TRUE,
      'action' => 'reverted',
      'nid' => (int) $previous->id(),
      'restored_revision' => $receipt['revision_before'],
      'new_revision' => (int) $previous->getRevisionId(),
      'title' => $previous->label(),
      'receipt' => $undo,
    ];
  }

  /**
   * Deletes a draft the assistant created, if it is still untouched.
   *
   * @return array<string, mixed>
   *   The tool result.
   */
  private function deleteDraft(NodeInterface $node, array $receipt, AccountInterface $account, string $reason): array {
    if ($node->isPublished()) {
      throw new McpToolException(sprintf('Node %d has been published, so it will not be deleted. An editor can unpublish or delete it in Drupal.', $node->id()));
    }
    if (!$node->access('delete', $account)) {
      throw McpToolException::accessDenied(sprintf('You are not allowed to delete node %d.', $node->id()));
    }
    $nid = (int) $node->id();
    $title = $node->label();
    // Record first: the receipt keeps the deleted node's ID and last revision.
    $undo = $this->receipts->record($account, $this->getPluginId(), ReceiptStore::UNDO, $node, $receipt['revision_after'], ['deleted'], $receipt['receipt_id']);
    $this->receipts->markUndone($receipt['receipt_id'], $undo['receipt_id']);
    $node->delete();

    return [
      'undone' => TRUE,
      'action' => 'deleted',
      'nid' => $nid,
      'title' => $title,
      'message' => trim('Draft deleted.' . $reason),
      'receipt' => $undo,
    ];
  }

}
