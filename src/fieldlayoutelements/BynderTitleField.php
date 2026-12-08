<?php

namespace b10k\bynderassets\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\fieldlayoutelements\assets\AssetTitleField;

/**
 * The asset Title field, read-only: Bynder's name comes back with every sync,
 * so an edit made in Craft would quietly disappear.
 */
class BynderTitleField extends AssetTitleField
{
    public static function fromTitleField(AssetTitleField $field): self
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
