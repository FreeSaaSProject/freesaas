<?php
declare(strict_types=1);
/** @var int $project_id */
/** @var list<array<string,mixed>> $chats newest own chats of the project, pinned on top */
$name = AssistantConfig::displayName();
?>
<?php if ($chats === []): ?>
  <p class="muted"><?= te('assistant.chats.project.no_chats') ?></p>
<?php else: ?>
  <div class="table-wrap"><table class="data"><tbody>
    <?php foreach ($chats as $c): ?>
      <tr>
        <td><?= !empty($c['pinned']) ? '📌 ' : '' ?><a href="<?= e(AssistantChats::url((int)$c['id'])) ?>"><?= e((string)$c['title'] !== '' ? (string)$c['title'] : t('assistant.chats.chat.untitled')) ?></a></td>
        <td class="muted" style="width:1%;white-space:nowrap"><?= date('d.m.Y', (int)$c['dt_update']) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<p class="muted"><?= te('assistant.chats.card.private') ?></p>
<p>
  <a class="btn-secondary btn-sm" href="/assistant?project=<?= $project_id ?>"><?= te('assistant.chats.card.open', ['name' => $name]) ?></a>
</p>
