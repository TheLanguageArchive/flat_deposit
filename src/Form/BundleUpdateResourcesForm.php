<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\BundleUpdateResourcesForm.
 *
 * Port of the D7/D9 flat_bundle_update_cmdi_resources_form: lets a depositor
 * mark existing resources for removal from an update-flavour bundle before
 * archiving.
 *
 * Rendered as a block on the flat_bundle staging page when flat_type='update'.
 * Deletions are recorded on flat_deleted_resources. The staging CMDI remains
 * unchanged; Bundle::addResourcesToCmdi() applies the pending removals only to
 * the temporary SIP copy used for validation or archiving.
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\node\Entity\Node;

class BundleUpdateResourcesForm extends FormBase
{
    /** Request-local identifier and filename caches, including failed lookups. */
    private array $resourceNodes = [];
    private array $resourceFilenames = [];

    /**
     * {@inheritdoc}
     */
    public function getFormId()
    {
        return 'flat_bundle_update_resources_form';
    }

    public function buildForm(array $form, FormStateInterface $form_state, $flat_bundle = NULL)
    {
        $node = $flat_bundle instanceof FlatBundleInterface
            ? $flat_bundle
            : \Drupal::routeMatch()->getParameter('flat_bundle');
        if (!$node instanceof FlatBundleInterface) {
            return $form;
        }
        if ($node->id()) {
            $storage = \Drupal::entityTypeManager()->getStorage('flat_bundle');
            $storage->resetCache([$node->id()]);
            $node = $storage->load($node->id()) ?? $node;
        }
        if ($node->get('flat_type')->value !== 'update') {
            return $form;
        }

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');

        $form_state->set('flat_bundle_id', $node->id());
        $form['#prefix'] = '<div id="flat-bundle-update-resources-wrapper">';
        $form['#suffix'] = '</div>';
        $form['#attached']['library'][] = 'flat_deposit/bundle_update_resources';

        // Load the CMDI from the staging file entity so we can enumerate the
        // current ResourceProxy set (post any earlier delete submissions).
        $cmdiFileId = $node->hasField('flat_cmdi_file')
            ? $node->get('flat_cmdi_file')->target_id
            : NULL;
        if (!$cmdiFileId) {
            \Drupal::messenger()->addWarning($this->t('This update bundle has no attached CMDI; cannot list files.'));
            return $form;
        }
        $cmdiFile = File::load($cmdiFileId);
        if (!$cmdiFile) {
            \Drupal::messenger()->addWarning($this->t('The staging CMDI file for this bundle could not be loaded.'));
            return $form;
        }
        $cmdiPath = \Drupal::service('file_system')->realpath($cmdiFile->getFileUri());
        if (!$cmdiPath || !file_exists($cmdiPath)) {
            \Drupal::messenger()->addWarning($this->t('The staging CMDI file is missing on disk.'));
            return $form;
        }
        $cmdi = \CmdiHandler::simplexml_load_cmdi_file($cmdiPath);
        if (!$cmdi) {
            \Drupal::messenger()->addWarning($this->t('The staging CMDI file cannot be read as XML.'));
            return $form;
        }

        // Files the depositor has already placed in flat_location are additions
        // or replacements. When a staged file has the same filename as an
        // archived resource, the SIP update path reuses that resource id and
        // replaces the file rather than deleting/re-adding it.
        $newFiles = $this->getStagedFilenames($node);
        $savedAccess = json_decode((string) $node->get('flat_previous_version_access')->value, TRUE) ?: [];
        $pending_deletions = array_fill_keys(
            array_filter(explode(',', (string) $node->get('flat_deleted_resources')->value)),
            TRUE,
        );

        $rows = [];
        foreach ($cmdi->xpath('cmd:Resources/cmd:ResourceProxyList/cmd:ResourceProxy') ?: [] as $resource) {
            $resourceType = (string) ($resource->xpath('cmd:ResourceType')[0] ?? '');
            if ($resourceType === 'LandingPage') {
                continue;
            }
            $resourceId = (string) $resource->attributes()->id;
            if (isset($pending_deletions[$resourceId])) {
                continue;
            }

            $filename = $this->getResourceFilename($resource);
            $label = $filename ?: $this->getResourceFallbackLabel($resource, $resourceId);
            $alreadyReplacing = $filename !== '' && in_array($filename, $newFiles, TRUE);
            $resourceFid = $this->getResourceFid($resource);

            $rows[] = [
                'resource_id' => $resourceId,
                'label' => $label,
                'already_replacing' => $alreadyReplacing,
                'resource_fid' => $resourceFid,
            ];
        }

        // The default is a real frozen snapshot, not an implicit fallback to
        // whatever policy the current file happens to have later. Initialise
        // it as soon as a replacement is detected; the depositor only needs to
        // save when choosing the stricter alternative.
        $savedAccess = $this->ensureReplacementDefaults($node, $rows, $savedAccess);

        $removed_resources = array_replace(
            $this->getPersistedRemovedResources($node, $cmdi),
            $form_state->get('removed_resources') ?: [],
        );
        $savedAccess = $this->ensureDeletedDefaults($node, $removed_resources, $savedAccess);

        if (!$rows && !$removed_resources) {
            $form['empty'] = [
                '#markup' => '<p><i>' . $this->t('This bundle has no removable files.') . '</i></p>',
            ];
            return $form;
        }

        $status = $node->get('flat_bundle_status')->value;
        $editable = in_array($status, [FlatBundle::STATUS_OPEN, FlatBundle::STATUS_FAILED], TRUE);

        $form['table_container'] = [
            '#type' => 'table',
            '#header' => [
                'label'   => \Drupal\Core\Render\Markup::create('<button type="button" class="flat-deposit-table-sort" data-sort-column="0" aria-sort="ascending">' . $this->t('File') . '</button>'),
                'status'  => \Drupal\Core\Render\Markup::create('<button type="button" class="flat-deposit-table-sort" data-sort-column="1" aria-sort="none">' . $this->t('Status') . '</button>'),
                'previous_access' => Markup::create(
                    '<span class="flat-deposit-column-heading">' . $this->t('Previous version access') .
                    ' <button type="button" class="flat-deposit-access-help" aria-label="' . $this->t('Help about previous version access') . '" aria-haspopup="dialog" aria-controls="flat-deposit-previous-access-help">?</button></span>'
                ),
                'action'  => $this->t('Action'),
            ],
            '#tree' => TRUE,
            '#attributes' => [
                'class' => ['flat-deposit-update-resources-table'],
            ],
            '#prefix' => \Drupal\Core\Render\Markup::create(
                '<div class="card">' .
                '  <div class="card-title">' .
                '    <svg class="icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>' .
                '    ' . $this->t('Existing Files') .
                '  </div>' .
                '  <p class="description" style="margin-top:0; margin-bottom:12px;">' .
                $this->t('These files are already in the archived bundle. Remove files that are not needed in this update. Removed files will no longer be part of the bundle after archiving, but their persistent identifiers remain resolvable so external citations do not break.') .
                '  </p>' .
                '  <div class="table-wrap">'
            ),
            '#suffix' => '  </div>',
        ];
        if (\Drupal::moduleHandler()->moduleExists('flat_browser')) {
            $form['flat_browser_icon_sprite'] = [
                '#type' => 'container',
                '#attributes' => ['class' => ['flat-deposit-icon-sprite']],
                '#weight' => -1000,
                'sprite' => ['#theme' => 'flat_browser_icons'],
            ];
        }
        foreach ($rows as $i => $row) {
            $alreadyReplacing = $row['already_replacing'];

            // Column order: filename | status tag | one-click removal action.
            $icon_type = $this->getFileIconType($row['label']);
            $icon_id = $this->getFileIconId($icon_type);
            $safe_label = Html::escape($row['label']);
            $form['table_container'][$i]['label'] = [
                '#markup' => Markup::create('<span class="flat-deposit-resource"><span class="media-icon icon-' . $icon_type . ' flat-deposit-resource__icon"><svg class="icon-svg" focusable="false" aria-hidden="true"><use href="#' . $icon_id . '" xlink:href="#' . $icon_id . '"></use></svg></span><span class="flat-deposit-resource__name">' . $safe_label . ($alreadyReplacing ? ' <em>(' . $this->t('will be replaced') . ')</em>' : '') . '</span></span>'),
            ];
            $status_tag = $alreadyReplacing
                ? '<span class="flat-deposit-resource-tag flat-deposit-resource-tag--replacing">' . $this->t('Replacing') . '</span>'
                : '<span class="flat-deposit-resource-tag flat-deposit-resource-tag--kept">' . $this->t('Keeping') . '</span>';
            $form['table_container'][$i]['status'] = [
                '#markup' => \Drupal\Core\Render\Markup::create($status_tag),
            ];
            if ($alreadyReplacing && $row['resource_fid'] !== '') {
                $form['table_container'][$i]['previous_access'] = [
                    '#type' => 'select',
                    '#title' => $this->t('Access to @file after replacement', ['@file' => $row['label']]),
                    '#title_display' => 'invisible',
                    '#options' => [
                        'keep' => $this->t('Existing policy'),
                        'restrict' => $this->t('Restrict access'),
                    ],
                    '#default_value' => $savedAccess[$row['resource_fid']]['mode'] ?? 'keep',
                    '#disabled' => !$editable,
                    '#flat_resource_fid' => $row['resource_fid'],
                    '#flat_resource_label' => $row['label'],
                    '#ajax' => $this->accessChoiceAjaxSettings(),
                    '#attributes' => [
                        'class' => ['flat-deposit-previous-version-access'],
                        'aria-label' => $this->t('Access to the previous version of @file', ['@file' => $row['label']]),
                    ],
                ];
            }
            else {
                $form['table_container'][$i]['previous_access'] = ['#markup' => ''];
            }
            $form['table_container'][$i]['action'] = [
                '#type' => 'submit',
                '#name' => 'remove_resource_' . $i,
                '#value' => $this->t('Remove'),
                '#submit' => ['::submitDelete'],
                '#flat_resource_id' => $row['resource_id'],
                '#flat_resource_label' => $row['label'],
                '#ajax' => $this->resourceAjaxSettings(),
                '#attributes' => [
                    'class' => ['flat-deposit-resource-action'],
                ],
                '#disabled' => $alreadyReplacing || !$editable,
                '#title' => $alreadyReplacing ? $this->t('Already being replaced by a file in the staging folder') : NULL,
            ];
        }

        $form['previous_access_help'] = [
            '#type' => 'container',
            '#attributes' => [
                'id' => 'flat-deposit-previous-access-help',
                'class' => ['flat-deposit-access-help-dialog'],
                'hidden' => 'hidden',
            ],
            'text' => [
                '#markup' => '<p>' . $this->t('Select which access policy should apply to replaced or deleted files. "Existing policy" makes the previous version follow the file\'s current inherited policy, so later policy changes also apply to it. "Restrict access" freezes access to the previous version except to you and any other users who have deposit permissions. Keeping previous versions accessible is considered good scientific practice for transparency and reproducibility.') . '</p>',
            ],
        ];

        // Retain removed rows, including after a full page reload, so they
        // remain visible and individually restorable until archiving.
        foreach ($removed_resources as $resource_id => $label) {
            $row_key = 'removed_' . $resource_id;
            $form['table_container'][$row_key]['#attributes'] = [
                'class' => ['flat-deposit-resource-row--removed'],
            ];
            $icon_type = $this->getFileIconType($label);
            $icon_id = $this->getFileIconId($icon_type);
            $form['table_container'][$row_key]['label'] = [
                '#markup' => Markup::create('<span class="flat-deposit-resource"><span class="media-icon icon-' . $icon_type . ' flat-deposit-resource__icon"><svg class="icon-svg" focusable="false" aria-hidden="true"><use href="#' . $icon_id . '" xlink:href="#' . $icon_id . '"></use></svg></span><span class="flat-deposit-resource__name">' . Html::escape($label) . '</span></span>'),
            ];
            $form['table_container'][$row_key]['status'] = [
                '#markup' => \Drupal\Core\Render\Markup::create('<span class="flat-deposit-resource-tag flat-deposit-resource-tag--removed">' . $this->t('Removing') . '</span>'),
            ];
            $access_record = $this->accessRecordForResource($savedAccess, $resource_id);
            if ($access_record) {
                $form['table_container'][$row_key]['previous_access'] = [
                    '#type' => 'select',
                    '#title' => $this->t('Access to @file after removal', ['@file' => $label]),
                    '#title_display' => 'invisible',
                    '#options' => [
                        'keep' => $this->t('Existing policy'),
                        'restrict' => $this->t('Restrict access'),
                    ],
                    '#default_value' => $access_record['mode'] ?? 'restrict',
                    '#disabled' => !$editable,
                    '#flat_resource_fid' => $access_record['fid'],
                    '#flat_resource_label' => $label,
                    '#ajax' => $this->accessChoiceAjaxSettings(),
                    '#attributes' => [
                        'class' => ['flat-deposit-previous-version-access'],
                        'aria-label' => $this->t('Access to the previous version of @file', ['@file' => $label]),
                    ],
                ];
            }
            else {
                $form['table_container'][$row_key]['previous_access'] = ['#markup' => ''];
            }
            $form['table_container'][$row_key]['action'] = [
                '#type' => 'submit',
                '#name' => 'restore_resource_' . $resource_id,
                '#value' => $this->t('Undo'),
                '#submit' => ['::submitRestore'],
                '#flat_resource_id' => $resource_id,
                '#ajax' => $this->resourceAjaxSettings(),
                '#attributes' => [
                    'class' => ['flat-deposit-resource-action'],
                ],
                '#disabled' => !$editable,
            ];
        }

        $form['actions'] = ['#type' => 'actions'];
        $form['actions']['#prefix'] = '<div class="flat-deposit-actions-panel flat-deposit-update-resources-actions">';
        $form['actions']['#suffix'] = '</div></div>';
        $form['actions']['reset'] = [
            '#type' => 'submit',
            '#name' => 'reset',
            '#value' => $this->t('Reset'),
            '#submit' => ['::submitReset'],
            '#ajax' => $this->resourceAjaxSettings(),
            '#disabled' => !$editable,
        ];
        return $form;
    }

