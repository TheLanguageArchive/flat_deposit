<?php
/** Verify deletion-only SIP metadata with the actual Bundle and CMDI classes. */
class Drupal {
  public static function moduleHandler() {
    return new class {
      public function loadInclude($module, $extension, $path) {
        if (str_ends_with($path, 'SIP')) require_once dirname(__DIR__, 2) . '/Helpers/IngestService/SIP.php';
        if (str_ends_with($path, 'class.CmdiHandler')) require_once dirname(__DIR__, 2) . '/Helpers/CMDI/class.CmdiHandler.inc';
      }
    };
  }
}
function ddm(...$args) {}
require dirname(__DIR__, 2) . '/src/Helper/FlatBundleHelper.php';
require dirname(__DIR__, 2) . '/Helpers/IngestService/Bundle.php';
class DeletionPipeline extends Bundle {
  public function __construct($node, $target) { $this->node = $node; $this->cmdiTarget = $target; }
  public function logging($message) {}
}
$source = <<<'XML'
<cmd:CMD xmlns:cmd="http://www.clarin.eu/cmd/" CMDVersion="1.1">
  <cmd:Header><cmd:MdProfile>clarin.eu:cr1:p_1475136016242</cmd:MdProfile><cmd:MdSelfLink>hdl:123/test</cmd:MdSelfLink></cmd:Header>
  <cmd:Resources><cmd:ResourceProxyList>
    <cmd:ResourceProxy id="d1"><cmd:ResourceType>Resource</cmd:ResourceType><cmd:ResourceRef>hdl:123/delete</cmd:ResourceRef></cmd:ResourceProxy>
    <cmd:ResourceProxy id="d2"><cmd:ResourceType>Resource</cmd:ResourceType><cmd:ResourceRef>hdl:123/keep</cmd:ResourceRef></cmd:ResourceProxy>
  </cmd:ResourceProxyList></cmd:Resources>
  <cmd:Components><cmd:Bundle><cmd:Resource ref="d1"/><cmd:Resource ref="d2"/></cmd:Bundle></cmd:Components>
</cmd:CMD>
XML;
$target = tempnam(sys_get_temp_dir(), 'flat-delete-only-cmdi-');
file_put_contents($target, $source);
$node = new class {
  public function hasField($name) { return TRUE; }
  public function get($name) {
    return (object) ['value' => match ($name) {
      'flat_type' => 'update', 'flat_cmdi_option' => 'import', 'flat_deleted_resources' => 'd1',
      'flat_fid' => 'lat_bundle', 'flat_location' => '', 'flat_original_path' => '',
      default => NULL,
    }];
  }
};
try {
  if (!(new DeletionPipeline($node, $target))->addResourcesToCmdi()) throw new RuntimeException('SIP CMDI update failed');
  $result = CmdiHandler::simplexml_load_cmdi_file($target);
  if ($result->xpath('//cmd:ResourceProxy[@id="d1"]') || $result->xpath('//cmd:Resource[@ref="d1"]')) {
    throw new RuntimeException('Deleted resource still present in SIP');
  }
  if (count($result->xpath('//cmd:ResourceProxy')) !== 1 || count($result->xpath('//cmd:Resource[@ref="d2"]')) !== 1
    || (string) $result->xpath('//cmd:ResourceProxy[@id="d2"]/cmd:ResourceRef')[0] !== 'hdl:123/keep'
    || (string) $result->xpath('//cmd:MdSelfLink')[0] !== 'hdl:123/test') {
    throw new RuntimeException('Deletion-only update changed retained files or bundle identity');
  }
  if ($node->get('flat_deleted_resources')->value !== 'd1') throw new RuntimeException('Staging deletion intent changed');
  echo "PASS: folderless SIP removes selected resource/component and retains other files and bundle identity\n";
}
finally { unlink($target); }
