# Durable ingest deployment and recovery

Stop ingest workers while deploying module code, then run `drush updatedb -y`
and `drush cache:rebuild`.

Use Drupal's database queue for `flat_deposit_bundle_ingest`. If overriding
queue backends in settings.php, set both keys explicitly:

```php
$settings['queue_service_flat_deposit_bundle_ingest'] = 'queue.database';
$settings['queue_reliable_service_flat_deposit_bundle_ingest'] = 'queue.database';
```

Run a supervised, bounded worker invocation, for example:

```sh
drush queue:run flat_deposit_bundle_ingest --time-limit=300 --lease-time=3600
```

Schedule another invocation when it exits. Use one ingest worker initially.
The time limit bounds when the worker takes another job, not a currently running
file copy or external request; set a process runtime/resource limit appropriate
to the largest SIP. Drupal cron is a fallback, not the preferred large-job runner.
The database queue, bundle status, and durable state are committed together before
HTTP acceptance. Duplicate deliveries compare a random job ID and phase.
SIP identity is saved before DoorKeeper submission; uncertain submissions are
polled rather than sent again. Dashboard status polling and
`drush flat-deposit:reconcile` (host cron, `run-drupal-background-job.sh
ingest-reconcile`) finalize the result. A job enters `needs_review` only after
five consecutive failed status checks spanning at least 30 minutes, so a
DoorKeeper restart does not stop a running archive.

A job that fails before anything reaches DoorKeeper (CMDI or file problems, a
refused freeze move, a missing parent) and was rolled back cleanly becomes an
ordinary failed bundle: the depositor re-opens and retries it. Only failures
that were not rolled back (staged files still frozen or missing, unexpected
exceptions) or whose DoorKeeper outcome is uncertain enter `needs_review`.
While a job is unsettled (queued, running, finalizing or `needs_review`) the
bundle cannot be edited or deleted.

List unsettled jobs, and collection/metadata submissions that outlasted their
form request, with `drush flat-deposit:jobs`. Recover a `needs_review` job with
`drush flat-deposit:clear-review ID`. It checks DoorKeeper and the staged
files, shows the planned action and asks for confirmation. It refuses while
DoorKeeper still runs the SIP, when an archive may have succeeded, or when
staged files are missing. `--resume` polls a submitted SIP again, so a
succeeded archive is finalized normally. `--force` is only for cases you have
verified in DoorKeeper, Fedora and the staging area yourself.

Collection creation/update and archived-bundle metadata updates wait at most 30
seconds for DoorKeeper inside the form request. If DoorKeeper is still busy, the
form reports that the submission is still processing; the reconcile command
later writes a dashboard report. Until then a resubmission for the same
collection name or object is refused, to prevent duplicates.

Inspect a recovery record with:

```sh
drush php:eval 'print_r(\Drupal::service("flat_deposit.ingest_job_store")->get("flat_deposit.doorkeeper_job.ID"));'
```

Job records use a dedicated database key/value collection, bypassing State API
caching so queue acceptance and job state share the same database transaction.
`needs_review` blocks another checkout of that bundle: prefer
`drush flat-deposit:clear-review ID` over the manual steps below. When working
by hand, first inspect the recorded SIP in DoorKeeper/Fedora and the
staging/freeze files. Never blindly resubmit an
uncertain external request. For a known submitted SIP that can be polled,
restore its state phase to `submitted` and refresh the dashboard. For a confirmed
unsubmitted job, restore its staging files/status, then delete only that bundle's
job record with
`drush php:eval '\Drupal::service("flat_deposit.ingest_job_store")->delete("flat_deposit.doorkeeper_job.ID");'` and retry through
the normal validation/archive action. Interrupted finalization requires checking
reports, bundle status, and the archived object before taking either action.

Test restart before dispatch, during preparation, after submission, and during
finalization on a non-production instance. Queued work should resume; uncertain side effects
must enter recovery or continue polling the original SIP, never dispatch twice.
