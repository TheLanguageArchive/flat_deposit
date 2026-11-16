<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\BundleManageResourcesForm.
 * 
 * Form to display the list of files that will be added to the bundle
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\File\FileSystem;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;

class BundleManageResourcesBlockForm extends FormBase
{

    /**
     * {@inheritdoc}
     */
    public function getFormId()
    {
        return 'flat_bundle_manage_resources_block_form';
    }

    public function buildForm(array $form, FormStateInterface $form_state, $flat_bundle = NULL)
    {
        $node = $flat_bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface
            ? $flat_bundle
            : \Drupal::routeMatch()->getParameter('flat_bundle');
        if ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            {

                $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

                $files = [];

                if (\Drupal\flat_deposit\Helper\FlatBundleHelper::isFolderlessUpdate($node)) {
                    $form['flat_bundle_manage_resources']['#markup'] = '<p>' . $this->t('Only deleting existing files.') . '</p>';
                    return $form;
                }

                if ($location) {
                    if (file_exists($location)) {

                        // We ignore hidden files (starting with a dot). These will not be added
                        // to the bundle later on either.
                        $files = array_diff(preg_grep('/^([^.])/', scandir($location)), ['..', '.']);
                    } else {
                        $form['flat_bundle_manage_resources']['#prefix'] = '<i>The selected folder for files to be added to this bundle cannot be found! Go to "Edit bundle properties" to choose a different one.</i>';
                        return $form;
                    }
                } else {
                    $form['flat_bundle_manage_resources']['#prefix'] = '<i>No folder selected for files to be added to this bundle! Go to "Edit bundle properties" to choose one.</i>';
                    return $form;
                }

                if (empty($files)) {
                    $form['flat_bundle_manage_resources']['#prefix'] = '<i>The selected folder is empty!</i>';
                    return $form;
                }

                $options = [];

                foreach ($files as $file) {

                    // using md5 on the filename to differentiate the resources
                    $id = md5($file);
                    /*
                    $form['flat_bundle_manage_resources'][$id]['encrypt'] = [

                        '#type' => 'checkbox',
                        '#default_value' => in_array($id, $marked),
                    ]; */

                    $options[$id]['filename'] = $file;
                }

                /*                 $form['flat_bundle_manage_resources'] = [

                    //'#theme' => 'flat_bundle_manage_resources',
                    '#type' => 'table',
                    '#header' => array('filename' => $this
                    ->t('File name')),
                    '#empty' => t('No files found'),
                    '#options' => $options,
                    // Need to set #tree to be able to differentiate
                    // between the various delete buttons upon
                    // submission.
                    '#tree' => TRUE,
                ]; */

                $form['flat_bundle_manage_resources'] = [

                    //'#theme' => 'flat_bundle_manage_resources',
                    '#type' => 'table',
                    '#header' => [
                        'filename' => $this->t('File Name'),
                        'type' => $this->t('Type'),
                    ],
                    // Need to set #tree to be able to differentiate
                    // between the various delete buttons upon
                    // submission.
                    '#tree' => TRUE,
                ];

                foreach ($files as $file) {

                    // using md5 on the filename to differentiate the resources
                    $id = md5($file);
                    /*
                    $form['flat_bundle_manage_resources'][$id]['encrypt'] = [

                        '#type' => 'checkbox',
                        '#default_value' => in_array($id, $marked),
                    ]; */

                    $icon_type = $this->getResourceIconType($file, $location . DIRECTORY_SEPARATOR . $file);
                    $icon_id = $this->getResourceIconId($icon_type);
                    $safe_file = Html::escape($file);
                    $form['flat_bundle_manage_resources'][$id]['filename']['#markup'] = Markup::create(
                        '<span class="flat-deposit-resource"><span class="media-icon icon-' . $icon_type . ' flat-deposit-resource__icon"><svg class="icon-svg" focusable="false" aria-hidden="true"><use href="#' . $icon_id . '" xlink:href="#' . $icon_id . '"></use></svg></span><span class="flat-deposit-resource__name">' . $safe_file . '</span></span>'
                    );
                    $type_name = $this->getResourceTypeName($icon_type);
                    $form['flat_bundle_manage_resources'][$id]['type']['#markup'] = Markup::create(
                        '<span class="file-type-note">' . Html::escape($type_name) . '</span>'
                    );
                }

                // The FLAT Browser page already contains this sprite. Add it
                // only on standalone deposit routes so the same icons resolve.
                $route_name = \Drupal::routeMatch()->getRouteName() ?? '';
                if (!str_starts_with($route_name, 'flat_browser.') && \Drupal::moduleHandler()->moduleExists('flat_browser')) {
                    $form['flat_browser_icon_sprite'] = [
                        '#type' => 'container',
                        '#attributes' => ['class' => ['flat-deposit-icon-sprite']],
                        '#weight' => -1000,
                        'sprite' => ['#theme' => 'flat_browser_icons'],
                    ];
                }

                if ($location) {

                    // Validation moves the files to freeze://data/{bundle_id}
                    // and updates flat_location accordingly. Keep using that
                    // location to list the files, but display the directory the
                    // depositor originally selected instead of the numeric
                    // freeze directory.
                    $display_location = $node->hasField('flat_original_path') && !$node->get('flat_original_path')->isEmpty()
                        ? $node->get('flat_original_path')->value
                        : $location;
                    $dirname = \Drupal::service('file_system')->basename(rtrim($display_location, '/'));
                    $safe_dirname = Html::escape($dirname);
                    $form['flat_bundle_manage_resources']['#prefix'] = Markup::create(
                        '<div class="card">' .
                        '  <div class="card-title">' .
                        '    <svg class="icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>' .
                        '    ' . t('New Files') . ': ' . $safe_dirname .
                        '  </div>' .
                        '  <p class="description" style="margin-top:0; margin-bottom:12px;">' .
                        t('These files will be included in the bundle.') .
                        '  </p>' .
                        '  <div class="table-wrap">'
                    );
                    $form['flat_bundle_manage_resources']['#suffix'] = '  </div></div>';
                }

                // normalizing currently saved metadata, null, empty str will be marked as empty array
                /*                 $marked = $node->get('flat_encrypted_resources')->value;
                $marked = empty($marked) ? [] : explode(',', $marked);
 */

                return $form;
            }
        }
    }

    public function submitForm(array &$form, FormStateInterface $form_state)
    {

        $node = \Drupal::routeMatch()->getParameter('flat_bundle');
        if ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface && $node->isLockedForChanges()) {
            $this->messenger()->addError($this->t('The bundle is being validated or archived, or awaits review by the archive staff.'));
            return;
        }

        $marked = [];

        foreach ($form_state->getValue('flat_bundle_manage_resources', []) as $filenameMd5 => $fields) {

            if (isset($fields['encrypt']) && $fields['encrypt'] === 1) {

                // file has been marked as encrypted
                $marked[] = $filenameMd5;
            }
        }

        $node->set('flat_encrypted_resources', implode(',', $marked));
        $node->save();
    }

    /**
     * Maps a local resource filename to the FLAT Browser icon vocabulary.
     */
    private function getResourceIconType(string $filename, string $path): string
    {
        if (is_dir($path)) {
            return 'folder';
        }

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
            if (in_array($extension, $extensions, TRUE)) {
                return $type;
            }
        }

        return 'file';
    }

    /**
     * Maps a FLAT Browser icon type to its shared sprite symbol.
     */
    private function getResourceIconId(string $type): string
    {
        $icons = [
            'folder' => 'icon-folder',
            'audio' => 'icon-audio',
            'video' => 'icon-video',
            'image' => 'icon-image',
            'pdf' => 'icon-pdf',
            'document' => 'icon-pdf',
            'text' => 'icon-text',
            'code' => 'icon-code',
            'zip' => 'icon-zip',
            'file' => 'icon-file',
        ];

        return $icons[$type] ?? 'icon-file';
    }

    /**
     * Returns a human-readable file type name.
     */
    private function getResourceTypeName(string $type): string
    {
        $types = [
            'pdf' => t('PDF Document'),
            'image' => t('Image File'),
            'audio' => t('Audio File'),
            'video' => t('Video File'),
            'zip' => t('Archive File'),
            'code' => t('Code/Markup'),
            'text' => t('Plain Text'),
            'document' => t('Document'),
            'folder' => t('Folder'),
            'file' => t('Generic File'),
        ];

        return $types[$type] ?? t('Generic File');
    }
}
