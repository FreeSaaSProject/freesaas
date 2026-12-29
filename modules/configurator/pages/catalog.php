<?php
declare(strict_types=1);

/**
 * GET /configurator/catalog.json — what the widget shows: tiles, options, integrations with
 * customer wording, industries and presets. Public on a storefront host with the switch on;
 * staff with `configurator.view` read it on the admin host.
 */
if (!ConfiguratorHosts::currentEnabled() && !Auth::can('configurator.view')) {
    AgentHttp::error('not_found', 404);

    return;
}

AgentHttp::emit(ConfiguratorApi::widget('site'));
