<?php
declare(strict_types=1);

/**
 * Soft UI helper: upload button that fills an existing URL input via /media/upload (library).
 */
final class MediaUrlField
{
    /**
     * HTML snippet (button + hidden file + tiny script) targeting input[name=$inputName].
     */
    public static function buttonFor(string $inputName, array $opts = []): string
    {
        if (!ModuleManager::isEnabled('media') || !Auth::check()) {
            return '';
        }
        Assets::need('media');
        $inputName = preg_replace('/[^a-zA-Z0-9_\\[\\]-]/', '', $inputName) ?? '';
        if ($inputName === '') {
            return '';
        }
        $uid = 'media-url-' . substr(sha1($inputName . microtime(true)), 0, 10);
        $ownerTable = (string)($opts['owner_table'] ?? MediaOwners::LIBRARY);
        $ownerId = (int)($opts['owner_id'] ?? 0);
        $kind = (string)($opts['kind'] ?? 'image');
        $label = (string)($opts['label'] ?? t('media.url_field.upload'));
        ob_start();
        ?>
<span class="media-url-field" data-media-url-field="<?= e($uid) ?>">
  <button type="button" class="btn-secondary media-url-field-btn" data-media-url-pick><?= e($label) ?></button>
  <input type="file" accept="image/jpeg,image/png,image/webp" hidden class="media-url-field-file">
  <span class="muted media-url-field-status" hidden></span>
</span>
<script>
(function () {
  var root = document.querySelector('[data-media-url-field="<?= e($uid) ?>"]');
  if (!root || root.getAttribute('data-bound') === '1') return;
  root.setAttribute('data-bound', '1');
  var btn = root.querySelector('[data-media-url-pick]');
  var file = root.querySelector('.media-url-field-file');
  var status = root.querySelector('.media-url-field-status');
  var inputName = <?= json_encode($inputName, JSON_UNESCAPED_UNICODE) ?>;
  var ownerTable = <?= json_encode($ownerTable, JSON_UNESCAPED_UNICODE) ?>;
  var ownerId = <?= (int)$ownerId ?>;
  var kind = <?= json_encode($kind, JSON_UNESCAPED_UNICODE) ?>;
  function targetInput() {
    var form = root.closest('form');
    var scope = form || document;
    return scope.querySelector('input[name="' + inputName + '"]');
  }
  if (!btn || !file) return;
  btn.addEventListener('click', function () { file.click(); });
  file.addEventListener('change', function () {
    var f = file.files && file.files[0] ? file.files[0] : null;
    if (!f) return;
    var fd = new FormData();
    fd.append('file', f);
    fd.append('owner_table', ownerTable);
    fd.append('owner_id', String(ownerId));
    fd.append('kind', kind);
    fd.append('visibility', 'public');
    if (status) { status.hidden = false; status.textContent = <?= json_encode(t('media.url_field.uploading'), JSON_UNESCAPED_UNICODE) ?>; }
    fetch('/media/upload', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        if (!res.ok || !res.j || !res.j.ok) {
          throw new Error((res.j && (res.j.error || res.j.message)) || 'upload failed');
        }
        var url = (res.j.public_url || (res.j.item && res.j.item.public_url) || '');
        var input = targetInput();
        if (input && url) {
          input.value = url;
          input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (status) { status.textContent = <?= json_encode(t('media.url_field.done'), JSON_UNESCAPED_UNICODE) ?>; }
        file.value = '';
      })
      .catch(function (e) {
        if (status) { status.textContent = e && e.message ? e.message : 'error'; }
        file.value = '';
      });
  });
})();
</script>
        <?php
        return (string)ob_get_clean();
    }
}
