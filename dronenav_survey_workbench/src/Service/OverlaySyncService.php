<?php

namespace Drupal\dronenav_survey_workbench\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\Entity\Node;
use GuzzleHttp\ClientInterface;

class OverlaySyncService {

  private const API_BASE = 'https://api.dronenav.org/api';

  protected EntityTypeManagerInterface $entityTypeManager;
  protected ClientInterface $httpClient;
  protected SurveyWorkbenchContextService $context;

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    ClientInterface $http_client,
    SurveyWorkbenchContextService $context
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->httpClient = $http_client;
    $this->context = $context;
  }

  public function syncOverlays(): array {
    $created = 0;
    $updated = 0;
    $skipped = 0;
    $surveys_created = 0;
    $summaries_created = 0;
    $overlay_reviews_created = 0;
    $site_reviews_created = 0;
    $deletion_counts = [
      'overlay_proxies_deleted' => 0,
      'surveys_deleted' => 0,
      'summaries_deleted' => 0,
      'overlay_reviews_deleted' => 0,
      'site_reviews_deleted' => 0,
      'summaries_invalidated' => 0,
    ];

    $overlays = [];

    $sites = $this->getOverlayCollection('/sites', 'sites');
    $zones = $this->getOverlayCollection('/zones', 'zones');
    $droneports = $this->getOverlayCollection('/droneports', 'droneports');
    $routes = $this->getOverlayCollection('/routes', 'routes');
    $obstacles = $this->getOverlayCollection('/obstacles', 'obstacles');

    foreach ($sites as $site) {
      if (empty($site['site_id']) || empty($site['site_name'])) {
        $skipped++;
        continue;
      }

      $overlays[] = [
        'type' => 'site',
        'uuid' => $site['site_id'],
        'title' => $site['site_name'],
        'authority_id' => $site['authority_id'] ?? NULL,
      ];
    }

    foreach ($zones as $zone) {
      if (empty($zone['zone_id']) || empty($zone['zone_name'])) {
        $skipped++;
        continue;
      }

      $overlays[] = [
        'type' => 'zone',
        'uuid' => $zone['zone_id'],
        'title' => $zone['zone_name'],
        'parent_site_id' => $zone['site_id'],
      ];
    }

    foreach ($droneports as $droneport) {
      if (empty($droneport['droneport_id']) || empty($droneport['droneport_name'])) {
        $skipped++;
        continue;
      }

      $overlays[] = [
        'type' => 'droneport',
        'uuid' => $droneport['droneport_id'],
        'title' => $droneport['droneport_name'],
        'parent_site_id' => $droneport['site_id'],
      ];
    }

    foreach ($routes as $route) {
      if (empty($route['route_id']) || empty($route['route_name'])) {
        $skipped++;
        continue;
      }

      $overlays[] = [
        'type' => 'route',
        'uuid' => $route['route_id'],
        'title' => $route['route_name'],
        'origin_site_id' => $route['origin_site_id'] ?? NULL,
        'destination_site_id' => $route['destination_site_id'] ?? NULL,
      ];
    }

    foreach ($obstacles as $obstacle) {
      if (empty($obstacle['obstacle_id']) || empty($obstacle['obstacle_name'])) {
        $skipped++;
        continue;
      }

      if (empty($obstacle['site_id'])) {
        $association = $this->associateObstacleSite($obstacle['obstacle_id']);

        if (array_key_exists('site_id', $association)) {
          $obstacle['site_id'] = $association['site_id'];
        }
      }

      $overlays[] = [
        'type' => 'obstacle',
        'uuid' => $obstacle['obstacle_id'],
        'title' => $obstacle['obstacle_name'],
        'parent_site_id' => $obstacle['site_id'] ?? NULL,
      ];
    }

    if ($skipped === 0) {
      $obsolete = $this->findObsoleteOverlayNodes($overlays);
      $this->deleteObsoleteOverlayProxies($obsolete, $deletion_counts);

      foreach ($obsolete as $node) {
        \Drupal::logger('dronenav_survey_workbench')->notice(
          'Obsolete overlay: @type | @title | @uuid | NID: @nid',
          [
            '@type' => $node->bundle(),
            '@title' => $node->label(),
            '@uuid' => $node->get('field_overlay_uuid')->value,
            '@nid' => $node->id(),
          ]
        );
      }
    }

    foreach ($overlays as $overlay) {
      if (empty($overlay['type']) || empty($overlay['uuid']) || empty($overlay['title'])) {
       \Drupal::logger('dronenav_survey_workbench')->warning(
           'Skipped overlay: @overlay',
           ['@overlay' => print_r($overlay, TRUE)]
        );
        $skipped++;
        continue;
      }

      $bundle = $overlay['type'];

      if (!in_array($bundle, ['site', 'zone', 'route', 'droneport', 'obstacle'], TRUE)) {
        $skipped++;
        continue;
      }

      $existing = $this->findOverlayNode($bundle, $overlay['uuid']);

      if ($existing) {
        $existing->setTitle($overlay['title']);

        if ($existing->hasField('field_overlay_last_synced')) {
          $existing->set('field_overlay_last_synced', date('Y-m-d\TH:i:s'));
        }

        if ($existing->hasField('field_parent_site_id')) {
          $existing->set('field_parent_site_id', $overlay['parent_site_id'] ?? NULL);
        }

        if (
          $bundle === 'site' &&
          $existing->hasField('field_authority_id')
        ) {
          $existing->set(
            'field_authority_id',
            $overlay['authority_id'] ?? NULL
          );
        }

        if ($bundle === 'route') {
          $origin_site = !empty($overlay['origin_site_id'])
            ? $this->findOverlayNode('site', $overlay['origin_site_id'])
            : NULL;

          $destination_site = !empty($overlay['destination_site_id'])
            ? $this->findOverlayNode('site', $overlay['destination_site_id'])
            : NULL;

          if ($origin_site && $existing->hasField('field_site_a')) {
            $existing->set('field_site_a', ['target_id' => $origin_site->id()]);
          }

          if ($destination_site && $existing->hasField('field_site_b')) {
            $existing->set('field_site_b', ['target_id' => $destination_site->id()]);
          }
        }

        $existing->save();
        $updated++;

        if ($this->ensureWorkingSurvey($existing)) {
          $surveys_created++;
        }

        $survey = $this->findWorkingSurveyForOverlay($existing);
        if ($survey && $this->ensureWorkingOverlayReview($survey)) {
          $overlay_reviews_created++;
        }

        if ($bundle === 'site' && $this->ensureWorkingSurveySummary($existing)) {
          $summaries_created++;
        }

        if ($bundle === 'site') {
          $site_survey = $this->findWorkingSurveyForOverlay($existing);
          $summary = $site_survey ? $this->findWorkingSurveySummaryForSiteSurvey($site_survey) : NULL;

          if ($summary && $this->ensureWorkingSiteReview($summary)) {
            $site_reviews_created++;
          }
        }
      }
      else {
        $node = Node::create([
          'type' => $bundle,
          'title' => $overlay['title'],
          'field_overlay_uuid' => $overlay['uuid'],
          'status' => 1,
        ]);

        if ($node->hasField('field_overlay_last_synced')) {
          $node->set('field_overlay_last_synced', date('Y-m-d\TH:i:s'));
        }

        if ($node->hasField('field_parent_site_id')) {
          $node->set('field_parent_site_id', $overlay['parent_site_id'] ?? NULL);
        }

        if (
          $bundle === 'site' &&
          $node->hasField('field_authority_id')
        ) {
          $node->set(
            'field_authority_id',
            $overlay['authority_id'] ?? NULL
          );
        }

        if ($bundle === 'route') {
          $origin_site = !empty($overlay['origin_site_id'])
            ? $this->findOverlayNode('site', $overlay['origin_site_id'])
            : NULL;

          $destination_site = !empty($overlay['destination_site_id'])
            ? $this->findOverlayNode('site', $overlay['destination_site_id'])
            : NULL;

          if ($origin_site && $node->hasField('field_site_a')) {
            $node->set('field_site_a', ['target_id' => $origin_site->id()]);
          }

          if ($destination_site && $node->hasField('field_site_b')) {
            $node->set('field_site_b', ['target_id' => $destination_site->id()]);
          }
        }

        $node->save();
        $created++;

        if ($this->ensureWorkingSurvey($node)) {
          $surveys_created++;
        }

        $survey = $this->findWorkingSurveyForOverlay($node);
        if ($survey && $this->ensureWorkingOverlayReview($survey)) {
          $overlay_reviews_created++;
        }

        if ($bundle === 'site' && $this->ensureWorkingSurveySummary($node)) {
          $summaries_created++;
        }

        if ($bundle === 'site') {
          $site_survey = $this->findWorkingSurveyForOverlay($node);
          $summary = $site_survey ? $this->findWorkingSurveySummaryForSiteSurvey($site_survey) : NULL;

          if ($summary && $this->ensureWorkingSiteReview($summary)) {
            $site_reviews_created++;
          }
        }
      }
    }

    return [
      'created' => $created,
      'updated' => $updated,
      'skipped' => $skipped,
      'surveys_created' => $surveys_created,
      'summaries_created' => $summaries_created,
      'overlay_reviews_created' => $overlay_reviews_created,
      'site_reviews_created' => $site_reviews_created,
      ...$deletion_counts,
    ];
  }

  protected function ensureWorkingSurvey(Node $overlay): bool {
    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_overlay_survey')
      ->condition('field_overlay.target_id', $overlay->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (!empty($ids)) {
      return FALSE;
    }

    $authority_nid = $this->context->getHomeAuthorityNodeId();

    if (!$authority_nid) {
      throw new \RuntimeException('Cannot create survey without a Home Authority.');
    }

    $survey = Node::create([
      'type' => 'working_overlay_survey',
      'title' => $overlay->label(),
      'status' => 0,
      'field_overlay' => [
        'target_id' => $overlay->id(),
      ],
      'field_authority' => [
        'target_id' => $authority_nid,
      ],
    ]);

    $survey->save();

    return TRUE;
  }

  protected function ensureWorkingSurveySummary(Node $site_overlay): bool {
    if ($site_overlay->bundle() !== 'site') {
      return FALSE;
    }

    if (!$site_overlay->hasField('field_overlay_uuid') || $site_overlay->get('field_overlay_uuid')->isEmpty()) {
      return FALSE;
    }

    $site_survey = $this->findWorkingSurveyForOverlay($site_overlay);

    if (!$site_survey) {
      return FALSE;
    }

    $site_uuid = $site_overlay->get('field_overlay_uuid')->value;
    $package = $this->getOverlaysFromApi('/sites/' . $site_uuid . '/package');

    $target_ids = [];

    // Site survey first.
    $target_ids[] = ['target_id' => $site_survey->id()];

    foreach (($package['zones'] ?? []) as $zone) {
      if (!empty($zone['zone_id'])) {
        $proxy = $this->findOverlayNode('zone', $zone['zone_id']);
        $survey = $proxy ? $this->findWorkingSurveyForOverlay($proxy) : NULL;

        if ($survey) {
          $target_ids[] = ['target_id' => $survey->id()];
        }
      }
    }

    foreach (($package['droneports'] ?? []) as $droneport) {
      if (!empty($droneport['droneport_id'])) {
        $proxy = $this->findOverlayNode('droneport', $droneport['droneport_id']);
        $survey = $proxy ? $this->findWorkingSurveyForOverlay($proxy) : NULL;

        if ($survey) {
          $target_ids[] = ['target_id' => $survey->id()];
        }
      }
    }

    foreach (($package['routes'] ?? []) as $route) {
      if (!empty($route['route_id'])) {
        $proxy = $this->findOverlayNode('route', $route['route_id']);
        $survey = $proxy ? $this->findWorkingSurveyForOverlay($proxy) : NULL;

        if ($survey) {
          $target_ids[] = ['target_id' => $survey->id()];
        }
      }
    }

    foreach (($package['obstacles'] ?? []) as $obstacle) {
      if (!empty($obstacle['obstacle_id'])) {
        $proxy = $this->findOverlayNode('obstacle', $obstacle['obstacle_id']);
        $survey = $proxy ? $this->findWorkingSurveyForOverlay($proxy) : NULL;

        if ($survey) {
          $target_ids[] = ['target_id' => $survey->id()];
        }
      }
    }

    if ($site_survey->get('field_authority')->isEmpty()) {
      throw new \RuntimeException('Site survey is missing its Authority reference.');
    }

    $authority_nid = $site_survey->get('field_authority')->target_id;

    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_site_survey_summary')
      ->condition('field_overlay_surveys.target_id', $site_survey->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (!empty($ids)) {
      $summary = $storage->load(reset($ids));

      if ($summary && $summary->isPublished()) {
        return FALSE;
      }

      if ($summary && $summary->hasField('field_site')) {
        $summary->set('field_site', [
          'target_id' => $site_overlay->id(),
        ]);
      }

      if ($summary && $summary->hasField('field_authority')) {
        $summary->set('field_authority', [
          'target_id' => $authority_nid,
        ]);
      }

      if ($summary && $summary->hasField('field_overlay_surveys')) {
        $summary->set('field_overlay_surveys', $target_ids);
        $summary->save();
      }

      return FALSE;
    }

    $summary = Node::create([
      'type' => 'working_site_survey_summary',
      'title' => $site_overlay->label(),
      'status' => 0,
      'field_site' => [
        'target_id' => $site_overlay->id(),
      ],
      'field_authority' => [
        'target_id' => $authority_nid,
      ],
      'field_overlay_surveys' => $target_ids,
    ]);

    $summary->save();

    return TRUE;
  }

  protected function findWorkingSurveyForOverlay(Node $overlay): ?Node {
    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_overlay_survey')
      ->condition('field_overlay.target_id', $overlay->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    return empty($ids) ? NULL : $storage->load(reset($ids));
  }

  protected function findOverlayNode(string $bundle, string $uuid): ?Node {
    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', $bundle)
      ->condition('field_overlay_uuid', $uuid)
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (empty($ids)) {
      return NULL;
    }

    return $storage->load(reset($ids));
  }

  protected function findObsoleteOverlayNodes(array $overlays): array {
    $storage = $this->entityTypeManager->getStorage('node');

    $active_uuids = [];

    foreach ($overlays as $overlay) {
      $active_uuids[$overlay['type']][$overlay['uuid']] = TRUE;
    }

    $ids = $storage->getQuery()
      ->condition('type', [
        'site',
        'zone',
        'droneport',
        'route',
        'obstacle',
      ], 'IN')
      ->exists('field_overlay_uuid')
      ->accessCheck(FALSE)
      ->execute();

    $obsolete = [];

    foreach ($storage->loadMultiple($ids) as $node) {
      $bundle = $node->bundle();
      $uuid = $node->get('field_overlay_uuid')->value;

      if (!isset($active_uuids[$bundle][$uuid])) {
        $obsolete[] = $node;
      }
    }

    return $obsolete;
  }

  protected function removeSurveyFromSummary(
    Node $summary,
    Node $survey,
    array &$deletion_counts
  ): void {
    $target_ids = [];

    foreach ($summary->get('field_overlay_surveys') as $reference) {
      if ((int) $reference->target_id !== (int) $survey->id()) {
        $target_ids[] = [
          'target_id' => $reference->target_id,
        ];
      }
    }

    $summary->set('field_overlay_surveys', $target_ids);

    $was_published = $summary->isPublished();

    if ($was_published) {
      $fields_to_clear = [
        'field_submission_date',
        'field_submitted_by',
        'field_prepared_date',
        'field_prepared_by',
      ];

      foreach ($fields_to_clear as $field_name) {
        if ($summary->hasField($field_name)) {
          $summary->set($field_name, NULL);
        }
      }

      $summary->setUnpublished();
    }

    $summary->save();

    if ($was_published) {
      $deletion_counts['summaries_invalidated']++;
    }
  }

  protected function deleteSurveySummary(
    Node $summary,
    array &$deletion_counts
  ): void {
    $storage = $this->entityTypeManager->getStorage('node');

    $review_ids = $storage->getQuery()
      ->condition('type', 'working_site_operational_review')
      ->condition('field_site_survey_summary.target_id', $summary->id())
      ->accessCheck(FALSE)
      ->execute();

    if (!empty($review_ids)) {
      $reviews = $storage->loadMultiple($review_ids);
      $storage->delete($reviews);

      $deletion_counts['site_reviews_deleted'] += count($reviews);
    }

    $summary->delete();

    $deletion_counts['summaries_deleted']++;
  }

  protected function deleteOverlaySurvey(
    Node $survey,
    array &$deletion_counts
  ): void {
    $storage = $this->entityTypeManager->getStorage('node');

    $summary_ids = $storage->getQuery()
      ->condition('type', 'working_site_survey_summary')
      ->condition('field_overlay_surveys.target_id', $survey->id())
      ->accessCheck(FALSE)
      ->execute();

    foreach ($storage->loadMultiple($summary_ids) as $summary) {
      $this->removeSurveyFromSummary($summary, $survey, $deletion_counts);
    }

    $review_ids = $storage->getQuery()
      ->condition('type', 'working_overlay_review')
      ->condition('field_survey.target_id', $survey->id())
      ->accessCheck(FALSE)
      ->execute();

    if (!empty($review_ids)) {
      $reviews = $storage->loadMultiple($review_ids);
      $storage->delete($reviews);

      $deletion_counts['overlay_reviews_deleted'] += count($reviews);
    }

    $survey->delete();

    $deletion_counts['surveys_deleted']++;
  }

  protected function deleteOverlayProxy(
    Node $overlay,
    array &$deletion_counts
  ): void {
    $storage = $this->entityTypeManager->getStorage('node');

    if ($overlay->bundle() === 'site') {
      $this->clearRouteSiteReferences($overlay);

      $summary_ids = $storage->getQuery()
        ->condition('type', 'working_site_survey_summary')
        ->condition('field_site.target_id', $overlay->id())
        ->accessCheck(FALSE)
        ->execute();

      foreach ($storage->loadMultiple($summary_ids) as $summary) {
        $this->deleteSurveySummary($summary, $deletion_counts);
      }
    }

    $survey_ids = $storage->getQuery()
      ->condition('type', 'working_overlay_survey')
      ->condition('field_overlay.target_id', $overlay->id())
      ->accessCheck(FALSE)
      ->execute();

    foreach ($storage->loadMultiple($survey_ids) as $survey) {
      $this->deleteOverlaySurvey($survey, $deletion_counts);
    }

    $overlay->delete();

    $deletion_counts['overlay_proxies_deleted']++;
  }

  protected function clearRouteSiteReferences(Node $site): void {
    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()
      ->condition('type', 'route')
      ->accessCheck(FALSE);

    $conditions = $query->orConditionGroup()
      ->condition('field_site_a.target_id', $site->id())
      ->condition('field_site_b.target_id', $site->id());

    $route_ids = $query
      ->condition($conditions)
      ->execute();

    foreach ($storage->loadMultiple($route_ids) as $route) {
      foreach (['field_site_a', 'field_site_b'] as $field_name) {
        if (
          (int) $route->get($field_name)->target_id === (int) $site->id()
        ) {
          $route->set($field_name, NULL);
        }
      }

      $route->save();
    }
  }

  protected function deleteObsoleteOverlayProxies(
    array $obsolete,
    array &$deletion_counts
  ): void {
    if (empty($obsolete)) {
      return;
    }

    $transaction = \Drupal::database()->startTransaction();
    $original_counts = $deletion_counts;

    try {
      foreach ($obsolete as $overlay) {
        $this->deleteOverlayProxy($overlay, $deletion_counts);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();

      $deletion_counts = $original_counts;

      \Drupal::logger('dronenav_survey_workbench')->error(
        'Overlay proxy deletion failed: @message',
        ['@message' => $e->getMessage()]
      );

      throw $e;
    }
  }

  protected function getOverlaysFromApi(string $path): array {
    try {
      $response = $this->httpClient->get(self::API_BASE . $path, [
        'timeout' => 15,
        'verify' => FALSE,
      ]);

      $data = json_decode(
        $response->getBody()->getContents(),
        TRUE,
        512,
        JSON_THROW_ON_ERROR
      );

      if (!is_array($data)) {
        throw new \RuntimeException('Invalid API response: ' . $path);
      }

      return $data;
    }
    catch (\Exception $e) {
      \Drupal::logger('dronenav_survey_workbench')->error(
        'Overlay sync API request failed for @path: @message',
        [
          '@path' => $path,
          '@message' => $e->getMessage(),
        ]
      );

      throw $e;
    }
  }

  protected function getOverlayCollection(string $path, string $key): array {
    $response = $this->getOverlaysFromApi($path);

    if (
      !array_key_exists($key, $response) ||
      !is_array($response[$key]) ||
      !array_is_list($response[$key])
    ) {
      throw new \RuntimeException(
        'Invalid overlay collection returned by ' . $path
      );
    }

    return $response[$key];
  }

  protected function associateObstacleSite(string $obstacle_id): array {
    try {
      $response = $this->httpClient->patch(
        self::API_BASE . '/obstacles/' . $obstacle_id . '/site-association',
        [
          'timeout' => 15,
          'verify' => FALSE,
        ]
      );

      return json_decode($response->getBody()->getContents(), TRUE) ?? [];
    }
    catch (\Exception $e) {
      \Drupal::logger('dronenav_survey_workbench')->error($e->getMessage());
      return [];
    }
  }

  protected function ensureWorkingOverlayReview(Node $survey): bool {
    if ($survey->bundle() !== 'working_overlay_survey') {
      return FALSE;
    }

    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_overlay_review')
      ->condition('field_survey.target_id', $survey->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (!empty($ids)) {
      return FALSE;
    }

    $review = Node::create([
      'type' => 'working_overlay_review',
      'title' => $survey->label(),
      'status' => 0,
      'field_operational_status' => 0,
      'field_survey' => [
        'target_id' => $survey->id(),
      ],
    ]);

    $review->set('field_review_status', ['target_id' => 'Pending']);

    $review->save();

    return TRUE;
  }

  protected function findWorkingSurveySummaryForSiteSurvey(Node $site_survey): ?Node {
    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_site_survey_summary')
      ->condition('field_overlay_surveys.target_id', $site_survey->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    return empty($ids) ? NULL : $storage->load(reset($ids));
  }

  protected function ensureWorkingSiteReview(Node $summary): bool {
    if ($summary->bundle() !== 'working_site_survey_summary') {
      return FALSE;
    }

    $storage = $this->entityTypeManager->getStorage('node');

    $ids = $storage->getQuery()
      ->condition('type', 'working_site_operational_review')
      ->condition('field_site_survey_summary.target_id', $summary->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (!empty($ids)) {
      return FALSE;
    }

    $review = Node::create([
      'type' => 'working_site_operational_review',
      'title' => $summary->label(),
      'status' => 0,
      'field_operational_status' => 0,
      'field_site_survey_summary' => [
        'target_id' => $summary->id(),
      ],
    ]);

    $review->save();

    return TRUE;
  }

}

