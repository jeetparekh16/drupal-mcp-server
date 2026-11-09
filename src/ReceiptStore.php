<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Stores a structured receipt for every change an AI assistant makes.
 *
 * A receipt records who changed what, which revision the content was at
 * before and after, and which fields changed. It lets editors verify an AI
 * change independently of the assistant's own description, and it is what
 * the undo_change tool uses to recover from a bad change.
 */
class ReceiptStore {

  public const CREATE = 'create';
  public const UPDATE = 'update';
  public const UNDO = 'undo';

  private const TABLE = 'mcp_gateway_receipt';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Records a change and returns the receipt.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user the assistant acted as.
   * @param string $tool
   *   The tool that made the change.
   * @param string $operation
   *   One of the class constants: create, update or undo.
   * @param \Drupal\node\NodeInterface $node
   *   The node after the change was saved.
   * @param int $revision_before
   *   The revision before the change; 0 when the node was created.
   * @param string[] $changed_fields
   *   Names of the fields that changed.
   * @param string|null $undoes
   *   For an undo, the receipt ID it reverses.
   *
   * @return array<string, mixed>
   *   The receipt, in the shape returned to MCP clients.
   */
  public function record(AccountInterface $account, string $tool, string $operation, NodeInterface $node, int $revision_before, array $changed_fields, ?string $undoes = NULL): array {
    $id = $this->uuid->generate();
    $this->database->insert(self::TABLE)
      ->fields([
        'id' => $id,
        'uid' => (int) $account->id(),
        'tool' => $tool,
        'operation' => $operation,
        'entity_type' => 'node',
        'entity_id' => (int) $node->id(),
        'revision_before' => $revision_before,
        'revision_after' => (int) $node->getRevisionId(),
        'changed_fields' => json_encode(array_values($changed_fields)),
        'undoes' => $undoes ?? '',
        'undone_by' => '',
        'created' => $this->time->getRequestTime(),
      ])
      ->execute();
    return $this->load($id);
  }

  /**
   * Loads a receipt by ID, or NULL if it does not exist.
   *
   * @return array<string, mixed>|null
   *   The receipt.
   */
  public function load(string $id): ?array {
    $row = $this->database->select(self::TABLE, 'r')
      ->fields('r')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ? self::format($row) : NULL;
  }

  /**
   * Marks a receipt as reversed by another receipt.
   */
  public function markUndone(string $id, string $undone_by): void {
    $this->database->update(self::TABLE)
      ->fields(['undone_by' => $undone_by])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Lists the most recent receipts for one node, newest first.
   *
   * @return list<array<string, mixed>>
   *   Receipts.
   */
  public function forNode(int $nid, int $limit = 20): array {
    $rows = $this->database->select(self::TABLE, 'r')
      ->fields('r')
      ->condition('entity_type', 'node')
      ->condition('entity_id', $nid)
      ->orderBy('created', 'DESC')
      ->orderBy('revision_after', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();
    return array_map(fn(object $row): array => self::format((array) $row), $rows);
  }

  /**
   * Converts a database row to the public receipt shape.
   *
   * @return array<string, mixed>
   *   The receipt.
   */
  private static function format(array $row): array {
    return [
      'receipt_id' => $row['id'],
      'tool' => $row['tool'],
      'operation' => $row['operation'],
      'entity_type' => $row['entity_type'],
      'entity_id' => (int) $row['entity_id'],
      'revision_before' => (int) $row['revision_before'] ?: NULL,
      'revision_after' => (int) $row['revision_after'],
      'changed_fields' => json_decode((string) $row['changed_fields'], TRUE) ?: [],
      'uid' => (int) $row['uid'],
      'created' => date(DATE_ATOM, (int) $row['created']),
      'undoes' => $row['undoes'] ?: NULL,
      'undone_by' => $row['undone_by'] ?: NULL,
    ];
  }

}
