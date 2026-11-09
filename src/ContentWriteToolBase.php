<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_gateway\Exception\McpToolException;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for tools that change content and issue receipts.
 */
abstract class ContentWriteToolBase extends McpToolBase {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    EntityFieldManagerInterface $entityFieldManager,
    protected readonly ReceiptStore $receipts,
    protected readonly TimeInterface $time,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entityTypeManager, $configFactory, $entityFieldManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('entity_field.manager'),
      $container->get(ReceiptStore::class),
      $container->get('datetime.time'),
    );
  }

  /**
   * Validates and saves a node as a new revision attributed to the user.
   */
  protected function saveRevision(NodeInterface $node, int $uid, string $log): void {
    $node->setNewRevision();
    $node->setRevisionUserId($uid);
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->setRevisionLogMessage(mb_substr($log, 0, 255));
    $violations = $node->validate()->getEntityViolations();
    if (count($violations)) {
      throw new McpToolException('Validation failed: ' . $violations->get(0)->getMessage());
    }
    $node->save();
  }

}
