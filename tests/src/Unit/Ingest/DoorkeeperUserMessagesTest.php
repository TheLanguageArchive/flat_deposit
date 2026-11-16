<?php

declare(strict_types=1);

namespace Drupal\Tests\flat_deposit\Unit\Ingest;

use Drupal\Tests\UnitTestCase;

/**
 * Tests extraction of curated DoorKeeper user-log messages.
 *
 * @group flat_deposit
 */
final class DoorkeeperUserMessagesTest extends UnitTestCase {

  /**
   * Ensures technical log entries and stack traces are excluded.
   */
  public function testOnlyCuratedErrorsAreReturned(): void {
    require_once dirname(__DIR__, 4) . '/Helpers/IngestService/Doorkeeper.php';
    $xml = simplexml_load_string(<<<'XML'
<result status="failed" xmlns:log4j="http://jakarta.apache.org/log4j/">
  <log4j:event logger="nl.mpi.tla.flat.deposit.action.FITS" level="ERROR">
    <log4j:message>Technical path /var/private/file.txt</log4j:message>
    <log4j:throwable>stack trace</log4j:throwable>
  </log4j:event>
  <log4j:event logger="nl.mpi.tla.flat.deposit.user.metadata" level="ERROR">
    <log4j:message>Metadata problem in Actors &gt; Actor &gt; Role (value: "speakerx"): value is not allowed.</log4j:message>
  </log4j:event>
  <log4j:event logger="nl.mpi.tla.flat.deposit.user.file" level="ERROR">
    <log4j:message>The file "notes.txt" was not accepted: its encoding should be UTF-8.</log4j:message>
  </log4j:event>
</result>
XML);

    $this->assertNotFalse($xml);
    $this->assertSame([
      'Metadata: Metadata problem in Actors > Actor > Role (value: "speakerx"): value is not allowed.',
      'File: The file "notes.txt" was not accepted: its encoding should be UTF-8.',
    ], \Doorkeeper::userMessagesFromXml($xml));
  }

  /**
   * Ensures old DoorKeeper responses get a safe generic fallback.
   */
  public function testLegacyResponseGetsFallback(): void {
    require_once dirname(__DIR__, 4) . '/Helpers/IngestService/Doorkeeper.php';
    $xml = simplexml_load_string('<result status="failed"><event>raw error</event></result>');

    $this->assertNotFalse($xml);
    $this->assertSame([
      'System: The bundle could not be processed. Please try again. If the problem continues, contact support.',
    ], \Doorkeeper::userMessagesFromXml($xml));
  }

  /**
   * The user-facing support reference must identify the staged SIP directory.
   */
  public function testRunReferenceUsesStagedSipId(): void {
    require_once dirname(__DIR__, 4) . '/Helpers/IngestService/Doorkeeper.php';
    $xml = simplexml_load_string(<<<'XML'
<result status="failed" xmlns:log4j="http://jakarta.apache.org/log4j/">
  <log4j:event logger="nl.mpi.tla.flat.deposit.user.system" level="ERROR">
    <log4j:message>Contact support and mention reference SIP_ade6cc87-31bc-4c4a-b49e-7e5720438e62.</log4j:message>
  </log4j:event>
</result>
XML);

    $this->assertNotFalse($xml);
    $this->assertSame([
      'System: Contact support and mention reference Bundle_6ab587d34a55f.',
    ], \Doorkeeper::userMessagesFromXml($xml, 'Bundle_6ab587d34a55f'));
  }

}
