<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

final class CascadeProvider
{
    public static function available(): bool
    {
        if (!ModuleManager::isEnabled('wahelp')) {
            return false;
        }
        foreach ([
            [WahelpApi::class, 'cascadeConfig'],
            [WahelpApi::class, 'saveCascadeConfig'],
            [WahelpApi::class, 'sendCascade'],
            [WahelpConfig::class, 'configured'],
            [WahelpService::class, 'contactForPhone'],
            [WahelpService::class, 'recordCascadeMessage'],
            [WahelpService::class, 'sendToContact'],
            [WahelpStore::class, 'channel'],
            [WahelpStore::class, 'channelMap'],
            [WahelpStore::class, 'channels'],
            [WahelpStore::class, 'hasIncomingSince'],
            [WahelpStore::class, 'message'],
            [WahelpStore::class, 'normalizePhone'],
            [WahelpStore::class, 'staff'],
            [WahelpStore::class, 'typeLabel'],
            [WahelpTemplates::class, 'curlFile'],
            [WahelpTemplates::class, 'filePath'],
            [WahelpTemplates::class, 'find'],
            [WahelpUi::class, 'agentOnly'],
            [WahelpUi::class, 'crumbs'],
            [WahelpUi::class, 'flash'],
            [WahelpUi::class, 'takeFlash'],
        ] as $method) {
            if (!is_callable($method)) {
                return false;
            }
        }
        return true;
    }
}
