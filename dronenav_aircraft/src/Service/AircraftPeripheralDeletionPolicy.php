<?php

namespace Drupal\dronenav_aircraft\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;

class AircraftPeripheralDeletionPolicy {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected LoggerInterface $logger;

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    LoggerInterface $logger
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger;
  }

  public function canDelete(string $aviator_id): bool {
    if (empty($aviator_id)) {
      return FALSE;
    }

    try {
      $storage = $this->entityTypeManager->getStorage('node');

      $aviator_nids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'aviator')
        ->condition('field_aviator_id', $aviator_id)
        ->execute();

      if (count($aviator_nids) !== 1) {
        return FALSE;
      }

      $aviator_nid = reset($aviator_nids);

      $flight_plan_nids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'working_flight_plan')
        ->condition('field_aviator.target_id', $aviator_nid)
        ->range(0, 1)
        ->execute();

      return empty($flight_plan_nids);
    }
    catch (\Exception $e) {
      $this->logger->error(
        'Unable to determine peripheral deletion eligibility for Aviator @id: @message',
        [
          '@id' => $aviator_id,
          '@message' => $e->getMessage(),
        ]
      );

      return FALSE;
    }
  }

}
