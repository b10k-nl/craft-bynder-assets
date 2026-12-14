<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fieldlayoutelements\BynderAltField;
use b10k\bynderassets\fieldlayoutelements\BynderDetails;
use b10k\bynderassets\fieldlayoutelements\BynderTitleField;
use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use Craft;
use craft\elements\actions\DeleteAssets;
use craft\elements\actions\EditImage;
use craft\elements\actions\MoveAssets;
use craft\elements\actions\RenameFile;
use craft\elements\actions\ReplaceFile;
use craft\elements\Asset;
use craft\events\AuthorizationCheckEvent;
use craft\events\CreateFieldLayoutFormEvent;
use craft\events\DefineMenuItemsEvent;
use craft\events\ModelEvent;
use craft\events\TemplateEvent;
use craft\fieldlayoutelements\assets\AltField;
use craft\fieldlayoutelements\assets\AssetTitleField;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\events\RegisterElementActionsEvent;
use craft\events\RegisterElementSourcesEvent;
use craft\helpers\StringHelper;
use craft\models\Volume;
use yii\base\ActionEvent;
use yii\base\Component;
use yii\base\Event;
use yii\web\ForbiddenHttpException;

/**
 * Hides what doesn't apply to a Bynder volume — uploading, replacing,
 * renaming, moving, editing or deleting files — since files are managed
 * in Bynder. Preview, download, copy URL and selecting stay.
 *
 * Where Bynder owns alternative text, the field is read-only in Craft too.
 */
class Guard extends Component
{
    /** Index actions that would change the file. */
    private const FILE_ACTIONS = [
        RenameFile::class,
        ReplaceFile::class,
        EditImage::class,
        MoveAssets::class,
        DeleteAssets::class,
    ];

    /** Action menu items on the asset edit page, by ID prefix. */
    private const FILE_MENU_ITEMS = ['action-replace-', 'action-image-edit-'];

    /** Image editor actions of Craft's AssetsController. */
    private const IMAGE_EDITOR_ACTIONS = ['image-editor', 'save-image'];

    public function handleSources(RegisterElementSourcesEvent $event): void
    {
        $event->sources = $this->lockSources($event->sources);
    }

    public function handleActions(RegisterElementActionsEvent $event): void
    {
        if (!$this->isBynderSource($event->source)) {
            return;
        }

        $event->actions = array_values(array_filter($event->actions, function($action): bool {
            $type = is_array($action) ? ($action['type'] ?? null) : (is_string($action) ? $action : $action::class);

            return !in_array($type, self::FILE_ACTIONS, true);
        }));
    }

