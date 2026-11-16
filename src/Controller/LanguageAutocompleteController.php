<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Component\Utility\Html;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Serves language suggestions for the linked CMDI textfields. */
final class LanguageAutocompleteController {

  public function suggest(Request $request, string $field): JsonResponse {
    $query = $request->query->all()['q'] ?? '';
    if (!is_string($query) || strlen($query) > 200) {
      return new JsonResponse([]);
    }
    $term = mb_strtolower(trim($query));
    $explicit_code = str_starts_with($term, 'iso639-3:');
    $term = preg_replace('/^iso639-3:\s*/', '', $term);
    if (mb_strlen($term) < 2) {
      return new JsonResponse([]);
    }

    $data_dir = dirname(__DIR__, 2) . '/data';
    $lookup = $data_dir . '/language-lookup.php';
    // Source-only installations can still offer the Debian suggestions until
    // the locally generated SIL and Glottolog lookup is installed.
    $languages = is_readable($lookup)
      ? require $lookup
      : json_decode(file_get_contents($data_dir . '/iso-codes/iso_639-3.json'), TRUE, 512, JSON_THROW_ON_ERROR)['639-3'];
    $matches = [[], [], [], [], [], []];
    foreach ($languages as $language) {
      $name = $language['name'];
      $id = $language['alpha_3'];
      if ($explicit_code && !str_starts_with($id, $term)) {
        continue;
      }
      $canonical = mb_strtolower($name);
      $aliases = $language['aliases'] ?? [];
      if (isset($language['inverted_name'])) {
        $aliases[] = mb_strtolower($language['inverted_name']);
      }
      $code_match = $term === $id || $term === ($language['alpha_2'] ?? NULL);
      if ($code_match && ($field === 'code' || $explicit_code)) {
        $rank = 0;
      }
      elseif ($term === $canonical) {
        $rank = 1;
      }
      elseif (in_array($term, $aliases, TRUE)) {
        $rank = 2;
      }
      elseif ($code_match) {
        $rank = 3;
      }
      elseif (str_starts_with($id, $term) || str_starts_with($canonical, $term)) {
        $rank = 4;
      }
      elseif (str_contains($canonical, $term) || str_contains(implode("\n", $aliases), $term)) {
        $rank = 5;
      }
      else {
        continue;
      }
      if (count($matches[$rank]) >= 15) {
        continue;
      }

      $code = 'ISO639-3:' . $id;
      $matches[$rank][] = [
        'value' => $field === 'code' ? $code : $name,
        'label' => Html::escape($name . ' (' . $id . ')'),
        'name' => $name,
        'code' => $code,
      ];
    }
    return new JsonResponse(array_slice(array_merge(...$matches), 0, 15));
  }

}
