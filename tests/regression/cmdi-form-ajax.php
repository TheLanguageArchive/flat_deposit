<?php

/** Exercise generated CMDI controls through an autoloaded AJAX callback. */
namespace Drupal\Core\Form {
    interface FormStateInterface
    {
    }
}

namespace {
    spl_autoload_register(static function (string $class): void {
        if ($class === 'Drupal\\flat_deposit\\Form\\CmdiFormAjax') {
            require dirname(__DIR__, 2) . '/src/Form/CmdiFormAjax.php';
        }
    });

    $callback = ['Drupal\\flat_deposit\\Form\\CmdiFormAjax', 'updateTemplate'];
    if (!is_callable($callback)) {
        throw new RuntimeException('The cached CMDI Add/Remove callback is not autoloadable.');
    }

    $form = ['template_container' => ['field' => ['#value' => 'kept']]];
    $state = new class implements \Drupal\Core\Form\FormStateInterface {
    };
    $replacement = $callback($form, $state);
    if ($replacement !== $form['template_container']) {
        throw new RuntimeException('The callback did not return the metadata-field wrapper.');
    }

    echo "PASS: cached CMDI Add/Remove callback autoloading\n";
}
