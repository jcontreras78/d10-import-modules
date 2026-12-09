(function (Drupal) {
  'use strict';

  Drupal.behaviors.gtwCopyRedirectUri = {
    attach: function (context) {
      var buttons = context.querySelectorAll('.gtw-copy-button');
      buttons.forEach(function (button) {
        if (button.dataset.gtwBound) {
          return;
        }
        button.dataset.gtwBound = 'true';
        setIcon(button, button.getAttribute('data-icon') || 'copy');
        button.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          var value = button.getAttribute('data-copy-value') || '';
          if (!value) {
            return;
          }
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(function () {
              setCopiedState(button);
            }).catch(function () {
              fallbackCopy(button, value);
            });
          } else {
            fallbackCopy(button, value);
          }
        });
      });

      function fallbackCopy(button, value) {
        var temp = document.createElement('textarea');
        temp.value = value;
        temp.setAttribute('readonly', 'readonly');
        temp.style.position = 'absolute';
        temp.style.left = '-9999px';
        document.body.appendChild(temp);
        temp.select();
        try {
          document.execCommand('copy');
        } catch (e) {}
        document.body.removeChild(temp);
        setCopiedState(button);
      }

      function setCopiedState(button) {
        var original = button.getAttribute('data-icon') || 'copy';
        var successIcon = button.getAttribute('data-icon-success') || 'check';
        setIcon(button, successIcon, 'Copied');
        button.classList.add('is-copied');
        window.setTimeout(function () {
          setIcon(button, original, 'Copy');
          button.classList.remove('is-copied');
        }, 1800);
      }

      function setIcon(button, name, label) {
        var svg = name === 'check'
          ? '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M7.7 13.3 4.4 10l-1.4 1.4 4.7 4.7L17 6.8 15.6 5.4z"/></svg>'
          : '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M6 2h9a2 2 0 0 1 2 2v9h-2V4H6V2zm-3 4h9a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2zm0 2v9h9V8H3z"/></svg>';
        var text = label || 'Copy';
        button.innerHTML = svg + '<span class="visually-hidden">' + text + '</span>';
      }
    }
  };
})(Drupal);
