<?php

namespace b10k\bynderassets;

use b10k\bynderassets\conditions\BynderValueConditionRule;
use b10k\bynderassets\fieldlayoutelements\BynderDetails;
use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\behaviors\AssetQueryBehavior;
use b10k\bynderassets\services\Changes;
use b10k\bynderassets\services\Collections;
use b10k\bynderassets\services\Details;
use b10k\bynderassets\services\Guard;
use b10k\bynderassets\services\Records;
use b10k\bynderassets\services\Sync;
use b10k\bynderassets\services\Urls;
use b10k\bynderassets\services\Setup;
use b10k\bynderassets\services\Usage;
use b10k\bynderassets\services\Webhooks;
use b10k\bynderassets\utilities\BynderUtility;
use b10k\bynderassets\web\assets\cp\CpAsset;
use Craft;
use craft\base\Model;
use craft\base\Element;
use craft\base\Plugin as BasePlugin;
use craft\elements\Asset;
use craft\fields\Assets as AssetsField;
use craft\models\FieldLayout;
use craft\db\Query;
use craft\elements\db\AssetQuery;
use craft\base\conditions\BaseCondition;
use craft\elements\conditions\assets\AssetCondition;
use craft\events\DefineBehaviorsEvent;
use craft\events\RegisterConditionRulesEvent;
use craft\events\DefineFieldLayoutElementsEvent;
use craft\elements\db\ElementQuery;
use craft\events\PluginEvent;
use craft\events\PopulateElementsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\Fs;
use craft\services\Plugins;
use craft\helpers\UrlHelper;
use craft\services\ProjectConfig;
use craft\services\Utilities;
use craft\services\Volumes;
use craft\controllers\AssetsController;
use craft\web\Controller;
use craft\web\View;
use yii\base\Event;

