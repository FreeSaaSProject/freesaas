<?php
declare(strict_types=1);

// The consent page of another installation sends the person back here.
if (!AssistantConnections::enabled()) {
    AgentHttp::error(t('assistant.connections.off'), 404);
}
try {
    AssistantConnections::finish($_GET);
    redirect('/assistant/connections?done=connected');
} catch (InvalidArgumentException $e) {
    $_SESSION['assistant_connect_error'] = $e->getMessage();
    redirect('/assistant/connections');
}
