<?php

namespace Drupal\dronenav_rms\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Site\Settings;
use Firebase\JWT\JWT;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Provides DroneNav Runtime Monitoring.
 */
class RmsController extends ControllerBase {

  /**
   * Resolves the authorized RMS subscription scope.
   *
   * Returns NULL for installation-wide monitoring or the Aviator UUID
   * for Aviator-specific monitoring.
   */
  protected function resolveSubscriptionScope(): ?string {

    $account = $this->currentUser();

    if (!$account->isAuthenticated()) {
      throw new AccessDeniedHttpException();
    }

    if ($account->hasPermission('monitor all dronenav flights')) {
      return NULL;
    }

    if (!$account->hasPermission('monitor own dronenav flights')) {
      throw new AccessDeniedHttpException();
    }

    $storage = $this->entityTypeManager()->getStorage('node');

    $nids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'aviator')
      ->condition('field_aviator_account', $account->id())
      ->range(0, 2)
      ->execute();

    if (count($nids) !== 1) {
      throw new AccessDeniedHttpException();
    }

    $aviator = $storage->load(reset($nids));

    if (
      !$aviator ||
      !$aviator->hasField('field_aviator_id') ||
      $aviator->get('field_aviator_id')->isEmpty()
    ) {
      throw new AccessDeniedHttpException();
    }

    return (string) $aviator->get('field_aviator_id')->value;

  }

  /**
   * Provides the RMS monitoring console.
   */
  public function monitor(): array {

    $this->resolveSubscriptionScope();

    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'dronenav-rms-monitor',
        'class' => ['dronenav-rms-monitor'],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
      '#attached' => [
        'library' => [
          'dronenav_rms/monitor',
        ],
      ],
    ];

  }

  /**
   * Issues a short-lived RMS subscription authorization token.
   */
  public function token(): JsonResponse {

    $aviator_id = $this->resolveSubscriptionScope();
    $account = $this->currentUser();

    $secret = Settings::get('dronenav_rms_jwt_secret');
    $issuer = Settings::get('dronenav_rms_jwt_issuer');
    $audience = Settings::get('dronenav_rms_jwt_audience');
    $ttl = Settings::get('dronenav_rms_jwt_ttl');

    $base_url = rtrim(
      (string) Settings::get('dronenav_rms_base_url', ''),
      '/'
    );

    if (
      !is_string($secret) ||
      strlen($secret) < 32 ||
      !is_string($issuer) ||
      trim($issuer) === '' ||
      !is_string($audience) ||
      trim($audience) === '' ||
      !is_int($ttl) ||
      $ttl <= 0 ||
      !filter_var($base_url, FILTER_VALIDATE_URL) ||
      parse_url($base_url, PHP_URL_SCHEME) !== 'https'
    ) {
      $this->getLogger('dronenav_rms')->error(
        'Invalid RMS authorization configuration.'
      );

      throw new ServiceUnavailableHttpException(
        NULL,
        'RMS service is not configured.'
      );
    }

    $now = time();

    $claims = [
      'iss' => $issuer,
      'aud' => $audience,
      'sub' => (string) $account->id(),
      'iat' => $now,
      'exp' => $now + $ttl,
      'scope' => $aviator_id === NULL
        ? 'installation'
        : 'aviator',
    ];

    if ($aviator_id !== NULL) {
      $claims['aviator_id'] = $aviator_id;
    }

    try {
      $token = JWT::encode($claims, $secret, 'HS256');
    }
    catch (\Exception $e) {
      $this->getLogger('dronenav_rms')->error(
        'RMS authorization token generation failed.'
      );

      throw new ServiceUnavailableHttpException(
        NULL,
        'RMS authorization is unavailable.'
      );
    }

    return new JsonResponse(
      [
        'token' => $token,
        'expires_in' => $ttl,
        'base_url' => $base_url,
      ],
      200,
      [
        'Cache-Control' => 'private, no-store',
      ]
    );

  }

  /**
   * Returns the descriptive Flight Plan name for a Flight Execution.
   */
  public function flightPlanName(
    string $flight_execution_id
  ): JsonResponse {

    $aviator_id = $this->resolveSubscriptionScope();

    $execution_service = \Drupal::service(
      'dronenav_flight_plan.flight_execution'
    );

    if ($aviator_id !== NULL) {
      $result = $execution_service->getFlightExecution(
        $flight_execution_id
      );

      if (
        !$result['success'] ||
        ($result['data']['aviator_id'] ?? NULL) !== $aviator_id
      ) {
        throw new AccessDeniedHttpException();
      }
    }

    $status_service = \Drupal::service(
      'dronenav_flight_plan.flight_status_update'
    );

    $flight_plan = $status_service->loadFlightPlanByExecutionId(
      $flight_execution_id
    );

    $name = NULL;

    if (
      $flight_plan &&
      $flight_plan->access('view', $this->currentUser())
    ) {
      $name = $flight_plan->label();
    }

    return new JsonResponse(
      [
        'flight_plan_name' => $name,
      ],
      200,
      [
        'Cache-Control' => 'private, no-store',
      ]
    );

  }

}
