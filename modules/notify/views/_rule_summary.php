<?php
declare(strict_types=1);
/** @var array<string,string> $lines NotifyText::describe() */
?>
<dl class="nf-say">
  <?php foreach ($lines as $k => $line): ?>
    <dt><?= te('notify.say.label.' . $k) ?></dt>
    <dd><?= e($line) ?></dd>
  <?php endforeach; ?>
</dl>
