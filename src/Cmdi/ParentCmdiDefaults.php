<?php

namespace Drupal\flat_deposit\Cmdi;

use DOMElement;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\node\NodeInterface;
use SimpleXMLElement;

/** Reads the direct collection parent's defaults for new MPI metadata. */
final class ParentCmdiDefaults {

  public static function load(?NodeInterface $parent, string $profile): ?SimpleXMLElement {
    if (!in_array($profile, ['MPI_Collection', 'MPI_Bundle'], TRUE) || !$parent || !$parent->access('view')) {
      return NULL;
    }

    $xml = FlatUtils::getCmdiFile($parent->id());
    if (!$xml) {
      return NULL;
    }
    $cmdi = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return $cmdi === FALSE ? NULL : $cmdi;
  }

  /** Projects the parent's MPI Collection data onto the target template. */
  public static function project(?SimpleXMLElement $cmdi, SimpleXMLElement $template): ?\CmdiHandler {
    if ($cmdi === NULL || !in_array((string) $template->header->template_name, ['MPI_Collection', 'MPI_Bundle'], TRUE)) {
      return NULL;
    }

    // Match the local names so the defaults also work for CMDI files with
    // explicit namespace prefixes or a separate component namespace.
    $profile = $cmdi->xpath('./*[local-name()="Header"]/*[local-name()="MdProfile"]')[0] ?? NULL;
    $source = $cmdi->xpath('./*[local-name()="Components"]/*[local-name()="MPI_Collection"]')[0] ?? NULL;
    if ($cmdi->getName() !== 'CMD' || trim((string) $profile) !== 'clarin.eu:cr1:p_1475136016239' || $source === NULL) {
      return NULL;
    }

    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');
    $defaults = new \CmdiHandler('<defaults/>');
    self::copyFields($source, $template->items, dom_import_simplexml($defaults));
    return $defaults;
  }

  private static function copyFields(SimpleXMLElement $source, SimpleXMLElement $items, DOMElement $target): void {
    foreach ($items->item as $item) {
      if ((string) $item['inherited'] !== 'true' || (string) $item['id'] === 'title_field') {
        continue;
      }

      $name = (string) $item['name'];
      foreach ($source->xpath('./*[local-name()="' . $name . '"]') as $value) {
        $child = $target->ownerDocument->createElement($name);
        if ((string) $item['type'] === 'Composite') {
          self::copyFields($value, $item, $child);
        }
        elseif (trim((string) $value) !== '') {
          $child->textContent = (string) $value;
        }
        if ($child->hasChildNodes()) {
          $target->appendChild($child);
        }
      }
    }
  }

}
