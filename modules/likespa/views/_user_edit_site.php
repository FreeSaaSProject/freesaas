<?php
declare(strict_types=1);
/** @var array $user */
?>
<h2 class="form-section-title"><?= te('likespa.user_edit.sec_site') ?></h2>
<label><?= te('likespa.user_edit.tips_link') ?>
  <input name="link_ok" type="url" value="<?= e((string)($user['link_ok'] ?? '')) ?>" placeholder="https://…">
</label>
<label><?= te('likespa.user_edit.photo') ?>
  <input name="photo" value="<?= e((string)($user['photo'] ?? '')) ?>" placeholder="/media/o/… or /UserFiles/…">
  <?php
  if (class_exists('MediaUrlField', false)) {
      $uid = (int)($user['id'] ?? 0);
      if ($uid > 0) {
          echo MediaUrlField::buttonFor('photo', [
              'owner_table' => 'base_users',
              'owner_id' => $uid,
              'kind' => 'avatar',
          ]);
      } else {
          echo MediaUrlField::buttonFor('photo', [
              'owner_table' => 'media_library',
              'owner_id' => 0,
              'kind' => 'image',
          ]);
      }
  }
  ?>
</label>
<label><?= te('likespa.user_edit.site_descr') ?>
  <input name="site_descr" value="<?= e((string)($user['site_descr'] ?? '')) ?>">
</label>