    public function handleActionMenuItems(DefineMenuItemsEvent $event): void
    {
        $asset = $event->sender;
        if (!$asset instanceof Asset || !$this->isBynderVolume($asset->getVolumeId() ? $asset->getVolume() : null)) {
            return;
        }

        $event->items = array_values(array_filter($event->items, function(array $item): bool {
            $id = (string)($item['id'] ?? '');
            foreach (self::FILE_MENU_ITEMS as $prefix) {
                if (str_starts_with($id, $prefix)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Refuses Craft's image editor for Bynder assets, however it was opened.
     *
     * @throws ForbiddenHttpException
     */
    public function handleBeforeAssetsAction(ActionEvent $event): void
    {
        if (!in_array($event->action->id, self::IMAGE_EDITOR_ACTIONS, true)) {
            return;
        }

        $request = Craft::$app->getRequest();
        $assetId = $request->getBodyParam('assetId') ?? $request->getQueryParam('assetId');
        $asset = is_numeric($assetId) ? Craft::$app->getAssets()->getAssetById((int)$assetId) : null;
        if ($asset && $this->isBynderAsset($asset)) {
            throw new ForbiddenHttpException(Craft::t('bynder-assets', 'This image is managed in Bynder. Edit the image or its focus point there.'));
        }
    }

    private function isBynderAsset(Asset $asset): bool
    {
        return $this->isBynderVolume($asset->getVolumeId() ? $asset->getVolume() : null);
    }

    /**
     * Builds element forms without ways to upload into a Bynder volume.
     */
    public function handleCreateForm(CreateFieldLayoutFormEvent $event): void
    {
        $this->hideFieldUploads($event);
        $this->lockBynderFields($event);
    }

    /**
     * Hides “Upload a file” on Assets fields whose uploads would land in a
     * Bynder volume. Fields that upload elsewhere keep it.
     */
    private function hideFieldUploads(CreateFieldLayoutFormEvent $event): void
    {
        foreach ($event->tabs as $tab) {
            foreach ($tab->getElements() as $element) {
                if (!$element instanceof CustomField) {
                    continue;
                }
                // Layouts can still reference a deleted field; Craft skips those, so do we.
                try {
                    // The layout element holds its own copy of the field, so this stays on this form.
                    $field = $element->getField();
                } catch (\Throwable) {
                    continue;
                }
                if ($field instanceof AssetsField && $field->allowUploads && $this->uploadsToBynder($field)) {
                    $field->allowUploads = false;
                }
            }
        }
    }

    /**
     * Stops an Assets field from being saved with uploads going to a Bynder
     * volume: the upload would fail, so say so where the setting is.
     */
    public function handleAssetsFieldValidate(Event $event): void
    {
        $field = $event->sender;
        if (!$field instanceof AssetsField || !$field->allowUploads || !$this->uploadsToBynder($field)) {
            return;
        }

        if ($field->restrictLocation) {
            $field->addError('restrictedLocationSubpath', Craft::t('bynder-assets', 'Bynder volumes are read-only. Turn off “Allow uploading directly to the field”, or restrict the field to another volume.'));
            return;
        }

        $field->addError('defaultUploadLocationSubpath', Craft::t('bynder-assets', 'Bynder volumes are read-only. Choose another volume for uploads, or turn off “Allow uploading directly to the field”.'));
    }

    /**
     * The field settings slideout puts errors next to inputs by their
     * data-error-key, and Craft's upload location fields have none — so the
     * error above would show nowhere. Give them one.
     */
    public function handleAfterRenderTemplate(TemplateEvent $event): void
    {
        if ($event->template !== '_components/fieldtypes/Assets/settings.twig') {
            return;
        }

        $event->output = strtr($event->output, [
            'id="default-upload-location-field"' => 'id="default-upload-location-field" data-error-key="defaultUploadLocationSubpath"',
            'id="restricted-location-field"' => 'id="restricted-location-field" data-error-key="restrictedLocationSubpath"',
        ]);
    }

    private function uploadsToBynder(AssetsField $field): bool
    {
        $source = $field->restrictLocation ? $field->restrictedLocationSource : $field->defaultUploadLocationSource;
        if (!$source || !preg_match('/^volume:([a-z0-9\-]+)/', $source, $m)) {
            return false;
        }

        return $this->isBynderVolume(Craft::$app->getVolumes()->getVolumeByUid($m[1]));
    }

    /**
     * Shows the Alternative Text field read-only when Bynder owns it.
     */
    private function lockBynderFields(CreateFieldLayoutFormEvent $event): void
    {
        $asset = $event->element;
        if (!$asset instanceof Asset || !$this->isBynderVolume($asset->getVolumeId() ? $asset->getVolume() : null)) {
            return;
        }
        $lockAlt = $this->bynderOwnsAlt($asset);
        $hasDetails = false;

        $tabs = [];
        foreach ($event->tabs as $tab) {
            $elements = $tab->getElements();
            $swapped = false;
            foreach ($elements as $i => $element) {
                if ($lockAlt && $element instanceof AltField && !$element instanceof BynderAltField) {
                    $elements[$i] = BynderAltField::fromAltField($element);
                    $swapped = true;
                } elseif ($element instanceof AssetTitleField && !$element instanceof BynderTitleField) {
                    $elements[$i] = BynderTitleField::fromTitleField($element);
                    $swapped = true;
                }
            }
            foreach ($elements as $element) {
                $hasDetails = $hasDetails || $element instanceof BynderDetails;
            }
            if ($swapped) {
                // A copy, so the saved field layout is left alone.
                $tab = clone $tab;
                $tab->setElements($elements);
            }
            $tabs[] = $tab;
        }

        // Bynder's details always show; where, is up to the layout.
        if (!$hasDetails && isset($tabs[0])) {
            $tab = clone $tabs[0];
            $tab->setElements([...$tab->getElements(), new BynderDetails(['uid' => StringHelper::UUID()])]);
            $tabs[0] = $tab;
        }
        $event->tabs = $tabs;
    }

    /**
     * Bynder assets with nothing to edit in Craft open read-only, without a
     * Save button: no custom fields, and alternative text owned by Bynder.
     */
    public function handleAuthorizeSave(AuthorizationCheckEvent $event): void
    {
        $asset = $event->element;
        if (!$asset instanceof Asset || !$asset->id || !$this->isBynderVolume($asset->getVolumeId() ? $asset->getVolume() : null)) {
            return;
        }
        if (!$this->hasEditableContent($asset)) {
            $event->authorized = false;
        }
    }

    private function hasEditableContent(Asset $asset): bool
    {
        $layout = $asset->getFieldLayout();
        if ($layout === null) {
            return false;
        }
        foreach ($layout->getTabs() as $tab) {
            foreach ($tab->getElements() as $element) {
                if ($element instanceof CustomField) {
                    return true;
                }
                if ($element instanceof AltField && !$this->bynderOwnsAlt($asset)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Keeps Bynder's title and alternative text when an asset is saved some other way
     * (GraphQL, a plugin, a console script): Bynder owns it.
     */
    public function handleBeforeSave(ModelEvent $event): void
    {
        $asset = $event->sender;
        if (!$asset instanceof Asset || !$asset->id || $asset->getScenario() === Asset::SCENARIO_INDEX) {
            return;
        }
        $row = Plugin::getInstance()->getRecords()->findByAssetId((int)$asset->id);
        if ($row === null) {
            return;
        }

        // Files live in Bynder: no renaming or moving them from Craft.
        $asset->newFilename = null;
        $asset->newFolderId = null;
        $asset->newLocation = null;

        $title = Records::dataOf($row)['title'] ?? null;
        if (is_string($title) && $title !== '') {
            $asset->title = $title;
        }

        // The focus point is set in Bynder too.
        if ($asset->kind === Asset::KIND_IMAGE && array_key_exists('focalPoint', Records::dataOf($row))) {
            $asset->setFocalPoint(Records::focalPointOf($row));
        }

        $alt = $this->bynderOwnsAlt($asset) ? Records::bynderAltOf($row) : false;
        if ($alt !== false) {
            $asset->alt = $alt;
        }
    }

    private function bynderOwnsAlt(Asset $asset): bool
    {
        try {
            $fs = $asset->getVolumeId() ? $asset->getVolume()->getFs() : null;
        } catch (\Throwable) {
            return false;
        }

        return $fs instanceof BynderFs && $fs->isAltManagedInBynder();
    }

    /**
     * @param array<int,array<string,mixed>> $sources
     * @return array<int,array<string,mixed>>
     */
    private function lockSources(array $sources): array
    {
        foreach ($sources as $i => $source) {
            if (($source['data']['fs-type'] ?? null) === BynderFs::class) {
                $sources[$i]['data']['can-upload'] = false;
                $sources[$i]['data']['can-move-to'] = false;
            }
            if (!empty($source['nested']) && is_array($source['nested'])) {
                $sources[$i]['nested'] = $this->lockSources($source['nested']);
            }
        }

        return $sources;
    }

    private function isBynderSource(string $source): bool
    {
        $volume = Collections::volumeForSource($source);
        if ($volume) {
            // A Bynder collection source.
        } elseif (preg_match('/^volume:([a-z0-9\-]+)/', $source, $m)) {
            $volume = Craft::$app->getVolumes()->getVolumeByUid($m[1]);
        } elseif (preg_match('/^folder:([a-z0-9\-]+)/', $source, $m)) {
            $volume = Craft::$app->getAssets()->getFolderByUid($m[1])?->getVolume();
        }

        return $this->isBynderVolume($volume);
    }

    private function isBynderVolume(?Volume $volume): bool
    {
        try {
            return $volume !== null && $volume->getFs() instanceof BynderFs;
        } catch (\Throwable) {
            return false;
        }
    }
}
