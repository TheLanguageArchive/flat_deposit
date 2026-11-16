<?php

/** Exercise the CMDI validator through an autoloaded form callback. */
namespace Drupal\Core\Form {
    interface FormStateInterface
    {
        public function setError(array &$element, $message = '');
    }
}

namespace {
    spl_autoload_register(static function (string $class): void {
        if ($class === 'Drupal\\flat_deposit\\Form\\CmdiPatternValidator') {
            require dirname(__DIR__, 2) . '/src/Form/CmdiPatternValidator.php';
        }
    });

    $callback = ['Drupal\\flat_deposit\\Form\\CmdiPatternValidator', 'validatePattern'];
    if (!is_callable($callback)) {
        throw new RuntimeException('The cached form callback is not autoloadable.');
    }

    $state = new class implements \Drupal\Core\Form\FormStateInterface {
        public array $errors = [];

        public function setError(array &$element, $message = '')
        {
            $this->errors[] = $message;
            return $this;
        }
    };
    $complete_form = [];
    $element = [
        '#value' => '2026-09-24',
        '#flat_cmdi_pattern' => '\\d{4}-\\d{2}-\\d{2}',
        '#flat_cmdi_validation_message' => 'Use YYYY-MM-DD.',
    ];
    $callback($element, $state, $complete_form);
    if ($state->errors !== []) {
        throw new RuntimeException('A valid CMDI value was rejected.');
    }

    $element['#value'] = '24/09/2026';
    $callback($element, $state, $complete_form);
    if ($state->errors !== ['Use YYYY-MM-DD.']) {
        throw new RuntimeException('An invalid CMDI value was accepted.');
    }

    echo "PASS: cached CMDI callback autoloading and pattern validation\n";
}
