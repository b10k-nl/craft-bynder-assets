<?php

/**
 * PHPUnit bootstrap.
 *
 * The tested classes don't need a running Craft app, only the autoloader
 * and Yii's base classes. Uses the package's own vendor/ when present
 * (`composer install` in the package), then the host Craft project's
 * (the package sitting in vendor/b10k/), then $B10K_AUTOLOAD.
 */

$candidates = array_filter([
    __DIR__ . '/../vendor/autoload.php',
    dirname(__DIR__, 4) . '/vendor/autoload.php',
    getenv('B10K_AUTOLOAD') ?: null,
]);

$autoloadFile = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        $autoloadFile = $candidate;
        break;
    }
}

if ($autoloadFile === null) {
    fwrite(STDERR, "No Composer autoloader found. Run `composer install`.\n");
    exit(1);
}

$autoload = require $autoloadFile;
$autoload->addPsr4('b10k\\bynderassets\\', __DIR__ . '/../src/');
$autoload->addPsr4('b10k\\bynderassets\\tests\\', __DIR__ . '/');

// The shared core, when it sits next to this package (development checkout).
// (No class_exists() probe here: Composer would remember the miss.)
if (is_dir(__DIR__ . '/../../craft-dam/src')) {
    $autoload->addPsr4('b10k\\dam\\', __DIR__ . '/../../craft-dam/src/');
}

$yii = dirname($autoloadFile) . '/yiisoft/yii2/Yii.php';
if (!class_exists('Yii', false) && is_file($yii)) {
    require $yii;
}
