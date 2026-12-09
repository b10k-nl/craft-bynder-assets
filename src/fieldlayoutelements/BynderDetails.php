<?php

namespace b10k\bynderassets\fieldlayoutelements;

use b10k\bynderassets\Plugin;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\fieldlayoutelements\BaseUiElement;
use craft\helpers\Cp;
use craft\helpers\Html;

/**
 * What Bynder knows about an asset — description, tags, copyright,
 * metaproperties — in the asset's content area. Read-only; it changes in
 * Bynder and arrives with the next sync.
 */
class BynderDetails extends BaseUiElement
{
    protected function selectorLabel(): string
    {
        return Craft::t('bynder-assets', 'Bynder details');
    }

    protected function selectorIcon(): ?string
    {
        return 'circle-info';
    }

    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!$element instanceof Asset || !$element->id) {
            return null;
        }

        $rows = Plugin::getInstance()->getDetails()->attributes($element);
        if ($rows === null) {
            return null;
        }
        if ($rows === []) {
            $body = Html::tag('p', Html::encode(Craft::t('bynder-assets', 'Bynder has no description, tags or metaproperties for this asset.')), ['class' => 'light']);
        } else {
            // Label and value side by side, like the asset's metadata in the sidebar.
            $body = Html::beginTag('dl', [
                'style' => 'display: grid; grid-template-columns: minmax(120px, 30%) 1fr; column-gap: 16px; row-gap: 6px; margin: 0;',
            ]);
            foreach ($rows as $label => $html) {
                $body .= Html::tag('dt', Html::encode($label), ['class' => 'light', 'style' => 'margin: 0;'])
                    . Html::tag('dd', $html, ['style' => 'margin: 0; overflow-wrap: anywhere;']);
            }
            $body .= Html::endTag('dl');
        }

        return Cp::fieldHtml($body, [
            'id' => 'bynder-details',
            'label' => Craft::t('bynder-assets', 'From Bynder'),
            'tip' => Craft::t('bynder-assets', 'Managed in Bynder. Change it there; it updates here on the next sync.'),
        ]);
    }
}
