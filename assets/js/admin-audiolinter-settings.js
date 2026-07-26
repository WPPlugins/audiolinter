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

  function init() {
    var buttons = document.querySelectorAll(SELECTOR);

    Array.prototype.forEach.call(buttons, function (button) {
      button.addEventListener('click', function () {
        toggleSecret(button);
      });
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
