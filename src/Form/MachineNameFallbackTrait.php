<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Core\Form\FormStateInterface;

/**
 * Gives a new entity a machine name when the browser did not.
 *
 * Core fills the machine name in with JavaScript, through a request to the
 * server, as the label is typed. A person who types a label and presses Save
 * at once submits before that answer arrives, and would be told the machine
 * name is required for a field they never saw empty. The server can make the
 * same name from the label, so it does.
 *
 * Needs the form to have a transliteration service in $this->transliteration
 * and an exists() machine name callback.
 */
trait MachineNameFallbackTrait {

  /**
   * Fills in the machine name of a new entity from its label when it is empty.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $fallback
   *   The name used when the label has no usable characters.
   */
  protected function ensureMachineName(FormStateInterface $form_state, string $fallback): void {
    if (!$this->entity->isNew() || trim((string) $form_state->getValue('id')) !== '') {
      return;
    }
    $label = $this->transliteration->transliterate((string) $form_state->getValue('label'), 'en', '_');
    $base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', mb_strtolower($label)), '_');
    $base = substr($base === '' ? $fallback : $base, 0, 48);
    $id = $base;
    for ($suffix = 2; $this->exists($id); $suffix++) {
      $id = $base . '_' . $suffix;
    }
    $form_state->setValue('id', $id);
  }

}
