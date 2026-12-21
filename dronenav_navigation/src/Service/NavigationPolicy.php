<?php

namespace Drupal\dronenav_navigation\Service;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Resolves role-based navigation policies.
 *
 * Navigation policy is independent of Drupal security permissions.
 */
class NavigationPolicy {

  protected array $policies;
  protected array $common_routes;
  protected array $common_urls;

  public function __construct(ModuleExtensionList $module_list) {
    $path = $module_list->getPath('dronenav_navigation');
    $configuration = Yaml::parseFile(
      $path . '/navigation.policy.yml'
    );

    $this->policies = $configuration['roles'] ?? [];
    $this->common_routes =
      $configuration['common']['allowed_routes'] ?? [];

    $this->common_urls =
      $configuration['common']['allowed_urls'] ?? [];
  }

  /**
   * Resolves the effective navigation policy for an account.
   */
  public function resolve(AccountInterface $account): array {
    $matched = FALSE;
    $allowed_routes = $this->common_routes;
    $landing_route = NULL;

    $account_roles = $account->getRoles();

    foreach ($this->policies as $role => $policy) {
      if (!in_array($role, $account_roles, TRUE)) {
        continue;
      }

      $matched = TRUE;

      if (!empty($policy['unrestricted'])) {
        return [
          'unrestricted' => TRUE,
          'allowed_routes' => [],
          'landing_route' => NULL,
        ];
      }

      $allowed_routes = array_merge(
        $allowed_routes,
        $policy['allowed_routes'] ?? []
      );

      if ($landing_route === NULL) {
        $landing_route = $policy['landing_route'] ?? NULL;
      }
    }

    return [
      'unrestricted' => !$matched,
      'allowed_routes' => array_values(
        array_unique($allowed_routes)
      ),
      'landing_route' => $landing_route,
    ];
  }

  /**
   * Determines whether a route is permitted by navigation policy.
   *
   * This method does not determine Drupal access permissions.
   */
  public function isRouteAllowed(
    AccountInterface $account,
    string $route_name
  ): bool {
    $policy = $this->resolve($account);

    if ($policy['unrestricted']) {
      return TRUE;
    }

    foreach ($policy['allowed_routes'] as $pattern) {
      if ($pattern === $route_name) {
        return TRUE;
      }

      if (str_ends_with($pattern, '*')) {
        $prefix = substr($pattern, 0, -1);

        if (str_starts_with($route_name, $prefix)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Determines whether an external URL is permitted by navigation policy.
   */
  public function isExternalUrlAllowed(
    AccountInterface $account,
    string $url
  ): bool {
    $policy = $this->resolve($account);

    if ($policy['unrestricted']) {
      return TRUE;
    }

    return in_array($url, $this->common_urls, TRUE);
  }

}
