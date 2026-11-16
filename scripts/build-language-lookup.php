<?php

use EasyRdf\Graph;

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

if ($argc < 4 || $argc > 5) {
  fwrite(STDERR, "Usage: php build-language-lookup.php CODE_TABLE.tab NAME_INDEX.tab GLOTTOLOG.ttl.gz [vendor/autoload.php]\n");
  exit(2);
}

/**
 * Reads a SIL UTF-8 table, checking the column names before using the file.
 */
function readSilTable(string $file, array $required): Generator {
  $handle = fopen($file, 'rb');
  if ($handle === FALSE) {
    throw new RuntimeException("Cannot open $file");
  }
  try {
    $header = fgetcsv($handle, separator: "\t", escape: '');
    if (!$header || array_diff($required, $header)) {
      throw new RuntimeException("Unexpected SIL table header in $file");
    }
    while (($row = fgetcsv($handle, separator: "\t", escape: '')) !== FALSE) {
      if ($row === [NULL]) {
        continue;
      }
      if (count($row) !== count($header)) {
        throw new RuntimeException("Invalid SIL table row in $file");
      }
      yield array_combine($header, $row);
    }
  }
  finally {
    fclose($handle);
  }
}

/**
 * Yields preferred and alternate labels linked to an explicit ISO 639-3 code.
 */
function readGlottologLabels(string $file): Generator {
  $compressed = file_get_contents($file);
  $turtle = $compressed === FALSE ? FALSE : gzdecode($compressed);
  if ($turtle === FALSE) {
    throw new RuntimeException("Cannot read the compressed Glottolog export $file");
  }
  // The official export serializes one subject per blank-line-separated
  // block. Parse individually to keep memory use bounded.
  $blocks = preg_split('/\R\R+/', $turtle);
  $prefixes = array_shift($blocks);
  // Glottolog 5.3 emits geo1 predicates without declaring the prefix.
  if (!str_contains($prefixes, '@prefix geo1:')) {
    $prefixes .= "\n@prefix geo1: <http://www.w3.org/2003/01/geo/wgs84_pos#> .";
  }
  $iso_property = 'http://lexvo.org/ontology#iso639P3PCode';
  foreach ($blocks as $block) {
    if (!str_contains($block, 'lexvo:iso639P3PCode')) {
      continue;
    }
    $graph = new Graph();
    $graph->parse($prefixes . "\n" . $block, 'turtle', 'https://glottolog.org/');
    foreach ($graph->resourcesMatching($iso_property) as $resource) {
      $code = (string) $resource->getLiteral('<' . $iso_property . '>');
      foreach (['prefLabel', 'altLabel'] as $property) {
        foreach ($resource->allLiterals('<http://www.w3.org/2004/02/skos/core#' . $property . '>') as $literal) {
          if ($literal->getLang() !== 'x-clld') {
            yield [$code, (string) $literal];
          }
        }
      }
    }
  }
}

try {
  $autoload = $argv[4] ?? dirname(__DIR__, 5) . '/vendor/autoload.php';
  if (!is_readable($autoload)) {
    throw new RuntimeException('Pass the path to the Drupal vendor/autoload.php file.');
  }
  require $autoload;
  $languages = [];
  foreach (readSilTable($argv[1], ['Id', 'Ref_Name', 'Part1']) as $row) {
    $id = $row['Id'];
    if (!preg_match('/^[a-z]{3}$/D', $id) || trim($row['Ref_Name']) === '' || isset($languages[$id])) {
      throw new RuntimeException("Invalid or duplicate ISO code: $id");
    }
    $languages[$id] = ['alpha_3' => $id, 'name' => $row['Ref_Name'], 'aliases' => []];
    if ($row['Part1'] !== '') {
      $languages[$id]['alpha_2'] = $row['Part1'];
    }
  }
  if (count($languages) < 7000) {
    throw new RuntimeException('The ISO table appears incomplete.');
  }

  foreach (readSilTable($argv[2], ['Id', 'Print_Name', 'Inverted_Name']) as $row) {
    if (isset($languages[$row['Id']])) {
      array_push($languages[$row['Id']]['aliases'], $row['Print_Name'], $row['Inverted_Name']);
    }
  }
  $glottolog_codes = [];
  foreach (readGlottologLabels($argv[3]) as [$code, $label]) {
    if (isset($languages[$code])) {
      $languages[$code]['aliases'][] = $label;
      $glottolog_codes[$code] = TRUE;
    }
  }
  if (count($glottolog_codes) < 6000) {
    throw new RuntimeException('The Glottolog export appears incomplete.');
  }

  ksort($languages);
  $alias_count = 0;
  foreach ($languages as &$row) {
    $canonical = mb_strtolower(trim($row['name']));
    $aliases = array_unique(array_map(static fn ($name) => mb_strtolower(trim($name)), $row['aliases']));
    $row['aliases'] = array_values(array_diff($aliases, ['', $canonical]));
    sort($row['aliases'], SORT_STRING);
    $alias_count += count($row['aliases']);
  }
  unset($row);

  $output = dirname(__DIR__) . '/data/language-lookup.php';
  $temporary = tempnam(dirname($output), '.language-lookup-');
  if ($temporary === FALSE) {
    throw new RuntimeException('Cannot create a temporary language lookup file.');
  }
  try {
    $source = "<?php\n\n// ISO 639-3 codes and reference names: https://iso639-3.sil.org/\n"
      . "// Additional search aliases: Glottolog, https://glottolog.org/ (CC BY 4.0).\n"
      . 'return ' . var_export(array_values($languages), TRUE) . ";\n";
    if (file_put_contents($temporary, $source) !== strlen($source) || !chmod($temporary, 0644) || !rename($temporary, $output)) {
      throw new RuntimeException("Cannot install $output");
    }
  }
  finally {
    if (is_file($temporary)) {
      unlink($temporary);
    }
  }
  printf("Generated %d active ISO codes with %d search aliases (%d codes mapped by Glottolog).\n", count($languages), $alias_count, count($glottolog_codes));
}
catch (Throwable $e) {
  fwrite(STDERR, $e->getMessage() . "\n");
  exit(1);
}
