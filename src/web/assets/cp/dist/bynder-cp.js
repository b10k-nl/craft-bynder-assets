/**
 * Bynder volumes in the Assets index: no “Upload files” (files are managed
 * in Bynder) and, in its place, “Sync with Bynder”.
 */
(function () {
  if (!window.Craft || !Craft.AssetIndex || !window.Garnish) {
    return;
  }

  const FS_TYPE = 'b10k\\bynderassets\\fs\\BynderFs';
  const POLL_MS = 2000;
  const POLL_LIMIT_MS = 10 * 60 * 1000;
  const config = window.BynderAssetsCp || {};
  const t = (message, params) => Craft.t('bynder-assets', message, params);

  function volumeUid(index) {
    const key = (index.$source && index.$source.data('key')) || '';
    const match = key.match(/^volume:([a-z0-9-]+)/) || key.match(/^bynder:([a-z0-9-]+):/);
    return match ? match[1] : null;
  }

  async function sync(index, uid, $button) {
    $button.addClass('loading').prop('disabled', true);
    try {
      const { data } = await Craft.sendActionRequest('POST', 'bynder-assets/utility/sync', {
        data: { volumeUid: uid },
      });
      Craft.cp.displayNotice(data.message || t('Sync queued.'));
      if (Craft.cp.runQueue) {
        Craft.cp.runQueue();
      }

      const queuedAt = data.queuedAt || Math.floor(Date.now() / 1000);
      const started = Date.now();
      while (Date.now() - started < POLL_LIMIT_MS) {
        await new Promise((resolve) => setTimeout(resolve, POLL_MS));
        const { data: status } = await Craft.sendActionRequest('POST', 'bynder-assets/utility/sync-status', {
          data: { volumeUid: uid },
        });
        if (status.failedAt && status.failedAt >= queuedAt) {
          Craft.cp.displayError(status.failure || t('Couldn’t sync with Bynder.'));
          return;
        }
        if (status.time && status.time >= queuedAt) {
          index.updateElements();
          if (status.errors && status.errors.length) {
            Craft.cp.displayError(status.summary);
          } else {
            Craft.cp.displaySuccess(status.summary);
          }
          return;
        }
      }
    } catch (e) {
      Craft.cp.displayError((e.response && e.response.data && e.response.data.message) || t('Couldn’t sync with Bynder.'));
    } finally {
      $button.removeClass('loading').prop('disabled', false);
    }
  }

  function apply(index) {
    if (index.$bynderSync) {
      index.$bynderSync.remove();
      index.$bynderSync = null;
    }
    if (!index.$source || index.$source.data('fs-type') !== FS_TYPE) {
      return;
    }

    if (index.$uploadButton) {
      index.$uploadButton.addClass('hidden');
    }

    const uid = volumeUid(index);
    if (!config.canSync || index.settings.context !== 'index' || !uid || !index.$uploadButton) {
      return;
    }

    const $button = $('<button/>', {
      type: 'button',
      class: 'btn',
      'data-icon': 'arrows-rotate',
      text: t('Sync with Bynder'),
    });
    $button.on('click', () => sync(index, uid, $button));
    index.$uploadButton.after($button);
    index.$bynderSync = $button;
  }

  Garnish.on(Craft.AssetIndex, 'selectSource', (ev) => apply(ev.target));

  // An index that was set up before this script ran.
  $(() => {
    if (Craft.elementIndex instanceof Craft.AssetIndex) {
      apply(Craft.elementIndex);
    }
  });
})();
