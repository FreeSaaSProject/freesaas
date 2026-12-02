<?php
declare(strict_types=1);
/** @var string $mailTab */
$mailTab = (string)($mailTab ?? MailUi::currentTab());
$tabs = [];
if (MailDialogs::canUse()) {
    $tabs['dialogs'] = ['/mail/dialogs', 'mail.menu.dialogs'];
}
if (MailAccess::canInbox()) {
    $tabs['inbox'] = ['/mail/inbox', 'mail.menu.inbox'];
}
if (MailAccess::canDraft()) {
    $tabs['drafts'] = ['/mail/drafts', 'mail.menu.drafts'];
}
if (MailUi::canViewSends()) {
    $tabs['sends'] = ['/mail/sends', 'mail.menu.sends'];
}
if (Auth::can('mail.manage') && Auth::capability('SUPERADMIN_ACCESS')) {
    $tabs['settings'] = ['/mail/settings', 'mail.menu.settings'];
}
if ($tabs === []) {
    return;
}
?>
<nav class="type-tabs mail-tabs" aria-label="<?= te('mail.tabs.aria') ?>">
  <?php foreach ($tabs as $id => [$href, $label]): ?>
    <a class="type-tab<?= $id === $mailTab ? ' is-active' : '' ?>"
       href="<?= e($href) ?>"
       <?= $id === $mailTab ? 'aria-current="page"' : '' ?>><?= te($label) ?></a>
  <?php endforeach; ?>
</nav>
