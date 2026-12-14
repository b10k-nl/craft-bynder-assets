/**
 * Bynder in the control panel:
 *
 * - Assets index: on Bynder volumes, “Sync with Bynder” instead of “Upload
 *   files” (files are managed in Bynder).
 * - Utilities → Bynder: “Sync now” waits for the sync and updates the page
 *   in place.
 */
(function () {
  if (!window.Craft || !window.Garnish) {
    return;
  }

  const FS_TYPE = 'b10k\\bynderassets\\fs\\BynderFs';
  const POLL_MS = 2000;
  const POLL_LIMIT_MS = 10 * 60 * 1000;
  const config = window.BynderAssetsCp || {};
  const t = (message, params) => Craft.t('bynder-assets', message, params);

  /**
   * Queues a sync and waits for it to finish.
   *
   * @param {Object} volume `{ volumeId }` or `{ volumeUid }`
   * @returns {Promise<{ok: boolean, message: string}>}
   */
  async function syncAndWait(volume) {
    const { data } = await Craft.sendActionRequest('POST', 'bynder-assets/utility/sync', { data: volume });
    Craft.cp.displayNotice(data.message || t('Sync queued.'));
    if (Craft.cp.runQueue) {
      Craft.cp.runQueue();
    }

    const queuedAt = data.queuedAt || Math.floor(Date.now() / 1000);
    const started = Date.now();
    while (Date.now() - started < POLL_LIMIT_MS) {
      await new Promise((resolve) => setTimeout(resolve, POLL_MS));
      const { data: status } = await Craft.sendActionRequest('POST', 'bynder-assets/utility/sync-status', { data: volume });
      if (status.failedAt && status.failedAt >= queuedAt) {
        return { ok: false, message: status.failure || t('Couldn’t sync with Bynder.') };
      }
      if (status.time && status.time >= queuedAt) {
        return { ok: !(status.errors && status.errors.length), message: status.summary };
      }
    }

    return { ok: false, message: t('The sync is taking long. Check the queue.') };
  }

  function report(result) {
    if (result.ok) {
      Craft.cp.displaySuccess(result.message);
    } else {
      Craft.cp.displayError(result.message);
    }
  }

  function errorMessage(e) {
    return (e && e.response && e.response.data && e.response.data.message) || t('Couldn’t sync with Bynder.');
  }

  // Assets index
  // ---------------------------------------------------------------------------

  if (Craft.AssetIndex) {
    const volumeUid = (index) => {
      const key = (index.$source && index.$source.data('key')) || '';
      const match = key.match(/^volume:([a-z0-9-]+)/) || key.match(/^bynder:([a-z0-9-]+):/);
      return match ? match[1] : null;
    };

    const apply = (index) => {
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
      $button.on('click', async () => {
        $button.addClass('loading').prop('disabled', true);
        try {
          const result = await syncAndWait({ volumeUid: uid });
          index.updateElements();
          report(result);
        } catch (e) {
          Craft.cp.displayError(errorMessage(e));
        } finally {
          $button.removeClass('loading').prop('disabled', false);
        }
      });
      index.$uploadButton.after($button);
      index.$bynderSync = $button;
    };

    Garnish.on(Craft.AssetIndex, 'selectSource', (ev) => apply(ev.target));

    // An index that was set up before this script ran.
    $(() => {
      if (Craft.elementIndex instanceof Craft.AssetIndex) {
        apply(Craft.elementIndex);
      }
    });
  }

  // Utilities → Bynder
  // ---------------------------------------------------------------------------

  /** Reloads the utility's content without leaving the page. */
  async function refreshUtility() {
    const $current = $('#bynder-utility');
    if (!$current.length) {
      return;
    }
    const response = await fetch(window.location.href, { credentials: 'same-origin' });
    const html = new DOMParser().parseFromString(await response.text(), 'text/html');
    const fresh = html.getElementById('bynder-utility');
    if (fresh) {
      $current.replaceWith(fresh);
      Craft.initUiElements($(fresh));
    }
  }

  $(document).on('submit', '#bynder-utility form', async function (ev) {
    const action = $(this).find('input[name="action"]').val();
    if (action !== 'bynder-assets/utility/sync') {
      return;
    }
    ev.preventDefault();

    const $button = $(this).find('button[type="submit"]');
    $button.addClass('loading').prop('disabled', true);
    try {
      const result = await syncAndWait({ volumeId: $(this).find('input[name="volumeId"]').val() });
      await refreshUtility();
      report(result);
    } catch (e) {
      Craft.cp.displayError(errorMessage(e));
      $button.removeClass('loading').prop('disabled', false);
    }
  });

  // Changes from Bynder
  // ---------------------------------------------------------------------------
  // Every 15 seconds, like Craft's element editor asking for recent activity:
  // the Assets index refreshes itself, an open asset says it changed.

  const CHANGES_MS = 15000;
  let since = 0;
  let toldAboutThisAsset = false;

  function bynderIndex() {
    const index = Craft.elementIndex;
    return Craft.AssetIndex && index instanceof Craft.AssetIndex && index.$source && index.$source.data('fs-type') === FS_TYPE
      ? index
      : null;
  }

  function openAssetId() {
    const match = window.location.pathname.match(/\/assets\/edit\/(\d+)/);
    return match ? Number(match[1]) : null;
  }

  /**
   * Open asset slideouts showing an asset that changed in Bynder. One with
   * unsaved edits is left alone; the rest reload with Bynder's new data.
   */
  function refreshSlideouts(ids) {
    const instances = (Craft.Slideout && Craft.Slideout.instances) || {};
    Object.values(instances).forEach((slideout) => {
      const editor = slideout && slideout.elementEditor;
      if (!editor || !slideout.isOpen || typeof slideout.reload !== 'function') {
        return;
      }
      const id = Number(editor.settings.canonicalId || editor.settings.elementId);
      if (!ids.includes(id) || (typeof slideout.isDirty === 'function' && slideout.isDirty())) {
        return;
      }
      slideout.reload();
    });
  }

  async function checkChanges() {
    const index = bynderIndex();
    const assetId = openAssetId();
    if (document.visibilityState === 'visible' && (index || assetId)) {
      try {
        const { data } = await Craft.sendActionRequest('POST', 'bynder-assets/changes', {
          params: { dontExtendSession: 1 },
          data: { since },
        });
        const ids = (data.assetIds || []).map(Number);
        if (since && ids.length) {
          refreshSlideouts(ids);
          if (index) {
            index.updateElements();
            Craft.cp.displayNotice(t('{count, plural, one{# asset} other{# assets}} updated from Bynder.', { count: ids.length }));
          }
          if (assetId && !toldAboutThisAsset && ids.includes(assetId)) {
            toldAboutThisAsset = true;
            Craft.cp.displayNotice(t('This asset was changed in Bynder. Reload to see the new version.'));
          }
        }
        since = data.now || since;
      } catch (e) {
        // Signed out, offline or a hiccup: try again next time.
      }
    }
    setTimeout(checkChanges, CHANGES_MS);
  }

  $(() => setTimeout(checkChanges, 1000));

  // Bynder images are edited in Bynder: no “Edit Image” on their preview.
  // Craft adds the button without an event to remove it server-side, so it's
  // taken out here; the image editor itself refuses Bynder assets anyway.
  function hideEditImage() {
    document.querySelectorAll('[data-bynder-asset]').forEach((marker) => {
      for (let el = marker.parentElement; el && el !== document.body; el = el.parentElement) {
        const buttons = el.querySelectorAll('.image-actions .edit-btn');
        if (buttons.length) {
          buttons.forEach((button) => button.remove());
          break;
        }
        if (el.querySelector('.preview-thumb-container')) {
          break;
        }
      }
    });
  }

  let hidePending = false;
  $(() => {
    hideEditImage();
    new MutationObserver(() => {
      if (!hidePending) {
        hidePending = true;
        requestAnimationFrame(() => {
          hidePending = false;
          hideEditImage();
        });
      }
    }).observe(document.body, { childList: true, subtree: true });
  });
})();
