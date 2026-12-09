<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fs\BynderFs;
use Craft;
use craft\elements\Asset;
use b10k\bynderassets\fieldlayoutelements\BynderDetails;
use craft\fieldlayoutelements\assets\AltField;
use craft\fs\MissingFs;
use craft\fieldlayoutelements\assets\AssetTitleField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Volume;
use Throwable;
use yii\base\Component;

/**
 * Sets up a Bynder filesystem and volume when the plugin is installed, and
 * takes them away again when it is uninstalled — so nobody has to know how
 * filesystems and volumes fit together to get started.
 *
 * Only where the project config may change here: on a site that receives
 * its config from elsewhere (allowAdminChanges off, or `project-config/apply`),
 * the filesystem and volume arrive — and leave — with that config.
 */
class Setup extends Component
{
    /** Where the new filesystem reads its connection from. */
    public const ENV = [
        'portalUrl' => '$BYNDER_PORTAL_URL',
        'clientId' => '$BYNDER_CLIENT_ID',
        'clientSecret' => '$BYNDER_CLIENT_SECRET',
    ];

    public function canChangeConfig(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges
            && !Craft::$app->getProjectConfig()->getIsApplyingExternalChanges();
    }

    /**
     * Creates the “Bynder” filesystem and volume, unless a Bynder
     * filesystem exists already (a reinstall, or one made by hand).
     */
    public function install(): void
    {
        if (!$this->canChangeConfig() || $this->bynderFilesystems() !== []) {
            return;
        }

        try {
            $fsService = Craft::$app->getFs();
            /** @var BynderFs $fs */
            $fs = $fsService->createFilesystem([
                'type' => BynderFs::class,
                'name' => 'Bynder',
                'handle' => $this->uniqueHandle('bynder', fn(string $h) => $fsService->getFilesystemByHandle($h) !== null),
                'settings' => self::ENV,
            ]);
            if (!$fsService->saveFilesystem($fs, false)) {
                throw new \RuntimeException(implode(' ', $fs->getErrorSummary(true)));
            }

            $volumes = Craft::$app->getVolumes();
            $volume = new Volume([
                'name' => 'Bynder',
                'handle' => $this->uniqueHandle('bynder', fn(string $h) => $volumes->getVolumeByHandle($h) !== null),
                'fsHandle' => $fs->handle,
            ]);
            $volume->setFieldLayout($this->fieldLayout());
            if (!$volumes->saveVolume($volume)) {
                throw new \RuntimeException(implode(' ', $volume->getErrorSummary(true)));
            }
        } catch (Throwable $e) {
            // Never fail the install over this: the filesystem and volume can be made by hand.
            Craft::warning("Couldn’t create the Bynder filesystem and volume: {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * Removes every Bynder volume and filesystem. Without the plugin they
     * can't work, and Craft would show them broken. Files in Bynder are
     * never touched.
     */
    public function uninstall(): void
    {
        if (!$this->canChangeConfig()) {
            return;
        }

        $volumes = Craft::$app->getVolumes();
        foreach ($volumes->getAllVolumes() as $volume) {
            try {
                if ($this->isBynder($volume->getFs())) {
                    $volumes->deleteVolume($volume);
                }
            } catch (Throwable $e) {
                Craft::warning("Couldn’t remove volume “{$volume->name}”: {$e->getMessage()}", __METHOD__);
            }
        }

        foreach ($this->bynderFilesystems() as $fs) {
            try {
                Craft::$app->getFs()->removeFilesystem($fs);
            } catch (Throwable $e) {
                Craft::warning("Couldn’t remove filesystem “{$fs->name}”: {$e->getMessage()}", __METHOD__);
            }
        }
    }

    /**
     * Title, Alternative Text and Bynder's own details: alt text is what most
     * sites want from Bynder.
     */
    private function fieldLayout(): FieldLayout
    {
        $layout = new FieldLayout(['type' => Asset::class]);
        $tab = new FieldLayoutTab(['name' => Craft::t('app', 'Content'), 'layout' => $layout]);
        $tab->setElements([new AssetTitleField(), new AltField(), new BynderDetails()]);
        $layout->setTabs([$tab]);

        return $layout;
    }

    /**
     * @return \craft\base\FsInterface[]
     */
    private function bynderFilesystems(): array
    {
        return array_values(array_filter(
            Craft::$app->getFs()->getAllFilesystems(),
            fn($fs) => $this->isBynder($fs),
        ));
    }

    /**
     * A Bynder filesystem, or one Craft shows as missing because this
     * plugin was disabled or not installed at the time.
     */
    private function isBynder(mixed $fs): bool
    {
        return $fs instanceof BynderFs
            || ($fs instanceof MissingFs && $fs->expectedType === BynderFs::class);
    }

    /**
     * @param callable(string):bool $taken
     */
    private function uniqueHandle(string $handle, callable $taken): string
    {
        $candidate = $handle;
        for ($i = 2; $taken($candidate); $i++) {
            $candidate = $handle . $i;
        }

        return $candidate;
    }
}
