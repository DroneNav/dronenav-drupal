<?php

namespace Drupal\dronenav_api\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\dronenav_api\Service\DroneNavApiGatewayService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;


/**
 * Provides Drupal gateway endpoints for DroneNav Sites.
 */
final class SiteGatewayController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly DroneNavApiGatewayService $gateway,
  ) {}

  /**
   * Creates the controller from Drupal's service container.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dronenav_api.gateway')
    );
  }

  /**
   * Returns all Sites from the DroneNav API.
   */
  public function list(): JsonResponse {
    $result = $this->gateway->getSites();

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
      ], $result['status']);
    }

    /*
     * Preserve the Flask API response shape for the React application.
     */
    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Returns one Site from the DroneNav API.
   */
  public function get(string $site_id): JsonResponse {
    $result = $this->gateway->getSite($site_id);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Returns Site Package from the DroneNav API.
   */
  public function getPackage(string $site_id): JsonResponse {
    $result = $this->gateway->getSitePackage($site_id);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Returns residential destinations for a Site from the DroneNav API.
   */
public function getResidentialDestinations(Request $request): JsonResponse {
  $site_id = $request->query->get('site_id');

  if (!is_string($site_id) || $site_id === '') {
    return new JsonResponse([
      'success' => FALSE,
      'message' => 'Missing site_id query parameter.',
    ], 400);
  }

  $result = $this->gateway->getResidentialDestinations($site_id);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Creates a Site.
   */
  public function createSite(Request $request): JsonResponse {

    $payload = json_decode(
      $request->getContent(),
      TRUE
    );

    if (!is_array($payload)) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => 'Invalid JSON request.',
      ], 400);
    }

    $result = $this->gateway->createSite($payload);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
        'data' => $result['data'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Updates a Site.
   */
  public function updateSite(string $site_id, Request $request): JsonResponse {

    $payload = json_decode(
      $request->getContent(),
      TRUE
    );

    if (!is_array($payload)) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => 'Invalid JSON request.',
      ], 400);
    }

    $result = $this->gateway->updateSite($site_id, $payload);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
        'data' => $result['data'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Deletes one Site from the DroneNav API.
   */
  public function delete(string $site_id): JsonResponse {
    $result = $this->gateway->deleteSite($site_id);

    if (!$result['success']) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $result['message'],
      ], $result['status']);
    }

    return new JsonResponse(
      $result['data'],
      $result['status']
    );
  }

  /**
   * Returns coordinates for a city, state, and optional ZIP code.
   */
  public function geocode(Request $request): JsonResponse {
    $city = trim($request->query->get('city', ''));
    $state = trim($request->query->get('state', ''));
    $zip = trim($request->query->get('zip', ''));

    if ($city === '' || $state === '') {
      return new JsonResponse([
        'success' => FALSE,
        'message' => 'City and state are required.',
      ], 400);
    }

    $address = $city . ', ' . $state;

    if ($zip !== '') {
      $address .= ' ' . $zip;
    }

    $address .= ', USA';

    try {
      $result = \Drupal::service('geocoder')->geocode(
        $address,
        ['nominatim']
      );

      if (!$result || $result->isEmpty()) {
        return new JsonResponse([
          'success' => FALSE,
          'message' => 'Location not found.',
        ], 404);
      }

      $coordinates = $result->first()->getCoordinates();

      return new JsonResponse([
        'latitude' => $coordinates->getLatitude(),
        'longitude' => $coordinates->getLongitude(),
      ]);
    }
    catch (\Exception $e) {
      \Drupal::logger('dronenav_api')->error(
        'Geocoding failed: @message',
        ['@message' => $e->getMessage()]
      );

      return new JsonResponse([
        'success' => FALSE,
        'message' => 'Geocoding service unavailable.',
      ], 503);
    }
  }


}

