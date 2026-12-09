<?php
declare(strict_types=1);
/** @var array<string,string> $row */
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.policy.title') ?></legend>
    <?php
    $fields = [
        'audience' => 'social.policy.audience',
        'topics' => 'social.policy.topics',
        'tone' => 'social.policy.tone',
        'allow_phrases' => 'social.policy.allow_phrases',
        'deny_phrases' => 'social.policy.deny_phrases',
        'content_limits' => 'social.policy.content_limits',
        'length_hints' => 'social.policy.length_hints',
        'link_hashtag_cta' => 'social.policy.link_hashtag_cta',
    ];
    foreach ($fields as $k => $label): ?>
      <label><?= te($label) ?>
        <textarea name="<?= e($k) ?>" rows="3"><?= e((string)($row[$k] ?? '')) ?></textarea>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
  </div>
</form>
