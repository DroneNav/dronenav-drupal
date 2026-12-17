<?php

namespace Drupal\dronenav_aircraft\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\dronenav_aircraft\Service\AircraftApi;
use Drupal\dronenav_aircraft\Service\AircraftPeripheralDeletionPolicy;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AircraftPeripheralDeleteForm extends ConfirmFormBase {

  protected AircraftApi $aircraftApi;
  protected AircraftPeripheralDeletionPolicy $deletionPolicy;

  protected string $aircraftId;
  protected string $peripheralId;
  protected string $peripheralName;

  public function __construct(
    AircraftApi $aircraft_api,
    AircraftPeripheralDeletionPolicy $deletion_policy
  ) {
    $this->aircraftApi = $aircraft_api;
    $this->deletionPolicy = $deletion_policy;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dronenav_aircraft.api'),
      $container->get('dronenav_aircraft.peripheral_deletion_policy')
    );
  }

  public function getFormId() {
    return 'dronenav_aircraft_peripheral_delete_form';
  }

  public function getQuestion() {
    return $this->t(
      'Delete aircraft peripheral %name?',
      ['%name' => $this->peripheralName]
    );
  }

  public function getDescription() {
    return $this->t('This action cannot be undone.');
  }

  public function getConfirmText() {
    return $this->t('Delete');
  }

  public function getCancelUrl() {
    return Url::fromRoute(
      'dronenav_aircraft.edit',
      ['aircraft_id' => $this->aircraftId]
    );
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    $aircraft_id = NULL,
    $peripheral_id = NULL
  ): array {

    $aircraft = $this->aircraftApi->getAircraft($aircraft_id);

    if (empty($aircraft['aircraft_id'])) {
      throw new NotFoundHttpException();
    }

    $peripheral = $this->aircraftApi->getAircraftPeripheral(
      $aircraft_id,
      $peripheral_id
    );

    if (empty($peripheral['aircraft_peripheral_id'])) {
      throw new NotFoundHttpException();
    }

    if (!$this->deletionPolicy->canDelete(
      $aircraft['aviator_id'] ?? ''
    )) {
      throw new AccessDeniedHttpException(
        'Aircraft peripheral deletion is prohibited.'
      );
    }

    $this->aircraftId = $aircraft_id;
    $this->peripheralId = $peripheral_id;
    $this->peripheralName = $peripheral['peripheral_name'];

    $form_state->set('aircraft_id', $aircraft_id);
    $form_state->set('peripheral_id', $peripheral_id);

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state
  ) {

    $aircraft_id = $form_state->get('aircraft_id');
    $peripheral_id = $form_state->get('peripheral_id');

    $aircraft = $this->aircraftApi->getAircraft($aircraft_id);

    if (!$this->deletionPolicy->canDelete(
      $aircraft['aviator_id'] ?? ''
    )) {
      $this->messenger()->addError(
        $this->t('Aircraft peripheral deletion is prohibited.')
      );

      $form_state->setRedirect(
        'dronenav_aircraft.edit',
        ['aircraft_id' => $aircraft_id]
      );

      return;
    }

    $result = $this->aircraftApi->deleteAircraftPeripheral(
      $aircraft_id,
      $peripheral_id
    );

    if (($result['status'] ?? '') === 'deleted') {
      $this->messenger()->addStatus(
        $this->t('Aircraft peripheral deleted.')
      );
    }
    else {
      $this->messenger()->addError(
        $result['error'] ?? $this->t(
          'Unable to delete aircraft peripheral.'
        )
      );
    }

    $form_state->setRedirect(
      'dronenav_aircraft.edit',
      ['aircraft_id' => $aircraft_id]
    );
  }

}
