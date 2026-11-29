<?php

namespace Drupal\dronenav_survey_workbench\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\BareHtmlPageRendererInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;


class WorkbenchController extends ControllerBase {

  protected BareHtmlPageRendererInterface $bareHtmlPageRenderer;


  public function __construct(
    BareHtmlPageRendererInterface $bare_html_page_renderer
  ) {
    $this->bareHtmlPageRenderer = $bare_html_page_renderer;
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bare_html_page_renderer')
    );
  }

  public function dashboard(): array {
    return [
      '#markup' => '<p>DroneNav Survey Workbench dashboard placeholder.</p>',
    ];
  }

  public function surveyMap(int $nid): array {
    $survey = $this->entityTypeManager()
      ->getStorage('node')
      ->load($nid);

    if (!$survey || $survey->bundle() !== 'working_overlay_survey') {
      throw $this->createNotFoundException();
    }

    if (!$survey->hasField('field_overlay') || $survey->get('field_overlay')->isEmpty()) {
      return [
        '#markup' => '<p>No overlay is assigned to this survey.</p>',
      ];
    }

    $overlay = $survey->get('field_overlay')->entity;

    if (!$overlay || !$overlay->hasField('field_overlay_uuid') || $overlay->get('field_overlay_uuid')->isEmpty()) {
      return [
        '#markup' => '<p>The assigned overlay is missing its DroneNav UUID.</p>',
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'root',
        'data-mode' => 'survey_readonly',
        'data-overlay-type' => $overlay->bundle(),
        'data-overlay-uuid' => $overlay->get('field_overlay_uuid')->value,
        'data-site-id' => $overlay->bundle() === 'site'
          ? $overlay->get('field_overlay_uuid')->value
          : ($overlay->hasField('field_parent_site_id') && !$overlay->get('field_parent_site_id')->isEmpty()
            ? $overlay->get('field_parent_site_id')->value
            : ''),
        'style' => 'height: 700px; width: 100%;',
      ],
      '#attached' => [
        'library' => [
          'dronenav_survey_workbench/react_map',
        ],
      ],
    ];
  }

  public function surveySummaryMap(int $nid): array {
    $surveySummary = $this->entityTypeManager()
      ->getStorage('node')
      ->load($nid);

    if (!$surveySummary || $surveySummary->bundle() !== 'working_site_survey_summary') {
      throw $this->createNotFoundException();
    }

    if (!$surveySummary->hasField('field_overlay_surveys') || $surveySummary->get('field_overlay_surveys')->isEmpty()) {
      return [
        '#markup' => '<p>No overlays are assigned to this summary report.</p>',
      ];
    }

    $overlaySurveys = $surveySummary->get('field_overlay_surveys')->referencedEntities();

    $siteOverlay = NULL;

    foreach ($overlaySurveys as $overlaySurvey) {
      if (!$overlaySurvey instanceof \Drupal\node\Entity\Node) {
        continue;
      }

      if ($overlaySurvey->bundle() !== 'working_overlay_survey') {
        continue;
      }

      if (!$overlaySurvey->hasField('field_overlay') || $overlaySurvey->get('field_overlay')->isEmpty()) {
        continue;
      }

      $overlay = $overlaySurvey->get('field_overlay')->entity;

      if ($overlay instanceof \Drupal\node\Entity\Node && $overlay->bundle() === 'site') {
        $siteOverlay = $overlay;
        break;
      }
    }

    if (!$siteOverlay) {
      return [
        '#markup' => '<p>No site overlay is assigned to this summary report.</p>',
      ];
    }

    if (!$siteOverlay->hasField('field_overlay_uuid') || $siteOverlay->get('field_overlay_uuid')->isEmpty()) {
      return [
        '#markup' => '<p>The assigned site overlay is missing its DroneNav UUID.</p>',
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'root',
        'data-mode' => 'site_readonly',
        'data-site-id' => $siteOverlay->get('field_overlay_uuid')->value,
        'style' => 'height: 700px; width: 100%;',
      ],
      '#attached' => [
        'library' => [
          'dronenav_survey_workbench/react_map',
        ],
      ],
    ];
  }

  public function reactMapTest() {
    return [
      '#type' => 'container',
      '#attributes' => [
        'style' => 'height: 700px; width: 100%;',
      ],
      'map' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'root',
          'data-mode' => 'survey_readonly',
          'data-overlay-type' => 'route',
          'data-overlay-uuid' => '019eadd9-906b-7ca6-8965-48954549afcf',
          'style' => 'height: 700px; width: 100%;',
        ],
      ],
      '#attached' => [
        'library' => [
          'dronenav_survey_workbench/react_map',
        ],
      ],
    ];
  }

  /**
   * Displays the full Surveyor React application.
   */
  public function surveyorApp() {
    $content = [
      '#theme' => 'surveyor_app',
      '#attached' => [
        'library' => [
          'dronenav_survey_workbench/react_map',
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];



    return $this->bareHtmlPageRenderer->renderBarePage(
      $content,
      'Overlay Editor',
      'page'
    );
  }

  /**
   * Displays the Traffic Management Network in a standalone page.
   */
  public function trafficNetwork() {
    $content = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'root',
        'data-mode' => 'network3d',
        'style' => 'position: fixed; inset: 0; width: 100vw; height: 100vh; overflow: hidden; background: #000; z-index: 1000;',
      ],
      '#attached' => [
        'library' => [
          'dronenav_survey_workbench/react_map',
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];

    return $this->bareHtmlPageRenderer->renderBarePage(
      $content,
      'Traffic Management Network',
      'page'
    );
  }


}

