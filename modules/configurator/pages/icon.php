<?php
declare(strict_types=1);

/**
 * GET /configurator/icon/{id}/{file} — same-origin module icon for the public widget.
 * Serves a local file or a cached download; never redirects the browser to GitHub.
 */
if (!ConfiguratorHosts::currentEnabled() && !Auth::can('configurator.view')) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'not found';
    return;
}

ConfiguratorIcons::serve((string)Router::param('id'), (string)Router::param('file'));
