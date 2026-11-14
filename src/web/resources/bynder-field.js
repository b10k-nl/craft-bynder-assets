/**
 * Bynder picker for the b10k DAM field, built on Universal Compact View.
 * https://developers.bynder.com/universal-compact-view
 */
(function (window) {
  'use strict';

  const TYPES = { IMAGE: 'image', VIDEO: 'video', DOCUMENT: 'document', AUDIO: 'audio' };

  function fileUrl(files, name) {
    return files && files[name] && files[name].url ? files[name].url : null;
  }

  function preview(asset, derivatives) {
    const files = asset.files || {};
    const url = fileUrl(files, derivatives.url) || fileUrl(files, 'webImage') || asset.originalUrl || null;
    const extensions = Array.isArray(asset.extensions) ? asset.extensions : [];

    return {
      id: String(asset.databaseId || asset.id || ''),
      name: asset.name || String(asset.databaseId || asset.id || ''),
      type: TYPES[String(asset.type || '').toUpperCase()] || 'document',
      thumbnailUrl: fileUrl(files, derivatives.thumbnail) || fileUrl(files, 'thumbnail') || url,
      width: asset.width || null,
      height: asset.height || null,
      extension: extensions[0] || null,
      limitedUse: !!asset.isLimitedUse,
    };
  }

  /** UCV preselects by its own id, which saved assets keep in data.ucvId. */
  function ucvIds(field) {
    return field.items
      .map((item) => (item.provider ? item.data && item.data.ucvId : item.id))
      .filter(Boolean);
  }

  window.B10kDam.registerProvider('bynder', {
    open(config, field, done) {
      const picker = config.picker || {};

      window.B10kDam.loadScript(picker.scriptUrl)
        .then(() => {
          const ucv = window.BynderCompactView;
          // The docs use both spellings across UCV versions.
          const open = ucv && (ucv.Open || ucv.open);
          if (typeof open !== 'function') {
            throw new Error('The UCV script loaded, but BynderCompactView.Open() is missing. Keys: ' + Object.keys(ucv || {}).join(', '));
          }

          open.call(ucv, {
            portal: { url: picker.portal, editable: false },
            mode: config.maxAssets === 1 ? 'SingleSelect' : 'MultiSelect',
            assetTypes: (config.allowedTypes || ['image']).map((type) => type.toUpperCase()),
            language: picker.language || 'en_US',
            hideExternalAccess: !!picker.hideExternalAccess,
            selectedAssets: ucvIds(field),
            onSuccess(assets) {
              console.debug('[Bynder Assets] UCV payload', assets);
              done((assets || []).map((asset) => ({
                payload: asset,
                preview: preview(asset, picker.derivatives || {}),
              })));
            },
          });
        })
        .catch((error) => {
          console.error('[Bynder Assets] Could not open the picker. Script: ' + picker.scriptUrl, error);
          Craft.cp.displayError(picker.loadError || 'Couldn’t load the Bynder picker.');
        });
    },
  });
})(window);
