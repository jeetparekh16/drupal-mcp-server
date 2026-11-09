<?php

declare(strict_types=1);

namespace Drupal\mcp_gateway\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\mcp_gateway\Controller\OAuthController;
use Drupal\mcp_gateway\OAuth\OAuthServer;
use Drupal\mcp_gateway\OAuth\ScopeResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Asks the user to approve an AI assistant's access request.
 *
 * Shows which app is asking, where it will send the user back, and what it
 * will be able to do as this user. Form API adds CSRF protection.
 */
final class OAuthConsentForm extends FormBase {

  public function __construct(
    private readonly OAuthServer $oauth,
    private readonly ScopeResolver $scopes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(OAuthServer::class),
      $container->get(ScopeResolver::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mcp_gateway_oauth_consent';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $authorization = []): array {
    $form_state->set('authorization', $authorization);
    $account = $this->currentUser();
    $tools = array_filter(
      $this->scopes->tools($authorization['scopes']),
      fn(string $tool) => $account->hasPermission('use mcp tool ' . $tool),
    );

    $form['#title'] = $this->t('Allow @app to use @site?', [
      '@app' => $authorization['client_name'],
      '@site' => $this->config('system.site')->get('name'),
    ]);
    $form['who'] = [
      '#markup' => '<p>' . $this->t('<strong>@app</strong> wants to act as <strong>@user</strong> through the MCP endpoint. It will get at most your own permissions, and every action is recorded in the audit log.', [
        '@app' => $authorization['client_name'],
        '@user' => $account->getDisplayName(),
      ]) . '</p>',
    ];
    $form['scopes'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('It asks to'),
      '#items' => array_values($this->scopes->describe($authorization['scopes'])),
    ];
    $form['tools'] = [
      '#markup' => '<p>' . ($tools
        ? $this->t('Tools it will be able to use: @tools.', ['@tools' => implode(', ', $tools)])
        : $this->t('Your account has none of the requested tools, so it will not be able to do anything yet.')) . '</p>',
    ];
    $form['redirect'] = [
      '#markup' => '<p class="description">' . $this->t('After you decide, you will be sent to @host.', [
        '@host' => parse_url($authorization['redirect_uri'], PHP_URL_HOST),
      ]) . '</p>',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['approve'] = [
      '#type' => 'submit',
      '#value' => $this->t('Allow'),
      '#button_type' => 'primary',
    ];
    $form['actions']['deny'] = [
      '#type' => 'submit',
      '#value' => $this->t('Deny'),
      '#submit' => ['::deny'],
    ];
    $form['#cache'] = ['max-age' => 0];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $auth = $form_state->get('authorization');
    $code = $this->oauth->issueCode(
      $auth['client_id'],
      (int) $this->currentUser()->id(),
      $auth['redirect_uri'],
      $auth['scopes'],
      $auth['code_challenge'],
      $auth['resource'],
    );
    $this->sendBack($form_state, array_filter(['code' => $code, 'state' => $auth['state']], fn($v) => $v !== NULL));
  }

  /**
   * Submit handler for the Deny button.
   */
  public function deny(array &$form, FormStateInterface $form_state): void {
    $auth = $form_state->get('authorization');
    $this->sendBack($form_state, array_filter([
      'error' => 'access_denied',
      'error_description' => 'The user denied access.',
      'state' => $auth['state'],
    ], fn($v) => $v !== NULL));
  }

  /**
   * Redirects to the client's registered redirect URI.
   */
  private function sendBack(FormStateInterface $form_state, array $params): void {
    $auth = $form_state->get('authorization');
    $params['iss'] = OAuthController::issuer($this->getRequest());
    $separator = str_contains($auth['redirect_uri'], '?') ? '&' : '?';
    $response = new TrustedRedirectResponse($auth['redirect_uri'] . $separator . http_build_query($params));
    $response->headers->set('Cache-Control', 'no-store');
    $form_state->setResponse($response);
  }

}