/**
 * Bynder Assets — Bynder as a volume in Craft's own Assets.
 *
 * A Bynder filesystem gives a volume whose assets are references to Bynder:
 * no files are copied, URLs and transforms go to Bynder's CDN, and a sync
 * keeps the references in step with the portal.
 *
 * @property-read Records $records
 * @property-read Sync $sync
 * @property-read Urls $urls
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.6.0';
    public bool $hasCpSettings = true;

    private ?BynderProvider $provider = null;

    /**
     * @return array<string,mixed>
     */
    public static function config(): array
    {
        return [
            'components' => [
                'records' => Records::class,
                'sync' => Sync::class,
                'urls' => Urls::class,
                'guard' => Guard::class,
                'collections' => Collections::class,
                'usage' => Usage::class,
                'webhooks' => Webhooks::class,
                'setup' => Setup::class,
                'changes' => Changes::class,
                'details' => Details::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        // A ready “Bynder” filesystem and volume, reading their connection from `.env`.
        // Not in afterInstall(): until the install has finished, Craft treats this
        // plugin as uninstalled and would save the filesystem as a missing one.
        Event::on(Plugins::class, Plugins::EVENT_AFTER_INSTALL_PLUGIN, function(PluginEvent $event): void {
            if ($event->plugin === $this) {
                $this->getSetup()->install();
            }
        });

        Event::on(Fs::class, Fs::EVENT_REGISTER_FILESYSTEM_TYPES, static function (RegisterComponentTypesEvent $event): void {
            $event->types[] = BynderFs::class;
        });

        // A new Bynder volume, or changed filters arriving with a deploy: sync on its own.
        $syncChanged = function(): void {
            try {
                $this->getSync()->syncChangedVolumes();
            } catch (\Throwable $e) {
                Craft::warning("Couldn’t queue a Bynder sync: {$e->getMessage()}", __METHOD__);
            }
        };
        Event::on(Volumes::class, Volumes::EVENT_AFTER_SAVE_VOLUME, $syncChanged);
        Event::on(ProjectConfig::class, ProjectConfig::EVENT_AFTER_APPLY_CHANGES, $syncChanged);

        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, static function (RegisterComponentTypesEvent $event): void {
            $event->types[] = BynderUtility::class;
        });

        // Assets index: “Sync with Bynder” instead of “Upload files” on Bynder volumes.
        if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            Craft::$app->onInit(function(): void {
                $user = Craft::$app->getUser();
                if ($user->getIsGuest() || Craft::$app->getRequest()->getAcceptsJson()) {
                    return;
                }
                $view = Craft::$app->getView();
                $view->registerAssetBundle(CpAsset::class);
                $view->registerJsWithVars(fn($config) => "window.BynderAssetsCp = $config;", [[
                    'canSync' => $user->checkPermission('utility:' . BynderUtility::id()),
                ]], View::POS_HEAD);
                $view->registerTranslations('bynder-assets', [
                    'Sync with Bynder',
                    'Sync queued.',
                    'Couldn’t sync with Bynder.',
                    'The sync is taking long. Check the queue.',
                    '{count, plural, one{# asset} other{# assets}} updated from Bynder.',
                    'This asset was changed in Bynder. Reload to see the new version.',
                ]);
            });
        }

        // “Bynder details” for asset field layouts: Bynder's data in the content area.
        Event::on(FieldLayout::class, FieldLayout::EVENT_DEFINE_UI_ELEMENTS, static function(DefineFieldLayoutElementsEvent $event): void {
            if ($event->sender instanceof FieldLayout && $event->sender->type === Asset::class) {
                $event->elements[] = BynderDetails::class;
            }
        });

        // Bynder's tags and metaproperties as filters in the Assets index (and every asset condition).
        Event::on(AssetCondition::class, BaseCondition::EVENT_REGISTER_CONDITION_RULES, function(RegisterConditionRulesEvent $event): void {
            try {
                $names = $this->getRecords()->valueNames();
                $hasTags = $this->getRecords()->valuesOf(Records::TAGS) !== [];
            } catch (\Throwable) {
                return;
            }
            if ($hasTags) {
                $event->conditionRules[] = ['class' => BynderValueConditionRule::class, 'metaproperty' => Records::TAGS];
            }
            foreach ($names as $name) {
                $event->conditionRules[] = ['class' => BynderValueConditionRule::class, 'metaproperty' => $name];
            }
        });

        Event::on(Asset::class, Asset::EVENT_BEFORE_DEFINE_URL, [$this->getUrls(), 'handleBeforeDefineUrl']);
        Event::on(Assets::class, Assets::EVENT_DEFINE_THUMB_URL, [$this->getUrls(), 'handleThumbUrl']);

        // Files are managed in Bynder: no upload, replace, rename, move, edit or delete in Craft.
        $guard = $this->getGuard();
        // Bynder collections as sources; registered first so the guard locks them too.
        Event::on(Asset::class, Element::EVENT_REGISTER_SOURCES, [$this->getCollections(), 'handleSources']);
        Event::on(AssetQuery::class, Query::EVENT_DEFINE_BEHAVIORS, static function(DefineBehaviorsEvent $event): void {
            $event->behaviors['bynderAssets'] = AssetQueryBehavior::class;
        });
        Event::on(Asset::class, Element::EVENT_REGISTER_SOURCES, [$guard, 'handleSources']);
        Event::on(Asset::class, Element::EVENT_REGISTER_ACTIONS, [$guard, 'handleActions']);
        Event::on(Asset::class, Element::EVENT_DEFINE_ACTION_MENU_ITEMS, [$guard, 'handleActionMenuItems']);
        Event::on(AssetsController::class, Controller::EVENT_BEFORE_ACTION, [$guard, 'handleBeforeAssetsAction']);
        Event::on(FieldLayout::class, FieldLayout::EVENT_CREATE_FORM, [$guard, 'handleCreateForm']);
        Event::on(Asset::class, Element::EVENT_BEFORE_SAVE, [$guard, 'handleBeforeSave']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, [$guard, 'handleAuthorizeSave']);
        Event::on(Asset::class, Element::EVENT_DEFINE_METADATA, [$this->getDetails(), 'handleMetadata']);
        Event::on(AssetsField::class, Model::EVENT_AFTER_VALIDATE, [$guard, 'handleAssetsFieldValidate']);
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Event::on(View::class, View::EVENT_AFTER_RENDER_TEMPLATE, [$guard, 'handleAfterRenderTemplate']);
        }

        // Tell Bynder where its assets are used (only for volumes with an integration ID).
        $usage = $this->getUsage();
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [$usage, 'handleAfterSave']);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, [$usage, 'handleAfterDelete']);
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, [$usage, 'handleAfterSave']);

        // One query for the Bynder data of every asset on a page, not one per asset.
        Event::on(AssetQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS, function (PopulateElementsEvent $event): void {
            $ids = [];
            foreach ($event->elements as $element) {
                if ($element instanceof Asset && $element->id) {
                    $ids[] = (int)$element->id;
                }
            }
            if ($ids !== []) {
                $this->getRecords()->prime($ids);
            }
        });
    }

    public function getProvider(): BynderProvider
    {
        return $this->provider ??= new BynderProvider();
    }

    public function getRecords(): Records
    {
        /** @var Records */
        return $this->get('records');
    }

    public function getSync(): Sync
    {
        /** @var Sync */
        return $this->get('sync');
    }

    public function getCollections(): Collections
    {
        /** @var Collections */
        return $this->get('collections');
    }

    public function getGuard(): Guard
    {
        /** @var Guard */
        return $this->get('guard');
    }

    public function getWebhooks(): Webhooks
    {
        /** @var Webhooks */
        return $this->get('webhooks');
    }

    public function getUsage(): Usage
    {
        /** @var Usage */
        return $this->get('usage');
    }

    public function getUrls(): Urls
    {
        /** @var Urls */
        return $this->get('urls');
    }

    public function getDetails(): Details
    {
        /** @var Details */
        return $this->get('details');
    }

    public function getChanges(): Changes
    {
        /** @var Changes */
        return $this->get('changes');
    }

    public function getSetup(): Setup
    {
        /** @var Setup */
        return $this->get('setup');
    }

    /**
     * Bynder volumes and filesystems go with the plugin; files in Bynder stay.
     */
    protected function beforeUninstall(): void
    {
        $this->getSetup()->uninstall();
    }

    /**
     * Settings live where they belong: each Bynder filesystem holds its
     * portal's setup, and Utilities → Bynder the day-to-day. The plugin's
     * own “Settings” link leads there.
     */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('utilities/' . BynderUtility::id()));
    }
}
