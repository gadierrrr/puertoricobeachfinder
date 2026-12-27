<?php
/** Behavior for [data-shelf-compare] buttons, printed once per page. Expects: $lang */
if (defined('BEACH_PLAN_ACTIONS_SCRIPT')) {
    return;
}
define('BEACH_PLAN_ACTIONS_SCRIPT', true);
?>
<script <?= cspNonceAttr() ?>>
(function () {
  var text = <?= json_encode([
      'add' => trustText('compare_add', $lang),
      'added' => trustText('compare_added', $lang),
      'full' => trustText('compare_full', $lang),
  ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  function sync() {
    if (!window.BFShelf) return;
    document.querySelectorAll('[data-shelf-compare]').forEach(function (button) {
      var on = window.BFShelf.compare.has(button.dataset.shelfCompare);
      button.setAttribute('aria-pressed', on ? 'true' : 'false');
      var label = button.querySelector('[data-shelf-label]');
      if (label) label.textContent = on ? text.added : text.add;
    });
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-shelf-compare]');
    if (!button || !window.BFShelf) return;
    var result = window.BFShelf.compare.toggle({
      id: button.dataset.shelfCompare, name: button.dataset.name, image: button.dataset.image
    });
    if (result === 'full' && typeof window.showToast === 'function') window.showToast(text.full, 'warning', 3500);
    sync();
  });
  document.addEventListener('bf:shelf', sync);
  document.addEventListener('DOMContentLoaded', sync);
  window.addEventListener('pageshow', sync);
  sync();
  window.bfSyncShelfButtons = sync;
})();
</script>
