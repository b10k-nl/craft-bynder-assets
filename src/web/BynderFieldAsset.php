<?php

namespace b10k\bynderassets\web;

use b10k\dam\web\DamFieldAsset;
use craft\web\AssetBundle;

/**
 * Connects the shared DAM field UI to Bynder's Universal Compact View.
 * UCV itself is loaded from Bynder's CDN on first use.
 */
class BynderFieldAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/resources';
        $this->depends = [DamFieldAsset::class];
        $this->js = ['bynder-field.js'];

        parent::init();
    }
}
