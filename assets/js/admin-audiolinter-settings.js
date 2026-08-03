/**
 * Settings screen: reveal/hide toggles for masked secret fields.
 *
 * The API key and the webhook token used to render as `type="text"`, so both
 * sat on screen in the clear — visible in screenshots, screen shares and
 * support tickets. They are masked now; this restores the ability to read them
 * back deliberately (SEC-14).
 */
(function () {
  'use strict';

  var SELECTOR = '[data-audiolinter-secret-toggle]';

  function toggleSecret(button) {
    var fieldId = button.getAttribute('data-audiolinter-secret-toggle');
    var field = document.getElementById(fieldId);

    if (!field) {
      return;
    }

    var revealed = field.type === 'text';
    field.type = revealed ? 'password' : 'text';
    button.setAttribute('aria-pressed', revealed ? 'false' : 'true');

    var label = revealed
      ? button.getAttribute('data-label-show')
      : button.getAttribute('data-label-hide');

    if (label) {
      button.textContent = label;
    }
  }

  /**
   * Rotates the webhook token.
   *
   * The token used to be generated only when missing, so an exposed one could
   * be replaced only by editing the database — impossible on managed hosting
   * without WP-CLI (SEC-14).
   */
  function rotateToken(button) {
    var config = window.AudioLinterSettingsData || {};
    var field = document.getElementById('audiolinter_webhook_token');
    var feedback = document.querySelector('.audiolinter-rotate-feedback');
    var originalLabel = button.textContent;

    if (!config.restBaseUrl || !config.nonce || !field) {
      return;
    }

    button.disabled = true;
    button.textContent = config.rotatingLabel || 'Generating…';

    if (feedback) {
      feedback.textContent = '';
    }

    var base = String(config.restBaseUrl).replace(/\/?$/, '/');

    window
      .fetch(base + 'audiolinter/v1/webhook-token/rotate', {
        method: 'POST',
        headers: { 'X-WP-Nonce': config.nonce },
        credentials: 'same-origin'
      })
      .then(function (response) {
        return response.json().then(function (payload) {
          return { ok: response.ok, payload: payload };
        });
      })
      .then(function (result) {
        if (!result.ok || !result.payload || result.payload.success !== true) {
          throw new Error('rotation failed');
        }

        field.value = result.payload.webhook_token || '';

        if (feedback) {
          feedback.textContent = result.payload.message || '';
        }
      })
      .catch(function () {
        if (feedback) {
          feedback.textContent =
            config.rotateFailedLabel ||
            'Could not generate a new token. Please try again.';
        }
      })
      .finally(function () {
        button.disabled = false;
        button.textContent = originalLabel;
      });
  }

  /**
   * Opens the hosted checkout from the permanent upgrade entry point.
   *
   * The URL is minted by the backend rather than read from a stored setting:
   * a static checkout link carries no `checkout[custom][api_key]`, so the
   * payment succeeds, the webhook rejects the event for lack of a key, and the
   * customer pays without being upgraded (AUD-E-002). Only the backend can
   * attach the key belonging to this site.
   */
  function openCheckout(button) {
    var config = window.AudioLinterSettingsData || {};
    // Scoped to the button that was pressed: the same handler serves the plan
    // card and the insights panel, and a failure message belongs next to the
    // control the user just used, not in whichever card happens to be first.
    var container = button.closest ? button.closest('.audiolinter-plan-upgrade, .audiolinter-upsell') : null;
    var status = container
      ? container.querySelector('.audiolinter-plan-upgrade__status')
      : document.querySelector('.audiolinter-plan-upgrade__status');
    var originalLabel = button.textContent;
    var plan = button.getAttribute('data-audiolinter-upgrade') || 'pro_monthly';

    if (!config.restBaseUrl || !config.nonce) {
      return;
    }

    button.disabled = true;
    button.textContent = config.checkoutLoadingLabel || 'Opening checkout…';

    if (status) {
      status.textContent = '';
    }

    var base = String(config.restBaseUrl).replace(/\/?$/, '/');

    window
      .fetch(base + 'audiolinter/v1/billing/checkout', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce
        },
        body: JSON.stringify({ plan: plan })
      })
      .then(function (response) {
        return response.json().then(function (payload) {
          return { ok: response.ok, payload: payload || {} };
        });
      })
      .then(function (result) {
        var url = result.ok && result.payload ? result.payload.checkout_url : '';

        if (typeof url === 'string' && url !== '') {
          // New tab: the admin keeps their settings screen, and a blocked
          // popup still leaves them somewhere sensible.
          window.open(url, '_blank', 'noopener,noreferrer');
          return;
        }

        if (status) {
          status.textContent =
            (result.payload && result.payload.message) ||
            config.checkoutFailedLabel ||
            'Could not open the checkout. Please try again.';
        }
      })
      .catch(function () {
        if (status) {
          status.textContent =
            config.checkoutFailedLabel ||
            'Could not open the checkout. Please try again.';
        }
      })
      .finally(function () {
        button.disabled = false;
        button.textContent = originalLabel;
      });
  }

  function init() {
    var buttons = document.querySelectorAll(SELECTOR);

    Array.prototype.forEach.call(buttons, function (button) {
      button.addEventListener('click', function () {
        toggleSecret(button);
      });
    });

    // Delegated: the plan card's button exists at load, but the one in the
    // insights panel is rendered when the panel opens. A direct binding would
    // catch the first and miss the second entirely.
    document.addEventListener('click', function (event) {
      var target = event.target;
      var button = target && target.closest ? target.closest('[data-audiolinter-upgrade]') : null;

      if (button) {
        event.preventDefault();
        openCheckout(button);
      }
    });

    var rotateButton = document.querySelector('[data-audiolinter-rotate-token]');

    if (rotateButton) {
      rotateButton.addEventListener('click', function () {
        rotateToken(rotateButton);
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
