<?php
/**
 * Repairs only the previously diagnosed, unsubmitted validation job for bundle 13.
 * Dry run by default. Run with FLAT_RECOVERY_APPLY=1 after deploying the fix.
 * This does not move files or submit a SIP; retry validation through the UI.
 */
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Drupal\flat_deposit\Helper\FlatUtils;

if ((new ReflectionMethod(FlatUtils::class, 'getChildrenTitles'))->getNumberOfParameters() < 2) {
    throw new RuntimeException('Deploy the update-name validation fix before recovering this bundle.');
}
$key = 'flat_deposit.doorkeeper_job.13';
$lock = Drupal::lock();
if (!$lock->acquire($key . '.dispatch', 3600.0)) {
    throw new RuntimeException('Bundle 13 has an active worker. Recovery refused.');
}
try {
    $store = Drupal::service('flat_deposit.ingest_job_store');
    $job = $store->get($key, []);
    if (($job['job_id'] ?? '') !== '10d30173956dba83832d85a8cb488544'
        || (int) ($job['bundle_id'] ?? 0) !== 13
        || ($job['phase'] ?? '') !== 'needs_review'
        || ($job['validate_only'] ?? NULL) !== TRUE
        || ($job['sip_id'] ?? NULL) !== ''
        || ($job['recovery_reason'] ?? '') !== 'Unable to move bundle data to freeze') {
        throw new RuntimeException('The job no longer matches the diagnosed unsubmitted failure. Recovery refused.');
    }
    $storage = Drupal::entityTypeManager()->getStorage('flat_bundle');
    $storage->resetCache([13]);
    $bundle = $storage->load(13);
    $source = 'nextcloud://admin/files/test_update';
    if (!$bundle
        || $bundle->get('flat_type')->value !== 'update'
        || $bundle->get('flat_bundle_status')->value !== 'failed'
        || (string) $bundle->get('flat_fid')->value !== 'lat_12345_3b3d563e_87bd_4f7a_be87_5185394766f4'
        || (int) $bundle->get('flat_parent')->target_id !== 987819
        || !$bundle->get('flat_parent')->entity
        || !$bundle->get('flat_location')->isEmpty()
        || $bundle->get('flat_original_path')->value !== $source
        || !is_dir($source) || !is_readable($source)
        || file_exists('freeze://data/13')) {
        throw new RuntimeException('Bundle fields or staged files no longer match the diagnosed failure. Recovery refused.');
    }
    // Use the deployed validation, including conflicts with any other sibling.
    FlatBundleHelper::validate_naming($bundle);
    if (getenv('FLAT_RECOVERY_APPLY') !== '1') {
        print "DRY RUN: would restore bundle 13 flat_location to $source and clear only its unsubmitted failed job.\n";
        return;
    }
    $transaction = Drupal::database()->startTransaction();
    try {
        $bundle->set('flat_location', $source)->save();
        $store->delete($key);
    }
    catch (Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
    }
    unset($transaction);
    print "Recovered bundle 13. Its files, removed-resource selections and failed status are preserved. Retry validation through the normal UI.\n";
}
finally {
    $lock->release($key . '.dispatch');
}