    /**
     * Required by FormBase; the real work lives in submitDelete/submitReset.
     */
    public function submitForm(array &$form, FormStateInterface $form_state)
    {
    }

    /**
     * Record the memento and access choice addressed by each replacement.
     *
     * A "keep" choice stores no policy snapshot: its historical version
     * continues to inherit the file's live effective policy.
     */
    public function submitAccessChoices(array &$form, FormStateInterface $form_state): void
    {
        $bundle = $this->loadBundle($form_state);
        if (!$bundle) {
            return;
        }
        $repository = \Drupal::service('flat_permissions.version_policy_repository');
        $accounts = json_decode((string) $bundle->get('flat_previous_version_access')->value, TRUE) ?: [];
        $owner = $bundle->getOwner();
        foreach (($form['table_container'] ?? []) as $key => $element) {
            if (!is_array($element) || empty($element['previous_access']['#flat_resource_fid'])) {
                continue;
            }
            $fid = (string) $element['previous_access']['#flat_resource_fid'];
            $mode = (string) ($form_state->getValue(['table_container', $key, 'previous_access']) ?: 'keep');
            $timestamp = $repository->latestTimestamp($fid);
            $nid = FlatUtils::getParentNidByFid($fid);
            $archived = $nid === FALSE ? NULL : Node::load($nid);
            if (!$timestamp || !$archived) {
                $this->messenger()->addError($this->t('The current archived version of @file could not be resolved. Its access choice was not saved.', ['@file' => $element['previous_access']['#flat_resource_label']]));
                continue;
            }
            $policy = $mode === 'restrict'
                ? $repository->restrictToDepositor($owner, $archived)
                : NULL;
            if ($mode === 'restrict' && !$policy) {
                $this->messenger()->addError($this->t('The current access policy for @file could not be resolved.', ['@file' => $element['previous_access']['#flat_resource_label']]));
                continue;
            }
            $resource_id = $accounts[$fid]['resource_id'] ?? NULL;
            $accounts[$fid] = [
                'mode' => $mode,
                'memento_timestamp' => $timestamp,
                'source_nid' => (int) $archived->id(),
                'filename' => (string) $element['previous_access']['#flat_resource_label'],
            ];
            if ($policy) {
                $accounts[$fid]['policy'] = json_decode(json_encode($policy, JSON_THROW_ON_ERROR), TRUE);
            }
            if ($resource_id !== NULL) {
                $accounts[$fid]['resource_id'] = $resource_id;
            }
        }
        $bundle->set('flat_previous_version_access', json_encode($accounts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle->save();
        $form_state->setRebuild();
    }

    /**
     * Replaces only the resource-management form after a row action.
     */
    public function ajaxUpdateResources(array &$form, FormStateInterface $form_state): array
    {
        return $form;
    }

    /**
     * Saves a previous-version access choice when its select control changes.
     */
    public function ajaxSaveAccessChoice(array &$form, FormStateInterface $form_state): array
    {
        $this->submitAccessChoices($form, $form_state);
        return $form;
    }

    /**
     * Mark the selected resource for removal without changing the staging CMDI.
     */
    public function submitDelete(array &$form, FormStateInterface $form_state)
    {
        $bundle = $this->loadBundle($form_state);
        if (!$bundle) {
            return;
        }
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');

        $trigger = $form_state->getTriggeringElement();
        $resource_id = $trigger['#flat_resource_id'] ?? '';
        if ($resource_id === '') {
            \Drupal::messenger()->addError($this->t('The file to remove could not be identified.'));
            return;
        }
        $cmdiPath = $this->resolveStagingCmdi($bundle);
        if (!$cmdiPath) {
            \Drupal::messenger()->addError($this->t('The staging CMDI file is missing; cannot identify the file to remove.'));
            return;
        }
        $cmdi = \CmdiHandler::simplexml_load_cmdi_file($cmdiPath);
        if (!$cmdi) {
            \Drupal::messenger()->addError($this->t('The staging CMDI file cannot be parsed; cannot apply the deletion.'));
            return;
        }
        $resource = $this->findSimpleXmlResource($cmdi, $resource_id);
        $resource_fid = $resource ? $this->getResourceFid($resource) : '';
        if ($resource_fid !== '') {
            $this->freezeDeletedResourceAccess(
                $bundle,
                $resource_fid,
                $resource_id,
                $trigger['#flat_resource_label'] ?? $resource_id,
            );
        }

        $existing = (string) $bundle->get('flat_deleted_resources')->value;
        $existingIds = $existing !== '' ? explode(',', $existing) : [];
        $bundle->set('flat_deleted_resources', implode(',', array_values(array_unique(array_merge($existingIds, [$resource_id])))));
        $bundle->save();

        $removed_resources = $form_state->get('removed_resources') ?: [];
        $removed_resources[$resource_id] = $trigger['#flat_resource_label'] ?? $resource_id;
        $form_state->set('removed_resources', $removed_resources);

        $form_state->setRebuild();
    }

    /**
     * Cancel a pending resource removal.
     */
    public function submitRestore(array &$form, FormStateInterface $form_state)
    {
        $bundle = $this->loadBundle($form_state);
        $resource_id = $form_state->getTriggeringElement()['#flat_resource_id'] ?? '';
        if (!$bundle || $resource_id === '') {
            return;
        }

        $deleted = array_filter(explode(',', (string) $bundle->get('flat_deleted_resources')->value));
        $bundle->set('flat_deleted_resources', implode(',', array_values(array_diff($deleted, [$resource_id]))));
        $access = json_decode((string) $bundle->get('flat_previous_version_access')->value, TRUE) ?: [];
        foreach ($access as $fid => $record) {
            if (($record['resource_id'] ?? '') === $resource_id) {
                unset($access[$fid]);
            }
        }
        $bundle->set('flat_previous_version_access', json_encode($access, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle->save();

        $removed_resources = $form_state->get('removed_resources') ?: [];
        unset($removed_resources[$resource_id]);
        $form_state->set('removed_resources', $removed_resources);
        $form_state->setRebuild();
    }

    /**
     * Reload the CMDI from Fedora, overwriting any prior deletions, and clear
     * flat_deleted_resources so the depositor can start fresh.
     */
    public function submitReset(array &$form, FormStateInterface $form_state)
    {
        $bundle = $this->loadBundle($form_state);
        if (!$bundle) {
            return;
        }
        $fid = (string) $bundle->get('flat_fid')->value;
        if ($fid === '') {
            \Drupal::messenger()->addError($this->t('This update bundle has no source Fedora identifier; cannot reset.'));
            return;
        }
        // Locate the archived node by field_fid so we can go through the
        // shared getCmdiFile() path (which handles JWT + Fedora URL config).
        // getParentNidByFid is misnamed — its body is a generic field_fid
        // lookup on islandora_object, which is exactly what we need here.
        $archivedNid = FlatUtils::getParentNidByFid($fid);
        if ($archivedNid === FALSE) {
            \Drupal::messenger()->addError($this->t('The archived bundle is no longer available in the archive; cannot reset.'));
            return;
        }
        $cmdiXml = FlatUtils::getCmdiFile($archivedNid);
        if (!is_string($cmdiXml) || $cmdiXml === '') {
            \Drupal::messenger()->addError($this->t('Unable to fetch the archived CMDI; cannot reset.'));
            return;
        }
        $cmdiPath = $this->resolveStagingCmdi($bundle);
        if (!$cmdiPath) {
            \Drupal::messenger()->addError($this->t('The staging CMDI file is missing; cannot reset.'));
            return;
        }
        if (file_put_contents($cmdiPath, $cmdiXml) === FALSE) {
            \Drupal::messenger()->addError($this->t('Failed to overwrite the staging CMDI during reset.'));
            return;
        }

        $bundle->set('flat_deleted_resources', '');
        $bundle->set('flat_previous_version_access', '');
        $bundle->save();

        $form_state->set('removed_resources', []);
        \Drupal::messenger()->addStatus($this->t('File list has been reset from the archive.'));
        $form_state->setRebuild();
    }

    /**
     * Load the flat_bundle entity captured in build (survives rebuilds).
     */
    protected function loadBundle(FormStateInterface $form_state): ?FlatBundleInterface
    {
        $id = $form_state->get('flat_bundle_id');
        if (!$id) {
            return NULL;
        }
        $bundle = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($id);
        return $bundle instanceof FlatBundleInterface ? $bundle : NULL;
    }

    /**
     * Returns a real filesystem path for the staging CMDI or NULL if the
     * managed file is missing.
     */
    protected function resolveStagingCmdi(FlatBundleInterface $bundle): ?string
    {
        $cmdiFileId = $bundle->hasField('flat_cmdi_file')
            ? $bundle->get('flat_cmdi_file')->target_id
            : NULL;
        if (!$cmdiFileId) {
            return NULL;
        }
        $file = File::load($cmdiFileId);
        if (!$file) {
            return NULL;
        }
        $path = \Drupal::service('file_system')->realpath($file->getFileUri());
        return ($path && file_exists($path)) ? $path : NULL;
    }

    /**
     * Returns the basenames of staged files that will be added/replaced.
     */
    protected function getStagedFilenames(FlatBundleInterface $bundle): array
    {
        $location = $bundle->getLocation();
        if (!$location || !file_exists($location)) {
            return [];
        }

        $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', ['min_depth' => 0]);
        $filenames = [];
        foreach ($files as $file) {
            if (!str_starts_with($file->filename, '.')) {
                $filenames[] = $file->filename;
            }
        }

        return array_values(array_unique($filenames));
    }

    /**
     * Returns removed resource IDs and labels stored on the staging bundle.
     */
    protected function getPersistedRemovedResources(FlatBundleInterface $bundle, \SimpleXMLElement $staging_cmdi): array
    {
        $ids = array_values(array_filter(explode(',', (string) $bundle->get('flat_deleted_resources')->value)));
        if (!$ids) {
            return [];
        }

        $resources = array_combine($ids, $ids);
        $access = json_decode((string) $bundle->get('flat_previous_version_access')->value, TRUE);
        $access = is_array($access) ? $access : [];
        $staging_document = dom_import_simplexml($staging_cmdi)->ownerDocument;
        $unresolved = [];
        foreach ($ids as $resource_id) {
            // The saved removal choice retains the filename shown when the
            // file was selected. It survives page reloads and archive outages.
            $record = $this->accessRecordForResource($access, $resource_id);
            $filename = trim((string) ($record['filename'] ?? ''));
            if ($filename !== '' && $filename !== $resource_id) {
                $resources[$resource_id] = $filename;
                continue;
            }
            // Pending deletions do not remove proxies from the staging CMDI.
            $resource = $this->findCmdiElement($staging_document, 'ResourceProxy', $resource_id);
            if ($resource) {
                $label = $this->getDomResourceLabel($resource, $resource_id);
                if ($label !== '') {
                    $resources[$resource_id] = $label;
                }
            }
            if ($resources[$resource_id] === $resource_id) {
                $unresolved[] = $resource_id;
            }
        }
        if (!$unresolved) {
            return $resources;
        }

        // Older staging CMDI files may already have had their proxies removed.
        // Fall back to the archive only for labels still missing locally.
        $fid = (string) $bundle->get('flat_fid')->value;
        $archivedNid = $fid !== '' ? FlatUtils::getParentNidByFid($fid) : FALSE;
        if ($archivedNid === FALSE) {
            return $resources;
        }
        $archivedXml = FlatUtils::getCmdiFile($archivedNid);
        if (!is_string($archivedXml) || $archivedXml === '') {
            return $resources;
        }

        $document = new \DOMDocument();
        if (!$document->loadXML($archivedXml, LIBXML_NONET)) {
            return $resources;
        }
        foreach ($unresolved as $resource_id) {
            $resource = $this->findCmdiElement($document, 'ResourceProxy', $resource_id);
            if ($resource) {
                $resources[$resource_id] = $this->getDomResourceLabel($resource, $resource_id);
            }
        }

        return $resources;
    }

    /**
     * Derives the archive filename used to detect same-name replacements.
     */
    protected function getResourceFilename(\SimpleXMLElement $resource): string
    {
        return $this->getDomResourceFilename(dom_import_simplexml($resource));
    }

    /**
     * Returns the Fedora identifier referenced by a CMDI ResourceProxy.
     */
    protected function getResourceFid(\SimpleXMLElement $resource): string
    {
        return $this->getDomResourceFid(dom_import_simplexml($resource));
    }

    /**
     * Returns the Fedora identifier referenced by a DOM ResourceProxy.
     */
    protected function getDomResourceFid(\DOMElement $resource): string
    {
        $node = $this->resolveResourceNode($resource);
        if ($node && $node->hasField('field_fid') && !$node->get('field_fid')->isEmpty()) {
            return (string) $node->get('field_fid')->value;
        }
        foreach ($resource->getElementsByTagName('*') as $element) {
            if ($element->localName !== 'ResourceRef') {
                continue;
            }
            foreach ($element->attributes as $attribute) {
                if ($attribute->localName === 'flatURI') {
                    return trim($attribute->value, '/');
                }
            }
        }
        return '';
    }

    /**
     * Finds a ResourceProxy in the staging CMDI by its XML id.
     */
    protected function findSimpleXmlResource(\SimpleXMLElement $cmdi, string $resource_id): ?\SimpleXMLElement
    {
        foreach ($cmdi->xpath('cmd:Resources/cmd:ResourceProxyList/cmd:ResourceProxy') ?: [] as $resource) {
            if ((string) $resource->attributes()->id === $resource_id) {
                return $resource;
            }
        }
        return NULL;
    }

    /**
     * Freezes a restricted policy when a file is removed from the bundle.
     */
    protected function freezeDeletedResourceAccess(FlatBundleInterface $bundle, string $fid, string $resource_id, string $label): void
    {
        $repository = \Drupal::service('flat_permissions.version_policy_repository');
        $timestamp = $repository->latestTimestamp($fid);
        $nid = FlatUtils::getParentNidByFid($fid);
        $archived = $nid === FALSE ? NULL : Node::load($nid);
        if (!$timestamp || !$archived) {
            \Drupal::logger('flat_deposit')->warning('Could not freeze restricted access for deleted resource @fid.', ['@fid' => $fid]);
            return;
        }
        $access = json_decode((string) $bundle->get('flat_previous_version_access')->value, TRUE) ?: [];
        $access[$fid] = [
            'mode' => 'restrict',
            'memento_timestamp' => $timestamp,
            'source_nid' => (int) $archived->id(),
            'policy' => json_decode(json_encode($repository->restrictToDepositor($bundle->getOwner(), $archived), JSON_THROW_ON_ERROR), TRUE),
            'filename' => $label,
            'resource_id' => $resource_id,
        ];
        $bundle->set('flat_previous_version_access', json_encode($access, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle->save();
    }

    /**
     * Adds the restricted default for deletions made before an AJAX response
     * could complete, and for pre-existing update staging bundles.
     */
    protected function ensureDeletedDefaults(FlatBundleInterface $bundle, array $removed, array $access): array
    {
        if (!$removed) {
            return $access;
        }
        $bundle_fid = (string) $bundle->get('flat_fid')->value;
        $bundle_nid = $bundle_fid !== '' ? FlatUtils::getParentNidByFid($bundle_fid) : FALSE;
        $xml = $bundle_nid === FALSE ? NULL : FlatUtils::getCmdiFile($bundle_nid);
        if (!is_string($xml) || $xml === '') {
            return $access;
        }
        $document = new \DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            return $access;
        }
        foreach ($removed as $resource_id => $label) {
            if ($this->accessRecordForResource($access, $resource_id)) {
                continue;
            }
            $resource = $this->findCmdiElement($document, 'ResourceProxy', $resource_id);
            $fid = $resource ? $this->getDomResourceFid($resource) : '';
            if ($fid === '') {
                continue;
            }
            $this->freezeDeletedResourceAccess($bundle, $fid, $resource_id, (string) $label);
            $access = json_decode((string) $bundle->get('flat_previous_version_access')->value, TRUE) ?: $access;
        }
        return $access;
    }

    /**
     * Finds the stored access record belonging to a removed ResourceProxy.
     *
     * @return array{fid: string, mode: string}|null
     */
    protected function accessRecordForResource(array $access, string $resource_id): ?array
    {
        foreach ($access as $fid => $record) {
            if (($record['resource_id'] ?? '') === $resource_id) {
                $record['fid'] = $fid;
                return $record;
            }
        }
        return NULL;
    }

    /**
     * Record default "keep current policy" choices for detected replacements.
     *
     * Retain only the outgoing memento timestamp. The policy remains live and
     * inherited from the current file hierarchy.
     */
    protected function ensureReplacementDefaults(FlatBundleInterface $bundle, array $rows, array $saved): array
    {
        $changed = FALSE;
        $repository = \Drupal::service('flat_permissions.version_policy_repository');
        foreach ($rows as $row) {
            $fid = (string) ($row['resource_fid'] ?? '');
            if (empty($row['already_replacing']) || $fid === '' || isset($saved[$fid])) {
                continue;
            }
            $timestamp = $repository->latestTimestamp($fid);
            $nid = FlatUtils::getParentNidByFid($fid);
            $archived = $nid === FALSE ? NULL : Node::load($nid);
            if (!$timestamp || !$archived) {
                \Drupal::logger('flat_deposit')->warning('Could not record the default inherited policy for @fid.', ['@fid' => $fid]);
                continue;
            }
            $saved[$fid] = [
                'mode' => 'keep',
                'memento_timestamp' => $timestamp,
                'source_nid' => (int) $archived->id(),
                'filename' => (string) ($row['label'] ?? $fid),
            ];
            $changed = TRUE;
        }
        if ($changed) {
            $bundle->set('flat_previous_version_access', json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $bundle->save();
        }
        return $saved;
    }

    protected function getFileIconType(string $filename): string
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $types = [
            'pdf' => ['pdf'],
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'tif', 'tiff', 'bmp', 'webp', 'svg'],
            'audio' => ['mp3', 'wav', 'flac', 'ogg', 'oga', 'm4a', 'aac'],
            'video' => ['mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm'],
            'zip' => ['zip', 'tar', 'gz', 'tgz', 'bz2', '7z', 'rar'],
            'code' => ['xml', 'json', 'html', 'htm', 'css', 'js', 'php', 'py', 'java', 'c', 'cpp', 'h', 'sh', 'yaml', 'yml'],
            'text' => ['txt', 'md', 'rtf', 'csv', 'tsv', 'log'],
            'document' => ['doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp'],
        ];
        foreach ($types as $type => $extensions) {
            if (in_array($extension, $extensions, TRUE)) return $type;
        }
        return 'file';
    }

    protected function getFileIconId(string $type): string
    {
        return [
            'audio' => 'icon-audio', 'video' => 'icon-video', 'image' => 'icon-image',
            'pdf' => 'icon-pdf', 'document' => 'icon-pdf', 'text' => 'icon-text',
            'code' => 'icon-code', 'zip' => 'icon-zip', 'file' => 'icon-file',
        ][$type] ?? 'icon-file';
    }

    /**
     * Finds a CMDI element by local name, and optionally by resource ID.
     */
    protected function findCmdiElement(\DOMDocument $document, string $name, ?string $resource_id = NULL): ?\DOMElement
    {
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->localName === $name && ($resource_id === NULL || $element->getAttribute('id') === $resource_id)) {
                return $element;
            }
        }

        return NULL;
    }

    /**
     * Extracts a stable display label from a DOM ResourceProxy element.
     */
    protected function getDomResourceLabel(\DOMElement $resource, string $resource_id): string
    {
        $filename = $this->getDomResourceFilename($resource);
        if ($filename !== '') {
            return $filename;
        }
        foreach ($resource->getElementsByTagName('*') as $element) {
            if ($element->localName !== 'ResourceRef') {
                continue;
            }
            foreach ($element->attributes as $attribute) {
                if ($attribute->localName === 'localURI') {
                    return basename($attribute->value);
                }
                if ($attribute->localName === 'flatURI') {
                    $nid = FlatUtils::getParentNidByFid($attribute->value);
                    if ($nid !== FALSE && ($node = Node::load($nid))) {
                        return (string) $node->getTitle();
                    }
                    return $attribute->value;
                }
            }
            $reference = trim($element->textContent);
            if ($reference !== '') {
                return $reference;
            }
        }

        return $resource_id;
    }

    /** Resolve only identifiers in this CMDI; never crawl or dereference URLs. */
    protected function resolveResourceNode(\DOMElement $resource): ?\Drupal\node\NodeInterface
    {
        $identifiers = [];
        foreach ($resource->getElementsByTagName('*') as $ref) {
            if ($ref->localName !== 'ResourceRef') {
                continue;
            }
            foreach ($ref->attributes as $attribute) {
                if ($attribute->localName === 'flatURI') {
                    $identifiers[] = trim($attribute->value);
                }
            }
            $identifiers[] = trim($ref->textContent);
        }
        foreach (array_filter(array_unique($identifiers)) as $identifier) {
            if (!array_key_exists($identifier, $this->resourceNodes)) {
                $values = [$identifier];
                if (preg_match('~^(?:https?://hdl\.handle\.net/|hdl:)(.+)$~i', $identifier, $match)
                    || preg_match('~^\d+(?:\.\d+)*/.+$~', $identifier)) {
                    $handle = isset($match[1]) ? $match[1] : $identifier;
                    $values = [$handle, 'hdl:' . $handle, 'https://hdl.handle.net/' . $handle, 'http://hdl.handle.net/' . $handle];
                }
                elseif (preg_match('~/(?:islandora/object|rest)/([^/#?]+)~', $identifier, $match)) {
                    $values[] = rawurldecode($match[1]);
                }
                $values[] = explode('#', $identifier, 2)[0];
                $database = \Drupal::database();
                $this->resourceNodes[$identifier] = NULL;
                foreach (['field_fid', 'field_handle', 'field_pid'] as $field) {
                    $table = 'node__' . $field;
                    if (!$database->schema()->tableExists($table)) {
                        continue;
                    }
                    // Exact indexed comparisons avoid EntityQuery's string
                    // LIKE lookup over the entire repository identifier table.
                    $nid = $database->select($table, 'identifier')
                        ->fields('identifier', ['entity_id'])
                        ->condition('deleted', 0)
                        ->condition($field . '_value', array_unique($values), 'IN')
                        ->range(0, 1)->execute()->fetchField();
                    if ($nid && ($node = Node::load($nid))) {
                        $this->resourceNodes[$identifier] = $node;
                        break;
                    }
                }
            }
            if ($this->resourceNodes[$identifier]) {
                return $this->resourceNodes[$identifier];
            }
        }
        return NULL;
    }

    /** Use the original media file's name, with the repository title as fallback. */
    protected function getDomResourceFilename(\DOMElement $resource): string
    {
        foreach ($resource->getElementsByTagName('*') as $ref) {
            if ($ref->localName === 'ResourceRef') {
                foreach ($ref->attributes as $attribute) {
                    if ($attribute->localName === 'localURI' && trim($attribute->value) !== '') {
                        return basename($attribute->value);
                    }
                }
            }
        }
        $node = $this->resolveResourceNode($resource);
        if (!$node) {
            return '';
        }
        $nid = $node->id();
        if (!array_key_exists($nid, $this->resourceFilenames)) {
            $this->resourceFilenames[$nid] = (string) $node->label();
            $manager = \Drupal::entityTypeManager();
            if (!$manager->hasDefinition('media')) {
                return $this->resourceFilenames[$nid];
            }
            $storage = $manager->getStorage('media');
            $ids = $storage->getQuery()->accessCheck(FALSE)
                ->condition('field_media_of', $nid)->execute();
            foreach ($storage->loadMultiple($ids) as $media) {
                $use = $media->hasField('field_media_use') ? $media->get('field_media_use')->entity : NULL;
                if (!$use || $use->label() !== 'Original File') {
                    continue;
                }
                $source = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
                $file = $source && $media->hasField($source) ? $media->get($source)->entity : NULL;
                if ($file instanceof \Drupal\file\FileInterface && $file->getFilename() !== '') {
                    $this->resourceFilenames[$nid] = $file->getFilename();
                    break;
                }
            }
        }
        return $this->resourceFilenames[$nid];
    }

    /**
     * Shared AJAX settings for resource removal and restoration controls.
     */
    protected function resourceAjaxSettings(): array
    {
        return [
            'callback' => '::ajaxUpdateResources',
            'wrapper' => 'flat-bundle-update-resources-wrapper',
        ];
    }

    /**
     * AJAX settings for the previous-version access controls.
     */
    protected function accessChoiceAjaxSettings(): array
    {
        return [
            'callback' => '::ajaxSaveAccessChoice',
            'wrapper' => 'flat-bundle-update-resources-wrapper',
            'event' => 'change',
        ];
    }

    /**
     * Returns a stable display label when the resource filename is unknown.
     */
    protected function getResourceFallbackLabel(\SimpleXMLElement $resource, string $resourceId): string
    {
        $refs = $resource->xpath('cmd:ResourceRef');
        if (!empty($refs)) {
            $refText = trim((string) $refs[0]);
            if ($refText !== '') {
                return $refText;
            }

            $latAttributes = $refs[0]->attributes('lat', TRUE);
            if (isset($latAttributes['flatURI'])) {
                return (string) $latAttributes['flatURI'];
            }
        }

        return $resourceId;
    }
}
