<?php

// Run with: php tests/regression/cmdi-date-roundtrip.php
$module = dirname(__DIR__, 2);
require $module . '/Helpers/CMDI/FormBuilder/class.FormField.inc';
require $module . '/src/Cmdi/Creator/CmdiComponent.php';
require $module . '/src/Cmdi/Creator/CmdiLeaf.php';

$template = simplexml_load_file($module . '/Helpers/CMDI/FormTemplates/MPI_Bundle.xml');
$date = $template->xpath('//item[@id="field_04"]')[0];
$xml = new SimpleXMLElement('<MPI_Bundle/>');
(new \Drupal\flat_deposit\Cmdi\Creator\CmdiLeaf())->setCmdiComponent($xml, $date, ['field_04' => ['2024-02-09']]);
$field = new FormField($date, (string) $xml->Date, TRUE);
$field->setFormField();
$result = $field->getFormField();
if ((string) $xml->Date !== '2024-02-09' || $result['#type'] !== 'date' || $result['#default_value'] !== '2024-02-09') {
    throw new RuntimeException('MPI_Bundle creation date did not survive save and form reload.');
}
echo "MPI_Bundle creation date round trip passed.\n";
