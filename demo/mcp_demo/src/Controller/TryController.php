<?php

declare(strict_types=1);

namespace Drupal\mcp_demo\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the public demo console and its live audit feed.
 *
 * The console calls /mcp with the demo users' own tokens, created by the seed
 * script, so visitors can try the gateway without logging in. Demo only.
 */
final class TryController extends ControllerBase {

  /**
   * The console page.
   */
  public function page(): Response {
    $tokens = $this->state()->get('mcp_demo.tokens', []);
    $html = file_get_contents(dirname(__DIR__, 2) . '/console.html');
    $html = str_replace('__TOKENS__', json_encode($tokens, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), $html);
    $response = new Response($html);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * The latest audit entries for the demo users, newest first.
   */
  public function audit(): JsonResponse {
    $names = [];
    foreach ($this->entityTypeManager()->getStorage('user')->loadByProperties(['name' => ['maria', 'sam']]) as $account) {
      $names[(int) $account->id()] = $account->getAccountName();
    }
    $rows = [];
    if ($names) {
      $result = \Drupal::database()->select('mcp_gateway_audit', 'a')
        ->fields('a', ['id', 'uid', 'tool', 'arguments', 'outcome', 'message', 'duration_ms', 'created'])
        ->condition('uid', array_keys($names), 'IN')
        ->orderBy('id', 'DESC')
        ->range(0, 15)
        ->execute();
      foreach ($result as $row) {
        $rows[] = [
          'id' => (int) $row->id,
          'user' => $names[(int) $row->uid] ?? '?',
          'tool' => $row->tool,
          'arguments' => $row->arguments,
          'outcome' => $row->outcome,
          'message' => $row->message,
          'ms' => (int) $row->duration_ms,
          'time' => date('H:i:s', (int) $row->created),
        ];
      }
    }
    $response = new JsonResponse(['rows' => $rows]);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

}
