<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_gateway\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_gateway\Server\McpServer;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests change receipts and the undo_change and list_changes tools.
 */
#[Group('mcp_gateway')]
#[RunTestsInSeparateProcesses]
final class ReceiptsAndUndoTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'filter', 'text', 'mcp_gateway'];

  private McpServer $server;
  private UserInterface $editor;
  private int $requestId = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('mcp_gateway', ['mcp_gateway_token', 'mcp_gateway_audit', 'mcp_gateway_receipt', 'mcp_gateway_oauth_client', 'mcp_gateway_oauth_code', 'mcp_gateway_oauth_token']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_gateway']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Body'])->save();

    // UID 1 is a superuser; burn it so test users are ordinary accounts.
    $this->createUser();
    $this->editor = $this->createUser([
      'use mcp gateway', 'access content', 'view own unpublished content',
      'create article content', 'edit own article content', 'delete own article content',
      'use mcp tool create_draft', 'use mcp tool update_node', 'use mcp tool undo_change', 'use mcp tool list_changes',
    ], 'editor');
    $this->server = $this->container->get(McpServer::class);
  }

  /**
   * Calls a tool and returns the MCP result.
   */
  private function call(string $tool, array $arguments, ?UserInterface $user = NULL): array {
    $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], $user ?? $this->editor);
    $this->assertArrayHasKey('result', $response, json_encode($response));
    return $response['result'];
  }

  /**
   * Calls a tool that must succeed and returns its structured content.
   */
  private function ok(string $tool, array $arguments): array {
    $result = $this->call($tool, $arguments);
    $this->assertFalse($result['isError'], $result['content'][0]['text']);
    return $result['structuredContent'];
  }

  /**
   * Calls a tool that must fail and returns the error text.
   */
  private function fails(string $tool, array $arguments, ?UserInterface $user = NULL): string {
    $result = $this->call($tool, $arguments, $user);
    $this->assertTrue($result['isError'], 'Expected an error from ' . $tool);
    return $result['content'][0]['text'];
  }

  /**
   * Tests that write tools return receipts that match the saved content.
   */
  public function testWriteToolsReturnReceipts(): void {
    $draft = $this->ok('create_draft', ['type' => 'article', 'title' => 'Draft one', 'body' => '<p>v1</p>']);
    $receipt = $draft['receipt'];
    $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $receipt['receipt_id']);
    $this->assertSame(['create', 'create_draft', 'node', $draft['nid']], [$receipt['operation'], $receipt['tool'], $receipt['entity_type'], $receipt['entity_id']]);
    $this->assertNull($receipt['revision_before']);
    $this->assertSame((int) Node::load($draft['nid'])->getRevisionId(), $receipt['revision_after']);
    $this->assertSame(['title', 'body'], $receipt['changed_fields']);
    $this->assertSame((int) $this->editor->id(), $receipt['uid']);

    $update = $this->ok('update_node', ['nid' => $draft['nid'], 'body' => '<p>v2</p>']);
    $this->assertSame('update', $update['receipt']['operation']);
    $this->assertSame($receipt['revision_after'], $update['receipt']['revision_before']);
    $this->assertSame($update['revision_id'], $update['receipt']['revision_after']);
    $this->assertSame(['body'], $update['receipt']['changed_fields']);

    $changes = $this->ok('list_changes', ['nid' => $draft['nid']]);
    $this->assertSame(2, $changes['count']);
    $this->assertSame([$update['receipt']['receipt_id'], $receipt['receipt_id']], array_column($changes['receipts'], 'receipt_id'));
    $this->assertSame($update['revision_id'], $changes['current_revision']);
  }

  /**
   * Tests undoing an edit to content last saved before the current request.
   *
   * The restored revision carries its old changed time. Without refreshing it,
   * Drupal's EntityChanged constraint rejects the save as a stale edit, which
   * is what happens on a real site where content was written earlier.
   */
  public function testUndoOfOlderContentPassesValidation(): void {
    $earlier = $this->container->get('datetime.time')->getRequestTime() - 3600;
    $node = Node::create(['type' => 'article', 'title' => 'Grant guide', 'body' => ['value' => 'Old text', 'format' => 'plain_text'], 'uid' => $this->editor->id(), 'status' => 1, 'created' => $earlier, 'changed' => $earlier]);
    $node->save();
    $this->assertSame($earlier, (int) Node::load($node->id())->getChangedTime());

    $update = $this->ok('update_node', ['nid' => (int) $node->id(), 'body' => 'AI text']);
    $undo = $this->ok('undo_change', ['receipt_id' => $update['receipt']['receipt_id']]);

    $this->assertSame('reverted', $undo['action']);
    $reloaded = Node::load($node->id());
    $this->assertSame('Old text', $reloaded->get('body')->value);
    $this->assertGreaterThan($earlier, (int) $reloaded->getChangedTime());
  }

  /**
   * Tests that undoing an edit restores the previous revision as a new one.
   */
  public function testUndoRevertsAnEdit(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Naloxone guide', 'body' => ['value' => 'Original text', 'format' => 'plain_text'], 'uid' => $this->editor->id(), 'status' => 1]);
    $node->save();
    $original_revision = (int) $node->getRevisionId();

    $update = $this->ok('update_node', ['nid' => (int) $node->id(), 'title' => 'Bad AI title', 'body' => 'Bad AI text']);
    $undo = $this->ok('undo_change', ['receipt_id' => $update['receipt']['receipt_id'], 'reason' => 'Wrong facts']);

    $this->assertSame('reverted', $undo['action']);
    $this->assertSame($original_revision, $undo['restored_revision']);
    $reloaded = Node::load($node->id());
    $this->assertSame('Naloxone guide', $reloaded->label());
    $this->assertSame('Original text', $reloaded->get('body')->value);
    $this->assertTrue($reloaded->isPublished(), 'Publication status is unchanged.');
    $this->assertGreaterThan($update['revision_id'], (int) $reloaded->getRevisionId(), 'Undo adds a revision; history is kept.');
    $this->assertStringContainsString('Wrong facts', $reloaded->getRevisionLogMessage());
    $this->assertSame(['title', 'body'], $undo['receipt']['changed_fields']);
    $this->assertSame($update['receipt']['receipt_id'], $undo['receipt']['undoes']);

    // The original receipt now points to its undo, and cannot be undone twice.
    $receipts = array_column($this->ok('list_changes', ['nid' => (int) $node->id()])['receipts'], NULL, 'receipt_id');
    $this->assertSame($undo['receipt']['receipt_id'], $receipts[$update['receipt']['receipt_id']]['undone_by']);
    $this->assertStringContainsString('already undone', $this->fails('undo_change', ['receipt_id' => $update['receipt']['receipt_id']]));

    // Undoing the undo re-applies the AI change (redo).
    $this->ok('undo_change', ['receipt_id' => $undo['receipt']['receipt_id']]);
    $this->assertSame('Bad AI title', Node::load($node->id())->label());
  }

  /**
   * Tests that undo refuses when someone edited the content afterwards.
   */
  public function testUndoNeverDiscardsLaterEdits(): void {
    $draft = $this->ok('create_draft', ['type' => 'article', 'title' => 'Draft', 'body' => 'AI text']);
    $update = $this->ok('update_node', ['nid' => $draft['nid'], 'body' => 'AI text v2']);

    // A human edits the node in Drupal after the AI change.
    $node = Node::load($draft['nid']);
    $node->setTitle('Edited by a human');
    $node->setNewRevision();
    $node->save();

    $this->assertStringContainsString('has changed since this receipt', $this->fails('undo_change', ['receipt_id' => $update['receipt']['receipt_id']]));
    $this->assertStringContainsString('has changed since this receipt', $this->fails('undo_change', ['receipt_id' => $draft['receipt']['receipt_id']]));
    $this->assertSame('Edited by a human', Node::load($draft['nid'])->label());
  }

  /**
   * Tests that undoing a draft deletes it only while it is untouched.
   */
  public function testUndoDeletesAnUntouchedDraft(): void {
    $draft = $this->ok('create_draft', ['type' => 'article', 'title' => 'Throwaway draft']);
    $undo = $this->ok('undo_change', ['receipt_id' => $draft['receipt']['receipt_id']]);
    $this->assertSame('deleted', $undo['action']);
    $this->assertNull(Node::load($draft['nid']));
    $this->assertSame(['deleted'], $undo['receipt']['changed_fields']);

    // A draft an editor published is never deleted.
    $kept = $this->ok('create_draft', ['type' => 'article', 'title' => 'Published later']);
    $node = Node::load($kept['nid']);
    $node->setPublished();
    $node->save();
    // Saving without a new revision keeps the revision ID, so only the
    // published status stops the delete.
    $this->assertStringContainsString('has been published', $this->fails('undo_change', ['receipt_id' => $kept['receipt']['receipt_id']]));
    $this->assertNotNull(Node::load($kept['nid']));
  }

  /**
   * Tests that undo respects Drupal permissions and hides other content.
   */
  public function testUndoRespectsPermissions(): void {
    $draft = $this->ok('create_draft', ['type' => 'article', 'title' => 'Mine']);

    // An author who may create drafts but not delete them cannot undo a draft.
    $no_delete = $this->createUser(['use mcp gateway', 'access content', 'view own unpublished content', 'create article content', 'use mcp tool create_draft', 'use mcp tool undo_change']);
    $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call', 'params' => ['name' => 'create_draft', 'arguments' => ['type' => 'article', 'title' => 'Theirs']]], $no_delete);
    $theirs = $response['result']['structuredContent'];
    $this->assertStringContainsString('not allowed to delete', $this->fails('undo_change', ['receipt_id' => $theirs['receipt']['receipt_id']], $no_delete));
    $this->assertNotNull(Node::load($theirs['nid']));

    $cannot_see = $this->createUser(['use mcp gateway', 'access content', 'use mcp tool undo_change']);
    $this->assertStringContainsString('not found, or you do not have access', $this->fails('undo_change', ['receipt_id' => $draft['receipt']['receipt_id']], $cannot_see));

    $no_tool = $this->createUser(['use mcp gateway', 'access content', 'bypass node access']);
    $this->assertStringContainsString('Permission denied', $this->fails('undo_change', ['receipt_id' => $draft['receipt']['receipt_id']], $no_tool));

    $this->assertStringContainsString('was not found', $this->fails('undo_change', ['receipt_id' => '00000000-0000-0000-0000-000000000000']));
    $this->assertNotNull(Node::load($draft['nid']));
  }

}
