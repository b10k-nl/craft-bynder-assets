<?php

namespace b10k\bynderassets\conditions;

use b10k\bynderassets\Plugin;
use b10k\bynderassets\services\Records;
use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;

/**
 * Filters assets by a Bynder metaproperty (“Usage Rights is Royalty-Free”)
 * or by Bynder tags, in the Assets index filters and anywhere else Craft
 * takes an asset condition (Assets field sources, …).
 */
class BynderValueConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    /** @var string The metaproperty's API name (`Usage_Rights`), or `Records::TAGS`. */
    public string $metaproperty = Records::TAGS;

    /**
     * Craft sets a rule's config as safe attributes only.
     *
     * @return array<int,mixed>
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['metaproperty'], 'string', 'max' => 255];

        return $rules;
    }

    public function getLabel(): string
    {
        if ($this->metaproperty === Records::TAGS) {
            return Craft::t('bynder-assets', 'Tags');
        }

        // Craft leaves out a rule whose label throws; never let a lookup hide the filter.
        try {
            return Plugin::getInstance()->getDetails()->metapropertyLabel($this->metaproperty);
        } catch (\Throwable $e) {
            Craft::warning("Bynder metaproperty label for {$this->metaproperty}: {$e->getMessage()}", __METHOD__);

            return str_replace('_', ' ', $this->metaproperty);
        }
    }

    public function getGroupLabel(): ?string
    {
        return 'Bynder';
    }

    public function getExclusiveQueryParams(): array
    {
        return [];
    }

    /**
     * @return array<string,mixed>
     */
    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), ['metaproperty' => $this->metaproperty]);
    }

    /**
     * @return string[]
     */
    protected function operators(): array
    {
        return [self::OPERATOR_IN, self::OPERATOR_NOT_IN];
    }

    /**
     * @return array<int,array{value:string,label:string}>
     */
    protected function options(): array
    {
        return array_map(
            fn(string $value) => ['value' => $value, 'label' => $value],
            Plugin::getInstance()->getRecords()->valuesOf($this->metaproperty),
        );
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        $values = $this->getValues();
        if ($values === [] || !$query instanceof ElementQuery) {
            return;
        }

        $ids = Plugin::getInstance()->getRecords()->assetIdsWith($this->metaproperty, $values);
        $query->andWhere($this->operator === self::OPERATOR_NOT_IN
            ? ['not in', 'elements.id', $ids]
            : ['in', 'elements.id', $ids]);
    }

    public function matchElement(ElementInterface $element): bool
    {
        $values = $element->id ? array_map('strval', (new Query())
            ->select(['value'])
            ->from(Records::VALUES_TABLE)
            ->where(['assetId' => $element->id, 'name' => $this->metaproperty])
            ->column()) : [];

        $matches = array_intersect($values, $this->getValues()) !== [];

        return $this->operator === self::OPERATOR_NOT_IN ? !$matches : $matches;
    }
}
