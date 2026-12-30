<?php
declare(strict_types=1);

$op = (string)($messagesWorkerOp ?? '');
MessagesWorker::handle($op);
