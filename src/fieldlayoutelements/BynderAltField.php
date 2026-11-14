<?php

namespace b10k\bynderassets\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\fieldlayoutelements\assets\AltField;

/**
 * The Alternative Text field, read-only, for volumes where Bynder owns it.
 * Swapped in for Craft's own field when the asset edit form is built.
 */
class BynderAltField extends AltField
{
    public static function fromAltField(AltField $field): self
    {
        $locked = new self($field->toArray());
        $locked->setLayout($field->getLayout());

        return $locked;
    }

    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        return parent::formHtml($element, true);
    }

    protected function tip(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('bynder-assets', 'Managed in Bynder. Change it there; it updates here on the next sync.');
    }
}
