<?php

namespace Drupal\dronenav_aircraft\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\dronenav_aircraft\Service\AircraftApi;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AircraftPeripheralForm extends FormBase {

  protected AircraftApi $aircraftApi;

  public function __construct(AircraftApi $aircraft_api) {
    $this->aircraftApi = $aircraft_api;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dronenav_aircraft.api')
    );
  }

  public function getFormId() {
    return 'dronenav_aircraft_peripheral_form';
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

    $peripheral = [];

    if ($peripheral_id) {
      $peripheral = $this->aircraftApi->getAircraftPeripheral(
        $aircraft_id,
        $peripheral_id
      );

      if (empty($peripheral['aircraft_peripheral_id'])) {
        throw new NotFoundHttpException();
      }
    }

    $form_state->set('aircraft_id', $aircraft_id);
    $form_state->set('peripheral_id', $peripheral_id);

    $form['aircraft_name'] = [
      '#type' => 'item',
      '#title' => $this->t('Aircraft'),
      '#plain_text' => $aircraft['aircraft_name'],
    ];

    $form['peripheral_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Peripheral Name'),
      '#default_value' => $peripheral['peripheral_name'] ?? '',
      '#maxlength' => 150,
      '#required' => TRUE,
    ];

    $result = $this->aircraftApi->getPeripheralProfiles();

    if (isset($result['error']) || !isset($result['profiles'])) {
      $this->messenger()->addError(
        $this->t('Unable to retrieve peripheral profiles.')
      );

      return $form;
    }

    $profiles = [];

    foreach ($result['profiles'] as $profile) {
      $profiles[$profile['profile_id']][$profile['profile_version']]
        = $profile;
    }

    if (empty($profiles)) {
      $this->messenger()->addError(
        $this->t('No peripheral profiles are available.')
      );

      return $form;
    }

    $profile_options = [];

    foreach ($profiles as $id => $versions) {
      $profile_options[$id] = $id;
    }

    $input = $form_state->getUserInput();

    $profile_id = $input['profile_configuration']['profile_id']
      ?? $peripheral['profile_id']
      ?? array_key_first($profiles);

    if (!isset($profiles[$profile_id])) {
      $profile_id = array_key_first($profiles);
    }

    $version_options = [];

    foreach ($profiles[$profile_id] as $version => $profile) {
      $version_options[$version] = $version;
    }

    $profile_version =
      $input['profile_configuration']['profile_version']
      ?? $peripheral['profile_version']
      ?? array_key_first($version_options);

    if (!isset($version_options[$profile_version])) {
      $profile_version = array_key_first($version_options);

      $input['profile_configuration']['profile_version']
        = $profile_version;
    }

    $selection = [$profile_id, $profile_version];

    $previous_selection = $form_state->get(
      'profile_selection'
    );

    if ($previous_selection !== NULL
      && $previous_selection !== $selection) {

      unset(
        $input['profile_configuration']['installation_parameters']
      );

      $form_state->unsetValue([
        'profile_configuration',
        'installation_parameters',
      ]);
    }

    $form_state->setUserInput($input);
    $form_state->set('profile_selection', $selection);

    $form['profile_configuration'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => [
        'id' => 'peripheral-profile-configuration',
      ],
    ];

    $form['profile_configuration']['profile_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Peripheral Profile'),
      '#options' => $profile_options,
      '#default_value' => $profile_id,
      '#required' => TRUE,
      '#limit_validation_errors' => [],
      '#ajax' => [
        'callback' => '::refreshProfileConfiguration',
        'wrapper' => 'peripheral-profile-configuration',
      ],
    ];

    $form['profile_configuration']['profile_version'] = [
      '#type' => 'select',
      '#title' => $this->t('Profile Version'),
      '#options' => $version_options,
      '#default_value' => $profile_version,
      '#required' => TRUE,
      '#limit_validation_errors' => [],
      '#ajax' => [
        'callback' => '::refreshProfileConfiguration',
        'wrapper' => 'peripheral-profile-configuration',
      ],
    ];

    $definitions =
      $profiles[$profile_id][$profile_version]['installation_parameters']
      ?? [];

    $form_state->set('installation_definitions', $definitions);

    $existing_parameters = [];

    if (($peripheral['profile_id'] ?? NULL) === $profile_id
      && ($peripheral['profile_version'] ?? NULL) === $profile_version) {

      $existing_parameters =
        $peripheral['installation_parameters'] ?? [];
    }

    $form['profile_configuration']['installation_parameters'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Installation Parameters'),
    ];

    foreach ($definitions as $name => $definition) {

      $value = $existing_parameters[$name]
        ?? $definition['default']
        ?? NULL;

      $form['profile_configuration']['installation_parameters'][$name]
        = $this->buildParameterElement(
          $name,
          $definition,
          $value
        );
    }

    $form['safety_critical'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Safety Critical'),
      '#default_value' => $peripheral['safety_critical'] ?? FALSE,
    ];

    $form['operational_status'] = [
      '#type' => 'select',
      '#title' => $this->t('Operational Status'),
      '#options' => [
        'active' => $this->t('Active'),
        'inactive' => $this->t('Inactive'),
      ],
      '#default_value' =>
        $peripheral['operational_status'] ?? 'inactive',
      '#required' => TRUE,
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save Peripheral'),
      '#button_type' => 'primary',
    ];

    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute(
        'dronenav_aircraft.edit',
        ['aircraft_id' => $aircraft_id]
      ),
      '#attributes' => [
        'class' => ['button'],
      ],
    ];

    return $form;
  }

  /**
   * Refreshes the selected profile configuration.
   */
  public function refreshProfileConfiguration(
    array &$form,
    FormStateInterface $form_state
  ): array {

    return $form['profile_configuration'];
  }

  /**
   * Builds an installation parameter form element.
   */
  protected function buildParameterElement(
    string $name,
    array $definition,
    mixed $value
  ): array {

    $element = [
      '#title' => ucwords(str_replace('_', ' ', $name)),
      '#required' => $definition['required'] ?? FALSE,
      '#default_value' => $value,
    ];

    switch ($definition['type']) {

      case 'integer':
      case 'number':
        $element['#type'] = 'number';

        $element['#step'] =
          $definition['type'] === 'integer' ? 1 : 'any';

        if (isset($definition['minimum'])) {
          $element['#min'] =
            $definition['type'] === 'integer'
              ? ceil($definition['minimum'])
              : $definition['minimum'];
        }

        if (isset($definition['maximum'])) {
          $element['#max'] =
            $definition['type'] === 'integer'
              ? floor($definition['maximum'])
              : $definition['maximum'];
        }

        break;

      case 'boolean':
        $element['#type'] = 'select';

        $element['#options'] = [
          '1' => $this->t('Yes'),
          '0' => $this->t('No'),
        ];

        $element['#empty_option'] = $this->t('- Select -');
        $element['#empty_value'] = '';

        $element['#default_value'] = $value === NULL
          ? ''
          : ($value ? '1' : '0');

        break;

      case 'string':
        $element['#type'] = 'textfield';
        break;

      default:
        throw new \UnexpectedValueException(
          'Unsupported installation parameter type.'
        );
    }

    return $element;
  }

  /**
   * Validates the peripheral configuration.
   */
  public function validateForm(
    array &$form,
    FormStateInterface $form_state
  ) {

    $trigger = $form_state->getTriggeringElement();

    if (isset($trigger['#ajax'])) {
      $form_state->setRebuild(TRUE);
      return;
    }

    $configuration = $form_state->getValue(
      'profile_configuration'
    );

    $definitions = $form_state->get(
      'installation_definitions'
    ) ?? [];

    $parameters = [];

    foreach ($definitions as $name => $definition) {

      $value = $configuration['installation_parameters'][$name]
        ?? NULL;

      $element_name =
        'profile_configuration][installation_parameters]['
        . $name;

      if ($value === NULL || $value === '') {

        if ($definition['required'] ?? FALSE) {
          $form_state->setErrorByName(
            $element_name,
            $this->t('@name is required.', [
              '@name' => $name,
            ])
          );
        }

        continue;
      }

      switch ($definition['type']) {

        case 'integer':
          $integer = filter_var(
            $value,
            FILTER_VALIDATE_INT
          );

          if ($integer === FALSE) {
            $form_state->setErrorByName(
              $element_name,
              $this->t('Enter a valid integer.')
            );

            continue 2;
          }

          $parameters[$name] = $integer;
          break;

        case 'number':
          if (!is_numeric($value)
            || !is_finite((float) $value)) {

            $form_state->setErrorByName(
              $element_name,
              $this->t('Enter a valid number.')
            );

            continue 2;
          }

          $parameters[$name] = (float) $value;
          break;

        case 'boolean':
          if (!in_array((string) $value, ['0', '1'], TRUE)) {
            $form_state->setErrorByName(
              $element_name,
              $this->t('Select Yes or No.')
            );

            continue 2;
          }

          $parameters[$name] = (string) $value === '1';
          break;

        case 'string':
          $parameters[$name] = (string) $value;
          break;
      }
    }

    $form_state->set(
      'validated_installation_parameters',
      $parameters
    );
  }

  /**
   * Saves the aircraft peripheral configuration.
   */
  public function submitForm(
    array &$form,
    FormStateInterface $form_state
  ) {

    $aircraft_id = $form_state->get('aircraft_id');
    $peripheral_id = $form_state->get('peripheral_id');

    $configuration = $form_state->getValue(
      'profile_configuration'
    );

    $parameters = $form_state->get(
      'validated_installation_parameters'
    ) ?? [];

    $data = [
      'peripheral_name' =>
        trim($form_state->getValue('peripheral_name')),
      'profile_id' => $configuration['profile_id'],
      'profile_version' => $configuration['profile_version'],
      'installation_parameters' => (object) $parameters,
      'safety_critical' =>
        (bool) $form_state->getValue('safety_critical'),
      'operational_status' =>
        $form_state->getValue('operational_status'),
    ];

    $username = $this->currentUser()->getAccountName();

    if ($peripheral_id) {

      $data['updated_by'] = $username;

      $result = $this->aircraftApi->updateAircraftPeripheral(
        $aircraft_id,
        $peripheral_id,
        $data
      );

      $expected_status = 'updated';
    }
    else {

      $data['created_by'] = $username;

      $result = $this->aircraftApi->createAircraftPeripheral(
        $aircraft_id,
        $data
      );

      $expected_status = 'created';
    }

    if (($result['status'] ?? '') !== $expected_status) {

      $this->messenger()->addError(
        $result['error'] ?? $this->t(
          'Unable to save aircraft peripheral.'
        )
      );

      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus(
      $this->t('Aircraft peripheral saved.')
    );

    $form_state->setRedirect(
      'dronenav_aircraft.edit',
      ['aircraft_id' => $aircraft_id]
    );
  }

}
