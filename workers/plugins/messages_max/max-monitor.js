(function () {
    'use strict';

    try {
    if (window.__max2iMessageInstalled) return;
    window.__max2iMessageInstallError = null;

    const OPCODE_MSG_SEND = 64;
    const OPCODE_NOTIF_MESSAGE = 128;
    const OPCODE_NOTIF_MARK = 130;
    const OPCODE_NOTIF_CHAT = 135;
    const OPCODE_NOTIF_CONTACT = 131;
    const OPCODE_AUTH_SNAPSHOT = 19;
    const OPCODE_PROFILES = 16;
    const OPCODE_CONTACTS = 32;
    const OPCODE_CONFIG = 22;
    const OPCODE_NOTIF_CONFIG = 134;
    const OPCODE_CHAT_HISTORY = 49;
    const OPCODE_SEARCH_PHONE = 46;
    const OPCODE_CHATS_LIST = 53;
    const OPCODE_SEARCH_GLOBAL = 60;
    const historyWaiters = {};
    const sendWaiters = {};
    const rpcWaiters = {};

    const chatTypes = {};
    const chatTitles = {};
    const chatPeers = {};
    const chatMuteUntil = {};
    const chatReadMark = {};
    let sessionReady = false;
    let everSynced = false;
    let myUserId = null;
    let lastIndexedDbScanAt = 0;
    const userNames = {};
    let activeWebSocket = null;
    let outgoingSeq = 1;

    function touchPacket() {
        window.__max2iMessageLastPacketAt = Date.now();
        window.__max2iMessagePacketCount = (window.__max2iMessagePacketCount || 0) + 1;
    }

    function touchMessage() {
        window.__max2iMessageLastMessageAt = Date.now();
        window.__max2iMessageMessageCount = (window.__max2iMessageMessageCount || 0) + 1;
    }

    function publishState() {
        window.__max2iMessageSessionReady = sessionReady;
        window.__max2iMessageEverSynced = everSynced;
    }

    function keepPageAwake() {
        try {
            Object.defineProperty(document, 'visibilityState', {
                get: function () { return 'visible'; },
                configurable: true
            });
            Object.defineProperty(document, 'hidden', {
                get: function () { return false; },
                configurable: true
            });
        } catch (_) {}
    }

    function post(type, payload) {
        try {
            if (typeof window.__fsMaxPost === 'function') {
                window.__fsMaxPost({ type: type, payload: payload || {} });
                return;
            }
            window.webkit.messageHandlers.maxBridge.postMessage({ type: type, payload: payload });
        } catch (e) {
            console.warn('[FreeSaaS MAX] bridge error', e);
        }
    }

    function summarizeChat(chat) {
        const id = safeString(chat && chat.id);
        const last = chat && (chat.lastMessage || chat.last_message) ? (chat.lastMessage || chat.last_message) : null;
        const lastMsg = last && last.message ? last.message : last;
        const lastSenderId = lastMsg ? safeString(lastMsg.sender || lastMsg.senderId) : '';
        const myId = currentMyUserId() || '';
        rememberChatPeer(chat);
        const title = chatDisplayName(id) || (chat && chat.title ? String(chat.title).trim() : '');
        return {
            chatId: id,
            peerId: chatPeers[id] || '',
            chatType: safeString((chat && chat.type) || chatTypes[id] || ''),
            chatTitle: title,
            isMutedChat: isChatIdMuted(id),
            lastMessageId: lastMsg ? safeString(lastMsg.id || lastMsg.messageId) : '',
            lastText: lastMsg ? safeString(lastMsg.text) : '',
            lastSenderId: lastSenderId,
            lastSenderName: lastSenderId ? (userNames[lastSenderId] || (lastMsg && lastMsg.senderName ? String(lastMsg.senderName).trim() : '')) : '',
            isOwnMessage: !!(myId && lastSenderId && lastSenderId === myId),
            lastTime: lastMsg ? safeString(lastMsg.time || lastMsg.timestamp) : ''
        };
    }

    function isVerboseLogging() {
        return window.__max2iMessageVerboseLogging === true;
    }

    function isMuteProbeLogging() {
        return window.__max2iMessageMuteProbeLogging === true;
    }

    const MUTE_PROBE_KEY_RE = /dontdisturb|mute|dnd|notif|disturb|sound|push|silent|suppress|notify/i;

    function postMuteProbe(entry) {
        if (!isMuteProbeLogging()) return;
        post('mute_probe', entry);
    }

    function findNotificationHints(obj, path, depth, out) {
        path = path || '';
        depth = depth || 0;
        out = out || [];
        if (!obj || typeof obj !== 'object' || depth > 12 || out.length > 60) return out;

        if (Array.isArray(obj)) {
            obj.forEach(function (item, index) {
                findNotificationHints(item, path + '[' + index + ']', depth + 1, out);
            });
            return out;
        }

        Object.keys(obj).forEach(function (key) {
            const fullPath = path ? path + '.' + key : key;
            const val = obj[key];
            if (MUTE_PROBE_KEY_RE.test(key) && val !== undefined && val !== null && typeof val !== 'object') {
                out.push({ path: fullPath, key: key, value: val });
            }
            if (val && typeof val === 'object') {
                findNotificationHints(val, fullPath, depth + 1, out);
            }
        });
        return out;
    }

    function summarizeSettingsChats(settings) {
        if (!settings || !settings.chats || typeof settings.chats !== 'object' || Array.isArray(settings.chats)) {
            return null;
        }
        const muted = {};
        const sample = {};
        Object.keys(settings.chats).forEach(function (chatId) {
            const entry = settings.chats[chatId];
            if (!entry) return;
            const dnd = entry.dontDisturbUntil;
            if (dnd !== undefined && dnd !== null && Number(dnd) !== 0) {
                muted[chatId] = dnd;
            }
            if (Object.keys(sample).length < 5) {
                sample[chatId] = collectMuteFields(entry) || { dontDisturbUntil: dnd };
            }
        });
        return {
            total: Object.keys(settings.chats).length,
            mutedCount: Object.keys(muted).length,
            muted: muted,
            sample: sample
        };
    }

    function summarizeMutedCache() {
        const out = {};
        Object.keys(chatMuteUntil).forEach(function (chatId) {
            const value = chatMuteUntil[chatId];
            if (value !== 0 && value !== null && value !== undefined) {
                out[chatId] = value;
            }
        });
        return out;
    }

    function probePacket(packet, source) {
        if (!isMuteProbeLogging() || !packet) return;
        const payload = packet.payload || {};
        const hints = findNotificationHints(packet);
        const settingsSummary = summarizeSettingsChats(payload.settings) || summarizeSettingsChats(payload.config);
        const chatId = safeString(
            (payload.chat && payload.chat.id) ||
            payload.chatId ||
            (payload.message && payload.message.chatId)
        );
        const entry = {
            source: source || 'ws_in',
            opcode: packet.opcode,
            cmd: packet.cmd,
            chatId: chatId,
            hints: hints.slice(0, 40),
            hintCount: hints.length,
            muteFields: collectMuteFields(payload) || (payload.chat ? collectMuteFields(payload.chat) : null),
            settingsChats: settingsSummary,
            mutedInCache: summarizeMutedCache()
        };
        if (hints.length || settingsSummary || entry.muteFields || packet.opcode === 22 || packet.opcode === 61 || packet.opcode === 134) {
            postMuteProbe(entry);
        }
    }

    function probeOutgoingPacket(packet) {
        if (!packet) return;
        const payload = packet.payload || {};
        if (packet.opcode === OPCODE_MSG_SEND) {
            post('ws_out_send', {
                opcode: packet.opcode,
                cmd: packet.cmd,
                seq: packet.seq,
                chatId: safeString(payload.chatId),
                textLength: payload.message && payload.message.text ? String(payload.message.text).length : 0,
                cid: payload.message && payload.message.cid != null ? safeString(payload.message.cid) : ''
            });
        }
        if (!isMuteProbeLogging()) return;
        const settingsSummary = summarizeSettingsChats(payload.settings) || summarizeSettingsChats(payload.config);
        const hints = findNotificationHints(packet);
        postMuteProbe({
            source: 'ws_out',
            opcode: packet.opcode,
            cmd: packet.cmd,
            hints: hints.slice(0, 40),
            hintCount: hints.length,
            muteFields: collectMuteFields(payload),
            settingsChats: settingsSummary
        });
    }

    function probeOutgoingWS(data) {
        if (data instanceof Blob) {
            data.arrayBuffer().then(function (buf) {
                const packet = parsePacket(buf);
                if (packet) probeOutgoingPacket(packet);
            }).catch(function () {});
            return;
        }
        const packet = parsePacket(data);
        if (packet) probeOutgoingPacket(packet);
    }

    function scanStorageArea(storage, areaName, source) {
        const matches = [];
        try {
            for (let i = 0; i < storage.length; i++) {
                const key = storage.key(i);
                if (!key) continue;
                try {
                    const raw = storage.getItem(key);
                    if (!raw) continue;
                    const parsed = JSON.parse(raw);
                    const hints = findNotificationHints(parsed);
                    const settingsSummary = summarizeSettingsChats(parsed.settings || parsed);
                    if (hints.length || settingsSummary) {
                        matches.push({
                            key: key,
                            hints: hints.slice(0, 20),
                            settingsChats: settingsSummary
                        });
                    }
                    ingestMuteFromUnknownStructure(parsed, source + ':' + areaName + ':' + key);
                } catch (_) {}
            }
        } catch (_) {}
        if (matches.length) {
            postMuteProbe({
                source: source + '_' + areaName,
                matchCount: matches.length,
                matches: matches.slice(0, 15)
            });
        }
        return matches.length;
    }

    function runMuteProbeScan(source) {
        if (!isMuteProbeLogging()) return;
        const src = source || 'manual';
        scanStorageArea(localStorage, 'localStorage', src);
        scanStorageArea(sessionStorage, 'sessionStorage', src);
        ingestSettingsFromIndexedDB('mute_probe_' + src);
        postMuteProbe({
            source: src + '_cache_snapshot',
            mutedInCache: summarizeMutedCache(),
            muteCacheSize: Object.keys(chatMuteUntil).length
        });
    }

    window.__max2iMessageRunMuteProbeScan = runMuteProbeScan;

    function hookNetworkForMuteProbe() {
        if (window.__max2iMessageNetworkHooked || !isMuteProbeLogging()) return;
        window.__max2iMessageNetworkHooked = true;

        const inspectResponse = function (url, bodyText) {
            if (!bodyText || bodyText.length > 500000) return;
            try {
                const parsed = JSON.parse(bodyText);
                const hints = findNotificationHints(parsed);
                const settingsSummary = summarizeSettingsChats(parsed.settings || parsed);
                if (hints.length || settingsSummary) {
                    postMuteProbe({
                        source: 'http_response',
                        url: String(url || '').slice(0, 200),
                        hints: hints.slice(0, 30),
                        settingsChats: settingsSummary
                    });
                    ingestMuteFromUnknownStructure(parsed, 'http:' + String(url || '').slice(0, 80));
                }
            } catch (_) {}
        };

        if (window.fetch) {
            const nativeFetch = window.fetch.bind(window);
            window.fetch = function () {
                const args = arguments;
                const url = args[0];
                return nativeFetch.apply(window, args).then(function (response) {
                    try {
                        const clone = response.clone();
                        clone.text().then(function (text) {
                            inspectResponse(url, text);
                        }).catch(function () {});
                    } catch (_) {}
                    return response;
                });
            };
        }

        if (window.XMLHttpRequest) {
            const NativeXHR = window.XMLHttpRequest;
            function WrappedXHR() {
                const xhr = new NativeXHR();
                xhr.addEventListener('load', function () {
                    try {
                        inspectResponse(xhr.responseURL, xhr.responseText);
                    } catch (_) {}
                });
                return xhr;
            }
            WrappedXHR.prototype = NativeXHR.prototype;
            window.XMLHttpRequest = WrappedXHR;
        }
    }

    const CHAT_RAW_MUTE_KEYS = [
        'dontDisturbUntil', 'muteUntil', 'mutedUntil', 'muted', 'isMuted',
        'notificationsDisabled', 'notify', 'soundEnabled', 'pushEnabled', 'dnd'
    ];

    function sanitizeForLog(value, depth) {
        depth = depth || 0;
        if (depth > 8) return '[max_depth]';
        if (value === null || value === undefined) return value;
        if (typeof value === 'bigint') return value.toString();
        if (typeof value !== 'object') return value;
        if (Array.isArray(value)) {
            return value.map(function (item) { return sanitizeForLog(item, depth + 1); });
        }
        const out = {};
        Object.keys(value).forEach(function (key) {
            const nested = value[key];
            if (key === 'participants' && nested && typeof nested === 'object' && !Array.isArray(nested)) {
                out[key] = { _count: Object.keys(nested).length };
                return;
            }
            out[key] = sanitizeForLog(nested, depth + 1);
        });
        return out;
    }

    function collectMuteFields(obj, depth) {
        depth = depth || 0;
        if (!obj || typeof obj !== 'object' || depth > 5) return null;
        const out = {};
        Object.keys(obj).forEach(function (key) {
            const val = obj[key];
            if (CHAT_RAW_MUTE_KEYS.indexOf(key) >= 0 && val !== undefined && val !== null) {
                out[key] = val;
            }
        });
        if (obj.settings && typeof obj.settings === 'object') {
            const nested = collectMuteFields(obj.settings, depth + 1);
            if (nested && Object.keys(nested).length) out.settings = nested;
        }
        if (obj.chats && typeof obj.chats === 'object' && !Array.isArray(obj.chats)) {
            const mutedEntries = {};
            Object.keys(obj.chats).forEach(function (chatId) {
                const cs = obj.chats[chatId];
                if (cs && cs.dontDisturbUntil !== undefined && cs.dontDisturbUntil !== null) {
                    mutedEntries[chatId] = { dontDisturbUntil: cs.dontDisturbUntil };
                }
            });
            if (Object.keys(mutedEntries).length) out.settingsChats = mutedEntries;
        }
        if (obj.config && obj.config.chats && typeof obj.config.chats === 'object') {
            const configEntries = {};
            Object.keys(obj.config.chats).forEach(function (chatId) {
                const cs = obj.config.chats[chatId];
                if (cs && cs.dontDisturbUntil !== undefined && cs.dontDisturbUntil !== null) {
                    configEntries[chatId] = { dontDisturbUntil: cs.dontDisturbUntil, sound: cs.sound };
                }
            });
            if (Object.keys(configEntries).length) out.configChats = configEntries;
        }
        return Object.keys(out).length ? out : null;
    }

    function postChatRaw(entry) {
        if (!isVerboseLogging()) return;
        post('chat_raw', entry);
    }

    function logChatPacket(source, packet, extra) {
        const payload = packet.payload || {};
        const chat = payload.chat || null;
        const chatId = safeString(
            (extra && extra.chatId) ||
            (chat && chat.id) ||
            payload.chatId ||
            (payload.message && payload.message.chatId)
        );
        postChatRaw({
            source: source,
            opcode: packet.opcode,
            cmd: packet.cmd,
            chatId: chatId,
            chatTitle: chat ? (extractContactName(chat) || (chat.title ? String(chat.title).trim() : '')) : '',
            chatType: chat && chat.type ? String(chat.type) : '',
            muteFields: collectMuteFields(payload) || (chat ? collectMuteFields(chat) : null),
            cache: {
                chatMuteUntil: chatId ? chatMuteUntil[chatId] : undefined,
                chatType: chatId ? chatTypes[chatId] : undefined,
                isMuted: chatId ? isChatIdMuted(chatId) : undefined,
                muteKnown: chatId ? isChatMuteKnown(chatId) : undefined
            },
            payload: sanitizeForLog(payload),
            rawPacket: sanitizeForLog(packet)
        });
    }

    function logAuthSnapshotChats(packet) {
        const payload = packet.payload || {};
        logChatPacket('auth_snapshot', packet);

        if (payload.settings && payload.settings.chats) {
            postChatRaw({
                source: 'auth_snapshot_settings_chats',
                opcode: packet.opcode,
                cmd: packet.cmd,
                muteFields: collectMuteFields(payload.settings),
                settingsChats: sanitizeForLog(payload.settings.chats)
            });
        }

        if (!Array.isArray(payload.chats)) return;
        payload.chats.forEach(function (chat, index) {
            const chatId = safeString(chat.id);
            const settingsEntry = payload.settings &&
                payload.settings.chats &&
                (payload.settings.chats[chatId] || payload.settings.chats[chat.id]);
            postChatRaw({
                source: 'auth_snapshot_chat',
                opcode: packet.opcode,
                cmd: packet.cmd,
                chatIndex: index,
                chatId: chatId,
                chatTitle: extractContactName(chat) || (chat.title ? String(chat.title).trim() : ''),
                chatType: chat.type ? String(chat.type) : '',
                muteFields: collectMuteFields(chat) || (settingsEntry ? collectMuteFields(settingsEntry) : null),
                settingsEntry: settingsEntry ? sanitizeForLog(settingsEntry) : null,
                chat: sanitizeForLog(chat)
            });
        });
    }

    function shouldLogMessageChatEnvelope(payload, parsed) {
        if (payload.chat) return true;
        if (parsed && parsed.msg && parsed.msg.chat) return true;
        if (collectMuteFields(payload)) return true;
        if (parsed && parsed.msg && collectMuteFields(parsed.msg)) return true;
        return false;
    }

    function safeString(value) {
        if (value === null || value === undefined) return '';
        if (typeof value === 'bigint') return value.toString();
        if (typeof value === 'object' && value !== null && 'toString' in value) return value.toString();
        return String(value);
    }

    function readMyUserIdFromStorage() {
        try {
            const authRaw = localStorage.getItem('__oneme_auth');
            if (!authRaw) return null;
            const auth = JSON.parse(authRaw);
            return safeString(
                (auth.profile && (auth.profile.id || auth.profile.userId)) ||
                auth.userId ||
                auth.id ||
                (auth.user && auth.user.id) ||
                auth.viewerId ||
                auth.accountId
            ) || null;
        } catch (_) {
            return null;
        }
    }

    function currentMyUserId() {
        return myUserId || readMyUserIdFromStorage();
    }

    function isOwnOutgoingMessage(parsed, senderName) {
        const uid = currentMyUserId();
        const msg = parsed.msg || {};
        if (msg.outgoing === true || msg.out === true || msg.isOutgoing === true) return true;
        if (msg.direction === 'out' || msg.direction === 'outgoing') return true;
        if (uid && parsed.senderId && parsed.senderId === uid) return true;
        // MAX echoes own messages without sender name/id in dialogs.
        if (!senderName && !parsed.senderId) return true;
        return false;
    }

    function extractContactName(entity) {
        if (!entity || typeof entity !== 'object') return '';

        const firstName = entity.firstName ? String(entity.firstName).trim() : '';
        const lastName = entity.lastName ? String(entity.lastName).trim() : '';
        const composed = [firstName, lastName].filter(Boolean).join(' ').trim();

        if (Array.isArray(entity.names) && entity.names.length > 0) {
            const rank = { CUSTOM: 0, ONEME: 1, PHONE: 3 };
            let best = '';
            let bestRank = 99;
            entity.names.forEach(function (item) {
                if (!item || typeof item !== 'object') return;
                const named = item.name ? String(item.name).trim() : '';
                const joined = [item.firstName, item.lastName].filter(Boolean).join(' ').trim();
                const fromNames = (joined && joined.length > named.length) ? joined : (named || joined);
                if (!fromNames) return;
                const kind = String(item.type || item.nameType || '').toUpperCase();
                const score = Object.prototype.hasOwnProperty.call(rank, kind) ? rank[kind] : 2;
                if (score < bestRank) {
                    best = fromNames;
                    bestRank = score;
                }
            });
            if (best && bestRank === 0 && (best.indexOf(' ') !== -1 || !composed)) return best;
            if (composed) return composed;
            if (best) return best;
        } else if (composed) {
            return composed;
        }

        if (entity.name) {
            const name = String(entity.name).trim();
            if (name && lastName && name.toLowerCase().indexOf(lastName.toLowerCase()) === -1) {
                return (name + ' ' + lastName).trim();
            }
            return name;
        }
        if (entity.title) return String(entity.title).trim();
        return '';
    }

    function mergeDisplayNames() {
        const parts = [];
        for (let i = 0; i < arguments.length; i++) {
            const value = arguments[i] ? String(arguments[i]).trim() : '';
            if (!value) continue;
            const lower = value.toLowerCase();
            if (!parts.some(function (existing) {
                return existing.toLowerCase() === lower
                    || existing.toLowerCase().indexOf(lower) !== -1
                    || lower.indexOf(existing.toLowerCase()) !== -1;
            })) {
                parts.push(value);
            }
        }
        return parts.join(' ').trim();
    }

    function rememberUserName(userId, name) {
        const id = safeString(userId);
        const trimmed = name ? String(name).trim() : '';
        if (!id || !trimmed) return;
        const existing = userNames[id];
        if (!existing) {
            userNames[id] = trimmed;
            return;
        }
        const merged = mergeDisplayNames(existing, trimmed);
        userNames[id] = merged.length >= existing.length ? merged : existing;
    }

    function ingestContact(contact) {
        if (!contact || typeof contact !== 'object') return;
        const id = safeString(contact.id || contact.userId || contact.contactId || contact.sender);
        const name = extractContactName(contact);
        if (id && name) rememberUserName(id, name);
    }

    function ingestContactsList(contacts) {
        if (Array.isArray(contacts)) {
            contacts.forEach(ingestContact);
            return;
        }
        if (!contacts || typeof contacts !== 'object') return;
        Object.keys(contacts).forEach(function (key) {
            const item = contacts[key];
            if (item && typeof item === 'object') {
                ingestContact(item.id || item.userId ? item : Object.assign({ id: key }, item));
            }
        });
    }

    function chatDisplayName(chatId) {
        const id = safeString(chatId);
        if (!id) return '';
        if (chatTitles[id]) return chatTitles[id];
        const peer = chatPeers[id] || '';
        if (peer && userNames[peer]) return userNames[peer];
        return userNames[id] || '';
    }

    function applyContactTitles() {
        window.__fsMaxContactsKnown = Object.keys(userNames).length;
    }

    function participantIds(chat) {
        const parts = chat && chat.participants;
        if (!parts) return [];
        if (Array.isArray(parts)) {
            return parts.map(function (item) {
                if (item && typeof item === 'object') return safeString(item.id || item.userId || item.contactId);
                return safeString(item);
            }).filter(Boolean);
        }
        if (typeof parts !== 'object') return [];
        return Object.keys(parts).map(safeString).filter(Boolean);
    }

    function rememberChatPeer(chat) {
        const chatId = safeString(chat && (chat.id || chat.chatId));
        if (!chatId) return '';
        const myId = currentMyUserId() || '';
        const ids = participantIds(chat);
        let peer = '';
        ids.forEach(function (id) {
            if (!peer && id && id !== myId) peer = id;
        });
        if (!peer && myId && /^\d+$/.test(chatId) && /^\d+$/.test(myId)) {
            try {
                const xor = (BigInt(chatId) ^ BigInt(myId)).toString();
                if (xor && xor !== '0' && xor !== myId) peer = xor;
            } catch (_) {}
        }
        if (!peer && chatPeers[chatId]) peer = chatPeers[chatId];
        if (peer) chatPeers[chatId] = peer;
        return peer;
    }

    function personalContactIds(chats) {
        const ids = [];
        const seen = {};
        (Array.isArray(chats) ? chats : []).forEach(function (chat) {
            const id = safeString(chat && (chat.id || chat.chatId));
            const type = safeString((chat && chat.type) || chatTypes[id] || '');
            if (!id) return;
            if (type !== 'DIALOG' && type !== 'BOT') return;
            rememberChatPeer(chat);
            const peer = chatPeers[id] || (type === 'BOT' ? id : '');
            if (!peer || seen[peer] || userNames[peer]) return;
            seen[peer] = true;
            ids.push(peer);
        });
        (Array.isArray(chats) ? chats : []).forEach(function (chat) {
            const id = safeString(chat && (chat.id || chat.chatId));
            const type = safeString((chat && chat.type) || chatTypes[id] || '');
            if (type !== 'GROUP' && type !== 'CHAT') return;
            const last = chat && (chat.lastMessage || chat.last_message) ? (chat.lastMessage || chat.last_message) : null;
            const lastMsg = last && last.message ? last.message : last;
            const sender = lastMsg ? safeString(lastMsg.sender || lastMsg.senderId) : '';
            if (!sender || seen[sender] || userNames[sender]) return;
            seen[sender] = true;
            ids.push(sender);
        });
        return ids;
    }

    function sendOpcode(opcode, payload) {
        if (!activeWebSocket || activeWebSocket.readyState !== 1) return false;
        if (typeof window.__fsMaxPackFrame !== 'function') return false;
        const seq = outgoingSeq++;
        try {
            activeWebSocket.send(window.__fsMaxPackFrame({
                cmd: 0,
                seq: seq,
                opcode: opcode,
                payload: payload || {}
            }));
            return true;
        } catch (_) {
            return false;
        }
    }

    function requestContacts(ids) {
        if (!ids.length) return false;
        let sent = false;
        for (let i = 0; i < ids.length; i += 40) {
            const batch = ids.slice(i, i + 40).map(coerceChatId);
            if (sendOpcode(OPCODE_CONTACTS, { contactIds: batch, count: batch.length })) sent = true;
            if (sendOpcode(OPCODE_PROFILES, { userIds: batch, count: batch.length })) sent = true;
        }
        window.__fsMaxContactFetch = sent ? 'sent' : 'no_socket';
        return sent;
    }

    let snapshotChats = [];
    let snapshotTimer = null;

    function publishChatSnapshot() {
        if (snapshotTimer) {
            clearTimeout(snapshotTimer);
            snapshotTimer = null;
        }
        applyContactTitles();
        const summarized = snapshotChats.map(summarizeChat);
        window.__fsMaxUnnamed = summarized.filter(function (chat) {
            const type = String(chat.chatType || '');
            return (type === 'DIALOG' || type === 'BOT') && !chat.chatTitle;
        }).length;
        post('chats_snapshot', {
            chats: summarized
        });
    }

    function scheduleChatSnapshot(chats) {
        snapshotChats = Array.isArray(chats) ? chats : [];
        const missing = personalContactIds(snapshotChats);
        if (!missing.length || !requestContacts(missing)) {
            publishChatSnapshot();
            return;
        }
        if (snapshotTimer) clearTimeout(snapshotTimer);
        snapshotTimer = setTimeout(function () {
            snapshotTimer = null;
            window.__fsMaxContactFetch = window.__fsMaxContactFetch === 'sent' ? 'timeout' : window.__fsMaxContactFetch;
            publishChatSnapshot();
        }, 2500);
    }

    function ingestChatType(chat) {
        const chatId = safeString(chat && chat.id);
        if (!chatId) return;
        if (chat.type) {
            chatTypes[chatId] = chat.type;
            return;
        }
        if (chat.participants && typeof chat.participants === 'object') {
            const count = Object.keys(chat.participants).length;
            if (count > 2) chatTypes[chatId] = 'GROUP';
            else if (count === 2) chatTypes[chatId] = 'DIALOG';
        }
    }

    function isChatTypeKnown(chatId) {
        return !!chatId && Object.prototype.hasOwnProperty.call(chatTypes, chatId);
    }

    function isChatMuteKnown(chatId) {
        return !!chatId && Object.prototype.hasOwnProperty.call(chatMuteUntil, chatId);
    }

    function chatStillJoined(chat) {
        const status = String((chat && chat.status) || '').toUpperCase();
        return status !== 'REMOVED' && status !== 'LEFT';
    }

    function ingestChatsMeta(chats) {
        if (!Array.isArray(chats)) return;
        chats.forEach(function (chat) {
            if (!chatStillJoined(chat)) return;
            const chatId = safeString(chat.id);
            ingestChatType(chat);
            rememberChatPeer(chat);
            const type = safeString(chat.type || chatTypes[chatId] || '');
            const explicit = chat.title ? String(chat.title).trim() : '';
            const title = explicit || (type === 'DIALOG' ? '' : extractContactName(chat));
            if (chatId && title) chatTitles[chatId] = title;
            ingestChatMute(chat, chat);
        });
    }

    let chatCatalogAt = 0;
    let chatCatalogLoad = null;

    function loadChatCatalog() {
        if (chatCatalogAt && Date.now() - chatCatalogAt < 120000) {
            return Promise.resolve(true);
        }
        if (chatCatalogLoad) return chatCatalogLoad;
        chatCatalogLoad = (function () {
            let marker = Date.now();
            let pages = 0;
            let loaded = 0;
            const step = function () {
                if (pages >= 10) return Promise.resolve(loaded > 0);
                pages += 1;
                return rpc(OPCODE_CHATS_LIST, { marker: marker, count: 50 }, 8000).then(function (res) {
                    if (!res.ok) return loaded > 0;
                    const chats = Array.isArray((res.payload || {}).chats) ? res.payload.chats : [];
                    ingestChatsMeta(chats);
                    loaded += chats.length;
                    if (!chats.length || chats.length < 50) return true;
                    const next = Number((res.payload || {}).marker || 0);
                    if (!next || next === marker) return true;
                    marker = next;
                    return step();
                });
            };
            return step().then(function (ok) {
                if (ok) chatCatalogAt = Date.now();
                window.__fsMaxChatCatalog = Object.keys(chatTitles).length;
                return ok;
            });
        })().then(function (ok) {
            chatCatalogLoad = null;
            return ok;
        }, function () {
            chatCatalogLoad = null;
            return false;
        });
        return chatCatalogLoad;
    }

    function resolveSenderName(parsed, payload) {
        ingestContact(payload.contact);
        ingestContact(payload.sender);
        ingestContact(payload.user);
        if (parsed.msg) {
            ingestContact(parsed.msg.sender);
            ingestContact(parsed.msg.user);
            ingestContact(parsed.msg.author);
        }

        const fromCache = userNames[parsed.senderId];
        if (fromCache) return fromCache;

        const fromMessage = extractContactName(parsed.msg)
            || (parsed.msg.senderName ? String(parsed.msg.senderName).trim() : '');
        const fromPayload = extractContactName(payload.contact)
            || extractContactName(payload.sender)
            || extractContactName(payload.user);
        const fromNested = parsed.msg ? (
            extractContactName(parsed.msg.sender)
            || extractContactName(parsed.msg.user)
            || extractContactName(parsed.msg.author)
        ) : '';

        const dialogTitle = (parsed.chatType === 'DIALOG' || parsed.chatType === 'BOT')
            ? (chatTitles[parsed.chatId] || '')
            : '';
        const resolved = mergeDisplayNames(fromMessage, fromPayload, fromNested, dialogTitle);
        if (parsed.senderId && resolved) rememberUserName(parsed.senderId, resolved);
        return resolved;
    }

    function bytesOf(raw) {
        if (!raw) return null;
        if (raw instanceof Uint8Array) return raw;
        if (raw instanceof ArrayBuffer) return new Uint8Array(raw);
        if (ArrayBuffer.isView(raw)) return new Uint8Array(raw.buffer, raw.byteOffset, raw.byteLength);
        return null;
    }

    function parsePacket(raw) {
        try {
            if (typeof raw === 'string') {
                if (raw.charAt(0) === '{' || raw.charAt(0) === '[') return JSON.parse(raw);
            }
            const bytes = bytesOf(raw);
            if (bytes && bytes.length >= 10 && bytes[0] === 10 && typeof window.__fsMaxUnpackFrame === 'function') {
                const packet = window.__fsMaxUnpackFrame(bytes);
                window.__fsMaxLastOpcode = packet && packet.opcode;
                return packet;
            }
            if (typeof raw === 'string') return JSON.parse(raw);
            if (bytes) return JSON.parse(new TextDecoder().decode(bytes));
        } catch (_) {
            window.__fsMaxParseFail = (window.__fsMaxParseFail || 0) + 1;
        }
        return null;
    }

    function isChatMuted(dontDisturbUntil) {
        if (dontDisturbUntil === null || dontDisturbUntil === undefined) return false;
        const value = Number(dontDisturbUntil);
        if (Number.isNaN(value)) return false;
        if (value === -1) return true;
        if (value === 0) return false;
        const nowMs = Date.now();
        const untilMs = value > 1e12 ? value : value * 1000;
        return untilMs > nowMs;
    }

    function extractDontDisturbUntil(chat, payload) {
        const chatId = safeString(chat && chat.id);
        const configEntry = chatId &&
            payload &&
            payload.config &&
            payload.config.chats &&
            payload.config.chats[chatId];
        const settingsEntry = chatId &&
            payload &&
            payload.settings &&
            payload.settings.chats &&
            payload.settings.chats[chatId];

        const candidates = [
            chat && chat.dontDisturbUntil,
            chat && chat.settings && chat.settings.dontDisturbUntil,
            configEntry && configEntry.dontDisturbUntil,
            settingsEntry && settingsEntry.dontDisturbUntil,
            payload && payload.dontDisturbUntil,
            chat && chat.muteUntil,
            chat && chat.mutedUntil
        ];
        for (let i = 0; i < candidates.length; i++) {
            if (candidates[i] !== null && candidates[i] !== undefined) {
                return candidates[i];
            }
        }
        return null;
    }

    function updateChatMuteState(chatId, dontDisturbUntil, source) {
        if (!chatId) return;
        if (dontDisturbUntil === null || dontDisturbUntil === undefined) return;
        const previous = chatMuteUntil[chatId];
        chatMuteUntil[chatId] = dontDisturbUntil;
        if (previous !== dontDisturbUntil) {
            postMuteProbe({
                source: source || 'mute_cache_update',
                chatId: safeString(chatId),
                previous: previous,
                dontDisturbUntil: dontDisturbUntil,
                isMuted: isChatMuted(dontDisturbUntil),
                isMutedNow: isChatIdMuted(chatId)
            });
            postChatRaw({
                source: source || 'mute_cache_update',
                chatId: safeString(chatId),
                previous: previous,
                dontDisturbUntil: dontDisturbUntil,
                isMuted: isChatMuted(dontDisturbUntil),
                isMutedNow: isChatIdMuted(chatId)
            });
        }
    }

    function isChatIdMuted(chatId) {
        if (!chatId) return false;
        return isChatMuted(chatMuteUntil[chatId]);
    }

    function parseNumericField(value) {
        if (value === null || value === undefined || value === '') return null;
        const num = Number(value);
        return Number.isFinite(num) ? num : null;
    }

    function updateChatReadMark(chatId, mark, source) {
        if (!chatId || mark === null || mark === undefined) return;
        const value = Number(mark);
        if (!Number.isFinite(value)) return;
        const previous = chatReadMark[chatId];
        if (previous === undefined || value > previous) {
            chatReadMark[chatId] = value;
            if (isVerboseLogging()) {
                postChatRaw({
                    source: source || 'read_mark_cache',
                    chatId: safeString(chatId),
                    previous: previous,
                    mark: value
                });
            }
        }
    }

    function ingestSettingsDeep(obj, source, depth) {
        ingestMuteFromUnknownStructure(obj, source, depth);
    }

    function ingestMuteFromUnknownStructure(obj, source, depth) {
        depth = depth || 0;
        if (!obj || typeof obj !== 'object' || depth > 10) return;

        if (obj.chats && typeof obj.chats === 'object' && !Array.isArray(obj.chats)) {
            Object.keys(obj.chats).forEach(function (chatId) {
                const chatSettings = obj.chats[chatId];
                if (chatSettings && chatSettings.dontDisturbUntil !== undefined) {
                    updateChatMuteState(safeString(chatId), chatSettings.dontDisturbUntil, source);
                }
            });
        }

        if (Array.isArray(obj)) {
            obj.forEach(function (item) {
                ingestMuteFromUnknownStructure(item, source, depth + 1);
            });
            return;
        }

        Object.keys(obj).forEach(function (key) {
            if (/^-?\d{5,}$/.test(key) && obj[key] && typeof obj[key] === 'object') {
                const entry = obj[key];
                if (entry.dontDisturbUntil !== undefined) {
                    updateChatMuteState(safeString(key), entry.dontDisturbUntil, source);
                }
            }
        });

        if (obj.settings) ingestMuteFromUnknownStructure(obj.settings, source, depth + 1);
        if (obj.config) ingestMuteFromUnknownStructure(obj.config, source, depth + 1);

        Object.keys(obj).forEach(function (key) {
            if (key === 'settings' || key === 'config' || key === 'chats' || key === 'participants' || key === 'lastMessage' || key === 'previewData' || key === 'attaches') {
                return;
            }
            ingestMuteFromUnknownStructure(obj[key], source, depth + 1);
        });
    }

    function scanIndexedDBObjectStore(db, storeName, source) {
        return new Promise(function (resolve) {
            let tx;
            try {
                tx = db.transaction(storeName, 'readonly');
            } catch (_) {
                resolve(0);
                return;
            }
            const store = tx.objectStore(storeName);
            const req = store.openCursor();
            let count = 0;
            req.onsuccess = function (event) {
                const cursor = event.target.result;
                if (!cursor) return;
                count += 1;
                try {
                    ingestMuteFromUnknownStructure(cursor.value, source);
                } catch (_) {}
                cursor.continue();
            };
            tx.oncomplete = function () { resolve(count); };
            tx.onerror = function () { resolve(count); };
        });
    }

    function ingestSettingsFromIndexedDB(source) {
        if (!window.indexedDB) return Promise.resolve();
        const now = Date.now();
        if (source === 'heartbeat' && now - lastIndexedDbScanAt < 5 * 60 * 1000) {
            return Promise.resolve();
        }
        lastIndexedDbScanAt = now;

        return new Promise(function (resolve) {
            const finish = function (summary) {
                if (summary.length) {
                    postChatRaw({
                        source: source + '_indexeddb',
                        scanned: summary,
                        muteCache: sanitizeForLog(chatMuteUntil)
                    });
                }
                if (isMuteProbeLogging()) {
                    postMuteProbe({
                        source: source + '_indexeddb',
                        scanned: summary,
                        mutedInCache: summarizeMutedCache()
                    });
                }
                resolve();
            };

            const openDatabase = function (dbName) {
                return new Promise(function (resolveDb) {
                    const req = indexedDB.open(dbName);
                    req.onsuccess = function () { resolveDb(req.result); };
                    req.onerror = function () { resolveDb(null); };
                    req.onblocked = function () { resolveDb(null); };
                });
            };

            const scanDatabase = async function (dbName) {
                const db = await openDatabase(dbName);
                if (!db) return [];
                const entries = [];
                const stores = Array.from(db.objectStoreNames || []);
                for (let i = 0; i < stores.length; i++) {
                    const storeName = stores[i];
                    const count = await scanIndexedDBObjectStore(
                        db,
                        storeName,
                        source + ':idb:' + dbName + '/' + storeName
                    );
                    if (count) entries.push(dbName + '/' + storeName + ':' + count);
                }
                db.close();
                return entries;
            };

            const run = async function () {
                let dbNames = [];
                try {
                    if (indexedDB.databases) {
                        const dbs = await indexedDB.databases();
                        dbNames = dbs.map(function (d) { return d.name; }).filter(Boolean);
                    }
                } catch (_) {}
                if (!dbNames.length) {
                    dbNames = ['oneme', 'max', 'OneMe', 'MAX', 'keyval-store'];
                }
                const summary = [];
                for (let i = 0; i < dbNames.length; i++) {
                    const entries = await scanDatabase(dbNames[i]);
                    summary.push.apply(summary, entries);
                }
                finish(summary);
            };

            run().catch(function () { finish([]); });
        });
    }

    function ingestSettingsFromLocalStorage(source) {
        let matchedKeys = [];
        try {
            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);
                if (!key) continue;
                const lower = key.toLowerCase();
                if (lower.indexOf('oneme') === -1 && lower.indexOf('max') === -1 && lower.indexOf('setting') === -1) {
                    continue;
                }
                try {
                    const raw = localStorage.getItem(key);
                    if (!raw) continue;
                    const parsed = JSON.parse(raw);
                    const before = Object.keys(chatMuteUntil).length;
                    ingestSettingsDeep(parsed, source + ':' + key);
                    if (Object.keys(chatMuteUntil).length > before) {
                        matchedKeys.push(key);
                    }
                } catch (_) {}
            }
        } catch (_) {}
        if (matchedKeys.length) {
            postChatRaw({
                source: source + '_local_storage',
                matchedKeys: matchedKeys,
                muteCache: sanitizeForLog(chatMuteUntil)
            });
        }
        if (isMuteProbeLogging()) {
            scanStorageArea(localStorage, 'localStorage', source);
        }
    }

    function ingestSettingsChats(settings) {
        if (!settings) return;
        ingestSettingsDeep(settings, 'ingest_settings_chats');
    }

    function ingestChatConfig(config, source) {
        if (!config) return;
        ingestMuteFromUnknownStructure(config, source || 'ingest_chat_config');
    }

    function ingestChatMute(chat, payload) {
        const chatId = safeString((chat && chat.id) || (payload && payload.chatId));
        if (!chatId) return;
        const muteUntil = extractDontDisturbUntil(chat, payload);
        if (muteUntil !== null && muteUntil !== undefined) {
            updateChatMuteState(chatId, muteUntil, 'ingest_chat_mute');
        }
    }

    function attachList(msg) {
        const list = msg && (msg.attaches || msg.attachments);
        return Array.isArray(list) ? list : [];
    }

    function forwardMessage(msg) {
        const link = msg && msg.link && typeof msg.link === 'object' ? msg.link : null;
        if (!link || String(link.type || '').toUpperCase() !== 'FORWARD') return null;
        return link.message && typeof link.message === 'object' ? link.message : null;
    }

    function visibleContent(msg) {
        const ownText = msg && msg.text ? String(msg.text) : '';
        const ownAtt = attachList(msg);
        const nested = forwardMessage(msg);
        if (!nested) {
            return { text: ownText, attaches: ownAtt, forwarded: false, forwardFrom: '', forwardSenderId: '' };
        }
        const nestedText = nested.text ? String(nested.text) : '';
        let text = ownText;
        if (nestedText && nestedText !== ownText) {
            text = ownText ? (ownText + '\n' + nestedText) : nestedText;
        }
        const link = msg.link;
        const chatName = link && link.chatName ? String(link.chatName).trim() : '';
        const nestedSender = safeString(nested.sender || nested.senderId);
        const nestedName = nestedSender && userNames[nestedSender] ? userNames[nestedSender] : '';
        const sourceChat = link && link.chatId ? safeString(link.chatId) : '';
        const chatTitle = sourceChat && chatTitles[sourceChat] ? chatTitles[sourceChat] : '';
        return {
            text: text,
            attaches: ownAtt.concat(attachList(nested)),
            forwarded: true,
            forwardFrom: chatName || nestedName || chatTitle || '',
            forwardSenderId: nestedSender
        };
    }

    function photoAttaches(list) {
        const out = [];
        const seen = {};
        (Array.isArray(list) ? list : []).forEach(function (att) {
            if (!att || typeof att !== 'object') return;
            const kind = String(att._type || att.type || '').toUpperCase();
            const url = String(att.baseUrl || att.baseRawUrl || '').trim();
            if (kind !== 'PHOTO' || !url) return;
            const ext = String(att.photoId || att.photoToken || url).slice(0, 128);
            if (seen[ext]) return;
            seen[ext] = true;
            out.push({
                kind: 'photo',
                ext_id: ext,
                name: 'photo.jpg',
                url: url
            });
        });
        return out;
    }

    function parseMessageBody(payload) {
        const msg = payload.message || payload.msg || payload;
        const chatId = safeString(payload.chatId || msg.chatId || payload.cid);
        const messageId = safeString(msg.id || msg.messageId || msg.mid);
        const senderId = safeString(msg.sender || msg.senderId || msg.from || msg.userId);
        const visible = visibleContent(msg);
        const text = visible.text || msg.body || (typeof msg.message === 'string' ? msg.message : '') || '';
        const attaches = visible.attaches;
        const chatObj = payload.chat || msg.chat || null;

        if (chatObj && chatId) {
            ingestChatType(Object.assign({ id: chatId }, chatObj));
            ingestChatMute(Object.assign({ id: chatId }, chatObj), payload);
            const title = extractContactName(chatObj) || (chatObj.title ? String(chatObj.title).trim() : '');
            if (title) chatTitles[chatId] = title;
        }

        const chatType = chatTypes[chatId]
            || (chatObj && chatObj.type ? String(chatObj.type) : '')
            || (payload.chatType ? String(payload.chatType) : '');

        if (chatId && chatType) chatTypes[chatId] = chatType;

        return { chatId, messageId, senderId, text, attaches, chatType, msg };
    }

    function handlePacket(packet) {
        if (!packet || typeof packet !== 'object') return;
        touchPacket();
        if (isMuteProbeLogging()) {
            probePacket(packet, 'ws_in');
        }

        const opcode = packet.opcode;
        const payload = packet.payload || {};

        if (opcode === OPCODE_CHAT_HISTORY && historyWaiters[packet.seq]) {
            const waiter = historyWaiters[packet.seq];
            delete historyWaiters[packet.seq];
            waiter(packet);
            return;
        }

        if (opcode === OPCODE_MSG_SEND && sendWaiters[packet.seq]) {
            const waiter = sendWaiters[packet.seq];
            delete sendWaiters[packet.seq];
            waiter(packet);
            return;
        }

        if (rpcWaiters[packet.seq]) {
            const waiter = rpcWaiters[packet.seq];
            delete rpcWaiters[packet.seq];
            waiter(packet);
            return;
        }

        if (opcode === OPCODE_AUTH_SNAPSHOT && packet.cmd === 1) {
            const profile = payload.profile || {};
            const profileContact = profile.contact && typeof profile.contact === 'object' ? profile.contact : {};
            myUserId = safeString(profile.id || profile.userId || profileContact.id || profileContact.userId) || readMyUserIdFromStorage();
            ingestContact(profileContact);
            if (profile.name) rememberUserName(myUserId, profile.name);
            ingestChatsMeta(payload.chats);
            ingestContactsList(payload.contacts);
            ingestContact(payload.contact);
            ingestSettingsChats(payload.settings);
            ingestChatConfig(payload.config, 'auth_snapshot_config');
            if (isVerboseLogging()) {
                ingestSettingsFromLocalStorage('auth_snapshot');
                ingestSettingsFromIndexedDB('auth_snapshot');
                logAuthSnapshotChats(packet);
            }
            if (isMuteProbeLogging()) {
                postMuteProbe({
                    source: 'auth_snapshot',
                    opcode: packet.opcode,
                    cmd: packet.cmd,
                    hasSettings: !!payload.settings,
                    hasConfig: !!payload.config,
                    settingsChats: summarizeSettingsChats(payload.settings),
                    configChats: summarizeSettingsChats(payload.config),
                    hints: findNotificationHints(packet).slice(0, 40),
                    chatCount: Array.isArray(payload.chats) ? payload.chats.length : 0
                });
                runMuteProbeScan('auth_snapshot');
                hookNetworkForMuteProbe();
            }
            sessionReady = true;
            everSynced = true;
            publishState();
            post('auth_ready', { userId: currentMyUserId() || '', userName: profile.name || '' });
            post('chats_synced', {
                chatCount: Array.isArray(payload.chats) ? payload.chats.length : 0
            });
            scheduleChatSnapshot(payload.chats);
            return;
        }

        if ((opcode === OPCODE_CONTACTS || opcode === OPCODE_PROFILES) && packet.cmd === 1) {
            ingestContactsList(payload.contacts);
            ingestContactsList(payload.profiles);
            ingestContactsList(payload.users);
            ingestContact(payload.contact);
            applyContactTitles();
            window.__fsMaxContactFetch = 'ok';
            if (snapshotChats.length) publishChatSnapshot();
            return;
        }

        if (opcode === OPCODE_NOTIF_CONTACT) {
            ingestContact(payload.contact || payload);
            ingestContactsList(payload.contacts);
            applyContactTitles();
            if (snapshotChats.length) publishChatSnapshot();
            return;
        }

        if (opcode === OPCODE_CONFIG || opcode === OPCODE_NOTIF_CONFIG) {
            logChatPacket(opcode === OPCODE_CONFIG ? 'opcode_config' : 'opcode_notif_config', packet);
            ingestSettingsChats(payload.settings);
            ingestChatConfig(payload.config, opcode === OPCODE_CONFIG ? 'opcode_config' : 'opcode_notif_config');
            if (payload.chat) ingestChatMute(payload.chat, payload);
            return;
        }

        if (opcode === 61) {
            logChatPacket('chat_personal_config', packet);
            ingestSettingsChats(payload.settings);
            ingestChatConfig(payload.config, 'chat_personal_config');
            ingestChatMute(payload.chat || payload, payload);
            if (payload.chatId !== undefined && payload.chatId !== null) {
                ingestChatMute({ id: payload.chatId }, payload);
            }
            return;
        }

        if (opcode === OPCODE_NOTIF_CHAT) {
            logChatPacket('notif_chat', packet);
            const chat = payload.chat || payload;
            const chatId = safeString(chat.id || payload.chatId);
            ingestChatType(chat);
            rememberChatPeer(chat);
            const type = safeString(chat.type || chatTypes[chatId] || '');
            const explicit = chat.title ? String(chat.title).trim() : '';
            const title = explicit || (type === 'DIALOG' ? '' : extractContactName(chat));
            if (chatId && title) chatTitles[chatId] = title;
            ingestChatMute(chat, payload);
            return;
        }

        if (opcode === OPCODE_NOTIF_MARK) {
            const chatId = safeString(payload.chatId);
            const userId = safeString(payload.userId);
            const mark = parseNumericField(payload.mark);
            const setAsUnread = payload.setAsUnread === true;
            const uid = currentMyUserId();

            if (chatId && mark !== null && uid && userId === uid && !setAsUnread) {
                updateChatReadMark(chatId, mark, 'notif_mark');
            }

            post('read_mark', {
                chatId: chatId,
                userId: userId,
                mark: mark,
                setAsUnread: setAsUnread,
                myUserId: uid || ''
            });
            return;
        }

        if (opcode === OPCODE_NOTIF_MESSAGE) {
            touchMessage();

            const parsed = parseMessageBody(payload);
            if (!parsed.messageId || !parsed.chatId) {
                if (isVerboseLogging()) {
                    post('debug_packet', { opcode: opcode, reason: 'missing_ids', payload: payload });
                }
                return;
            }

            if (!sessionReady) {
                post('message_traffic', {
                    reason: 'session_not_ready',
                    messageCount: window.__max2iMessageMessageCount || 0
                });
            }

            const muteFromMessage = extractDontDisturbUntil(parsed.msg, payload);
            if (muteFromMessage !== null && muteFromMessage !== undefined) {
                updateChatMuteState(parsed.chatId, muteFromMessage, 'notif_message');
            }

            if (shouldLogMessageChatEnvelope(payload, parsed)) {
                logChatPacket('notif_message_chat_envelope', packet, { chatId: parsed.chatId });
            }

            let senderName = resolveSenderName(parsed, payload);
            myUserId = currentMyUserId();
            const ownMessage = isOwnOutgoingMessage(parsed, senderName);
            if (!ownMessage && (parsed.chatType === 'DIALOG' || parsed.chatType === 'BOT')) {
                senderName = chatDisplayName(parsed.chatId) || senderName;
            } else if (ownMessage) {
                senderName = userNames[myUserId] || senderName;
            }
            if (parsed.senderId && senderName && ownMessage) rememberUserName(parsed.senderId, senderName);
            if ((parsed.chatType === 'GROUP' || parsed.chatType === 'CHAT') && parsed.senderId && !userNames[parsed.senderId]) {
                requestContacts([parsed.senderId]);
            }
            const forward = visibleContent(parsed.msg);
            if (forward.forwarded && forward.forwardSenderId && !forward.forwardFrom) {
                requestContacts([forward.forwardSenderId]);
            }

            post('message_observed', {
                chatId: parsed.chatId,
                messageId: parsed.messageId,
                sessionReady: sessionReady
            });

            const messageTime = parseNumericField(parsed.msg.time || parsed.msg.timestamp);
            const chatMark = parseNumericField(payload.mark);
            const unread = parseNumericField(payload.unread);

            post('new_message', {
                chatId: parsed.chatId,
                messageId: parsed.messageId,
                senderId: parsed.senderId,
                senderName: senderName,
                chatTitle: chatDisplayName(parsed.chatId),
                text: parsed.text,
                timestamp: safeString(parsed.msg.time || parsed.msg.timestamp),
                messageTime: messageTime,
                chatMark: chatMark,
                unread: unread,
                chatType: parsed.chatType,
                isMutedChat: isChatIdMuted(parsed.chatId),
                chatTypeKnown: isChatTypeKnown(parsed.chatId) || !!parsed.chatType,
                chatMuteKnown: isChatMuteKnown(parsed.chatId),
                hasAttachment: Array.isArray(parsed.attaches) && parsed.attaches.length > 0,
                attaches: photoAttaches(parsed.attaches),
                forwarded: !!forward.forwarded,
                forwardFrom: forward.forwardFrom || '',
                forwardSenderId: forward.forwardSenderId || '',
                myUserId: myUserId || '',
                isOwnMessage: ownMessage
            });
        }
    }

    function processRawMessageData(data) {
        if (data instanceof Blob) {
            data.arrayBuffer().then(function (buf) {
                const packet = parsePacket(buf);
                if (packet) handlePacket(packet);
            }).catch(function () {});
            return;
        }
        const packet = parsePacket(data);
        if (packet) handlePacket(packet);
    }

    function hookWebSocket() {
        const NativeWS = window.WebSocket;
        if (!NativeWS || NativeWS.__max2iMessageHooked) return;

        function WrappedWebSocket(url, protocols) {
            const ws = protocols !== undefined
                ? new NativeWS(url, protocols)
                : new NativeWS(url);

            ws.addEventListener('message', function (event) {
                window.__fsMaxRawFrames = (window.__fsMaxRawFrames || 0) + 1;
                const data = event.data;
                window.__fsMaxRawKind = data == null ? 'null' : (data.constructor && data.constructor.name) || typeof data;
                if (!window.__fsMaxFrameHead && data instanceof ArrayBuffer) {
                    const bytes = new Uint8Array(data);
                    window.__fsMaxFrameHead = Array.from(bytes.slice(0, 12));
                    window.__fsMaxFrameLen = bytes.length;
                }
                processRawMessageData(event.data);
            });

            const nativeSend = ws.send.bind(ws);
            ws.send = function (data) {
                try {
                    probeOutgoingWS(data);
                } catch (_) {}
                return nativeSend(data);
            };

            ws.addEventListener('close', function (event) {
                if (activeWebSocket === ws) {
                    activeWebSocket = null;
                }
                sessionReady = false;
                publishState();
                post('ws_closed', {
                    url: safeString(url),
                    code: event.code,
                    reason: event.reason ? String(event.reason) : '',
                    wasClean: event.wasClean
                });
            });

            ws.addEventListener('open', function () {
                activeWebSocket = ws;
                sessionReady = everSynced;
                publishState();
                post('ws_open', { url: safeString(url), resumed: everSynced });
            });

            return ws;
        }

        try {
            WrappedWebSocket.prototype = NativeWS.prototype;
        } catch (_) {}

        ['CONNECTING', 'OPEN', 'CLOSING', 'CLOSED'].forEach(function (key) {
            if (key in NativeWS) {
                try { WrappedWebSocket[key] = NativeWS[key]; } catch (_) {}
            }
        });

        WrappedWebSocket.__max2iMessageHooked = true;
        try {
            window.WebSocket = WrappedWebSocket;
        } catch (e) {
            throw new Error('assign WebSocket: ' + (e && e.message ? e.message : e));
        }
    }

    function checkAuth() {
        try {
            const token = localStorage.getItem('__oneme_auth');
            myUserId = myUserId || readMyUserIdFromStorage();
            post('auth_check', { hasToken: !!token, userId: myUserId || '' });
        } catch (_) {
            post('auth_check', { hasToken: false });
        }
    }

    function setupDOMFallback() {
        const observer = new MutationObserver(function () {
            const badges = document.querySelectorAll('[class*="unread"], [class*="badge"], [data-testid*="unread"]');
            if (badges.length > 0) {
                post('dom_activity', { badgeCount: badges.length });
            }
        });

        const startObserver = function () {
            if (!document.body) return;
            observer.observe(document.body, { childList: true, subtree: true, attributes: true });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', startObserver);
        } else {
            startObserver();
        }
    }

    function sendHeartbeat() {
        keepPageAwake();
        hookWebSocket();
        publishState();
        if (isVerboseLogging()) {
            ingestSettingsFromLocalStorage('heartbeat');
            ingestSettingsFromIndexedDB('heartbeat');
        }
        if (isMuteProbeLogging()) {
            runMuteProbeScan('heartbeat');
        }
        post('heartbeat', {
            lastPacketAt: window.__max2iMessageLastPacketAt || 0,
            lastMessageAt: window.__max2iMessageLastMessageAt || 0,
            packetCount: window.__max2iMessagePacketCount || 0,
            messageCount: window.__max2iMessageMessageCount || 0,
            sessionReady: sessionReady,
            everSynced: everSynced
        });
    }

    function coerceChatId(chatId) {
        const raw = safeString(chatId);
        if (/^-?\d+$/.test(raw)) {
            const num = Number(raw);
            if (Number.isSafeInteger(num)) return num;
        }
        return raw;
    }

    function rpc(opcode, payload, timeoutMs) {
        return new Promise(function (resolve) {
            if (!activeWebSocket || activeWebSocket.readyState !== 1) {
                resolve({ ok: false, error: 'no_websocket' });
                return;
            }
            if (typeof window.__fsMaxPackFrame !== 'function') {
                resolve({ ok: false, error: 'codec_missing' });
                return;
            }
            const seq = outgoingSeq++;
            const timer = setTimeout(function () {
                delete rpcWaiters[seq];
                resolve({ ok: false, error: 'timeout' });
            }, timeoutMs || 12000);
            rpcWaiters[seq] = function (packet) {
                clearTimeout(timer);
                if (!packet || packet.cmd !== 1) {
                    const body = packet && packet.payload ? packet.payload : {};
                    const err = body.error || body.message || 'rejected';
                    resolve({ ok: false, error: String(err) });
                    return;
                }
                resolve({ ok: true, payload: packet.payload || {} });
            };
            try {
                activeWebSocket.send(window.__fsMaxPackFrame({
                    cmd: 0,
                    seq: seq,
                    opcode: opcode,
                    payload: payload || {}
                }));
            } catch (e) {
                clearTimeout(timer);
                delete rpcWaiters[seq];
                resolve({ ok: false, error: e && e.message ? String(e.message) : 'rpc_failed' });
            }
        });
    }

    function phoneQuery(raw) {
        const digits = String(raw || '').replace(/\D+/g, '');
        if (digits.length < 10 || digits.length > 15) return '';
        if (digits.length === 11 && digits.charAt(0) === '8') return '+7' + digits.slice(1);
        return '+' + digits;
    }

    function dialogChatId(peerId) {
        const me = currentMyUserId();
        const peer = safeString(peerId);
        if (!me || !peer) return '';
        try {
            return (BigInt(me) ^ BigInt(peer)).toString();
        } catch (_) {
            return '';
        }
    }

    function existingChatForPeer(peerId) {
        const peer = safeString(peerId);
        if (!peer) return '';
        const ids = Object.keys(chatPeers);
        for (let i = 0; i < ids.length; i++) {
            if (chatPeers[ids[i]] === peer) return ids[i];
        }
        return '';
    }

    function personFromContact(contact, phone) {
        if (!contact || typeof contact !== 'object') return null;
        const id = safeString(contact.id || contact.userId || contact.contactId);
        const me = currentMyUserId() || '';
        if (!id || (me && id === me)) return null;
        ingestContact(contact);
        const name = extractContactName(contact) || userNames[id] || '';
        return {
            peer_ext: id,
            name: name,
            phone: phone || safeString(contact.phone || ''),
            chat_ext: existingChatForPeer(id) || dialogChatId(id),
            kind: 'direct'
        };
    }

    function collectPeople(node, out, seen) {
        if (!node) return;
        if (Array.isArray(node)) {
            node.forEach(function (item) { collectPeople(item, out, seen); });
            return;
        }
        if (typeof node !== 'object') return;
        const type = String(node.type || node.chatType || node.kind || '').toUpperCase();
        if (type === 'GROUP' || type === 'CHAT' || type === 'CHANNEL') return;
        if (node.contact && typeof node.contact === 'object') {
            collectPeople(node.contact, out, seen);
            return;
        }
        if (node.lastMessage || node.participants || node.owner) return;
        const person = personFromContact(node, '');
        if (person && person.name && !seen[person.peer_ext]) {
            seen[person.peer_ext] = true;
            out.push(person);
        }
    }

    function nameFits(query, name) {
        const needle = String(query || '').trim().toLowerCase();
        const hay = String(name || '').toLowerCase();
        if (needle.length < 2 || !hay) return false;
        if (hay.indexOf(needle) !== -1) return true;
        const tokens = needle.split(/[^\p{L}\p{N}]+/u).filter(function (token) {
            return token.length >= 3;
        });
        if (!tokens.length) return false;
        return tokens.every(function (token) {
            return hay.indexOf(token) !== -1;
        });
    }

    function localNameHits(query) {
        const needle = String(query || '').trim().toLowerCase();
        const out = [];
        if (needle.length < 2) return out;
        Object.keys(userNames).forEach(function (id) {
            const name = String(userNames[id] || '');
            if (!nameFits(needle, name)) return;
            if (id === (currentMyUserId() || '')) return;
            out.push({
                peer_ext: id,
                name: name,
                phone: '',
                chat_ext: existingChatForPeer(id) || dialogChatId(id),
                kind: 'direct'
            });
        });
        return out;
    }

    function mergePeople(groups) {
        const out = [];
        const seen = {};
        groups.forEach(function (group) {
            (group || []).forEach(function (person) {
                if (!person || !person.peer_ext || seen[person.peer_ext]) return;
                seen[person.peer_ext] = true;
                out.push(person);
            });
        });
        return out.slice(0, 40);
    }

    function chatTitleHits(query) {
        const extra = [];
        const needle = String(query || '').trim().toLowerCase();
        Object.keys(chatTitles).forEach(function (chatId) {
            const type = String(chatTypes[chatId] || '').toUpperCase();
            const title = String(chatTitles[chatId] || '');
            if (!title || !nameFits(needle, title)) return;
            const group = type === 'GROUP' || type === 'CHAT' || type === 'CHANNEL';
            const peer = group ? chatId : (chatPeers[chatId] || chatId);
            extra.push({
                peer_ext: peer,
                name: title,
                phone: '',
                chat_ext: chatId,
                kind: type === 'CHANNEL' ? 'channel' : (group ? 'group' : 'direct')
            });
        });
        return extra;
    }

    window.__fsMaxSearchPeople = function (query) {
        const q = String(query || '').trim();
        if (!q) return Promise.resolve({ ok: false, error: 'empty_query', people: [] });
        const phone = phoneQuery(q);
        const tasks = [];
        if (phone) {
            tasks.push(rpc(OPCODE_SEARCH_PHONE, { phone: phone }).then(function (res) {
                if (!res.ok) return [];
                const person = personFromContact((res.payload || {}).contact, phone);
                return person ? [person] : [];
            }));
        } else {
            tasks.push(rpc(OPCODE_SEARCH_GLOBAL, { query: q, count: 20, type: 'ALL' }).then(function (res) {
                if (!res.ok) return [];
                const found = [];
                const seen = {};
                const payload = res.payload || {};
                collectPeople(payload.contact, found, seen);
                collectPeople(payload.items, found, seen);
                collectPeople(payload.contacts, found, seen);
                collectPeople(payload.users, found, seen);
                collectPeople(payload.chats, found, seen);
                return found;
            }));
        }
        return loadChatCatalog().then(function () {
            return Promise.all(tasks);
        }).then(function (parts) {
            return { ok: true, people: mergePeople([chatTitleHits(q), localNameHits(q)].concat(parts)) };
        });
    };

    window.__fsMaxOpenChat = function (chatId) {
        const id = safeString(chatId);
        if (!id) return Promise.resolve({ ok: false, error: 'peer_missing' });
        const title = chatTitles[id] || id;
        return window.__fsMaxLoadHistory(id, Date.now(), 20).then(function (hist) {
            return {
                ok: true,
                peer_ext: id,
                chat_ext: id,
                title: title,
                existed: !!(hist && hist.ok),
                messages: hist && hist.ok && Array.isArray(hist.messages) ? hist.messages : []
            };
        });
    };

    window.__fsMaxOpenDialog = function (peerId) {
        const peer = safeString(peerId);
        const chatExt = existingChatForPeer(peer) || dialogChatId(peer);
        if (!peer || !chatExt) {
            return Promise.resolve({ ok: false, error: 'peer_missing' });
        }
        const known = userNames[peer] || '';
        const finish = function (title) {
            return window.__fsMaxLoadHistory(chatExt, Date.now(), 1).then(function (hist) {
                return {
                    ok: true,
                    peer_ext: peer,
                    chat_ext: chatExt,
                    title: title || known || peer,
                    existed: !!(hist && hist.ok),
                    messages: hist && hist.ok && Array.isArray(hist.messages) ? hist.messages : []
                };
            });
        };
        if (known) return finish(known);
        return rpc(OPCODE_CONTACTS, { contactIds: [coerceChatId(peer)], count: 1 }).then(function (res) {
            if (res.ok) {
                ingestContactsList((res.payload || {}).contacts);
                ingestContact((res.payload || {}).contact);
            }
            return finish(userNames[peer] || '');
        });
    };

    window.__fsMaxLoadHistory = function (chatId, fromMs, backward) {
        return new Promise(function (resolve) {
            if (!activeWebSocket || activeWebSocket.readyState !== 1) {
                resolve({ ok: false, error: 'no_websocket' });
                return;
            }
            if (typeof window.__fsMaxPackFrame !== 'function') {
                resolve({ ok: false, error: 'codec_missing' });
                return;
            }
            const seq = outgoingSeq++;
            const from = Number(fromMs) || Date.now();
            const count = Math.max(1, Math.min(50, Number(backward) || 30));
            const timer = setTimeout(function () {
                delete historyWaiters[seq];
                resolve({ ok: false, error: 'history_timeout' });
            }, 12000);
            historyWaiters[seq] = function (packet) {
                clearTimeout(timer);
                if (!packet || packet.cmd !== 1) {
                    resolve({ ok: false, error: 'history_rejected' });
                    return;
                }
                const body = packet.payload || {};
                const rows = Array.isArray(body.messages) ? body.messages : [];
                const myId = currentMyUserId() || '';
                const messages = rows.map(function (msg) {
                    const sender = safeString(msg && (msg.sender || msg.senderId));
                    const visible = visibleContent(msg);
                    const attaches = visible.attaches;
                    const text = visible.text;
                    return {
                        messageId: safeString(msg && (msg.id || msg.messageId)),
                        senderId: sender,
                        senderName: sender && userNames[sender] ? userNames[sender] : '',
                        text: text,
                        time: parseNumericField(msg && (msg.time || msg.timestamp)) || 0,
                        hasAttachment: Array.isArray(attaches) && attaches.length > 0,
                        attaches: photoAttaches(attaches),
                        forwarded: !!visible.forwarded,
                        forwardFrom: visible.forwardFrom || '',
                        forwardSenderId: visible.forwardSenderId || '',
                        isOwnMessage: !!(myId && sender && sender === myId)
                    };
                }).filter(function (msg) {
                    return !!msg.messageId;
                });
                resolve({ ok: true, messages: messages });
            };
            try {
                activeWebSocket.send(window.__fsMaxPackFrame({
                    cmd: 0,
                    seq: seq,
                    opcode: OPCODE_CHAT_HISTORY,
                    payload: {
                        chatId: coerceChatId(chatId),
                        from: from,
                        backward: count,
                        forward: 0,
                        getMessages: true,
                        getChat: false
                    }
                }));
            } catch (e) {
                clearTimeout(timer);
                delete historyWaiters[seq];
                resolve({ ok: false, error: e && e.message ? String(e.message) : 'history_failed' });
            }
        });
    };

    window.__max2iMessageSendText = function (chatId, text) {
        return new Promise(function (resolve) {
            if (!activeWebSocket || activeWebSocket.readyState !== 1) {
                resolve({ ok: false, error: 'no_websocket' });
                return;
            }
            const body = safeString(text).trim();
            if (!body) {
                resolve({ ok: false, error: 'empty_text' });
                return;
            }
            if (typeof window.__fsMaxPackFrame !== 'function') {
                resolve({ ok: false, error: 'codec_missing' });
                return;
            }
            const cid = Date.now();
            const seq = outgoingSeq++;
            const payload = {
                chatId: coerceChatId(chatId),
                message: {
                    text: body,
                    cid: cid,
                    elements: [],
                    attaches: []
                },
                notify: true
            };
            const timer = setTimeout(function () {
                delete sendWaiters[seq];
                resolve({ ok: false, error: 'unconfirmed', cid: safeString(cid) });
            }, 12000);
            sendWaiters[seq] = function (packet) {
                clearTimeout(timer);
                if (!packet || packet.cmd !== 1) {
                    const err = packet && packet.payload && packet.payload.error
                        ? String(packet.payload.error)
                        : 'send_rejected';
                    resolve({ ok: false, error: err, cid: safeString(cid) });
                    return;
                }
                const reply = packet.payload || {};
                const msg = reply.message && typeof reply.message === 'object' ? reply.message : {};
                const messageId = safeString(msg.id || msg.messageId);
                if (!messageId) {
                    resolve({ ok: false, error: 'unconfirmed', cid: safeString(cid) });
                    return;
                }
                resolve({
                    ok: true,
                    cid: safeString(cid),
                    seq: seq,
                    provider_msg_id: messageId,
                    messageId: messageId
                });
            };
            try {
                activeWebSocket.send(window.__fsMaxPackFrame({
                    cmd: 0,
                    seq: seq,
                    opcode: OPCODE_MSG_SEND,
                    payload: payload
                }));
                post('max_send_result', {
                    ok: true,
                    chatId: safeString(chatId),
                    cid: safeString(cid),
                    seq: seq,
                    textLength: body.length
                });
            } catch (e) {
                clearTimeout(timer);
                delete sendWaiters[seq];
                const message = e && e.message ? String(e.message) : String(e);
                post('max_send_result', {
                    ok: false,
                    chatId: safeString(chatId),
                    error: message
                });
                resolve({ ok: false, error: message });
            }
        });
    };

    window.__max2iMessageNativePing = function () {
        keepPageAwake();
        hookWebSocket();
        publishState();
        return {
            lastPacketAt: window.__max2iMessageLastPacketAt || 0,
            lastMessageAt: window.__max2iMessageLastMessageAt || 0,
            packetCount: window.__max2iMessagePacketCount || 0,
            messageCount: window.__max2iMessageMessageCount || 0,
            sessionReady: sessionReady,
            everSynced: everSynced,
            now: Date.now()
        };
    };

    window.__max2iMessageInstallStep = 'hookWebSocket';
    hookWebSocket();
    window.__max2iMessageInstallStep = 'keepPageAwake';
    keepPageAwake();
    window.__max2iMessageInstallStep = 'setupDOMFallback';
    setupDOMFallback();
    myUserId = readMyUserIdFromStorage();
    publishState();

    if (isMuteProbeLogging()) {
        hookNetworkForMuteProbe();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', checkAuth);
    } else {
        checkAuth();
    }

    setInterval(checkAuth, 5 * 60 * 1000);
    setInterval(sendHeartbeat, 60 * 1000);
    setInterval(keepPageAwake, 30 * 1000);

    window.__fsMaxUserNames = function () {
        const copy = {};
        Object.keys(userNames).forEach(function (id) {
            copy[id] = userNames[id];
        });
        return copy;
    };
    window.__fsMaxAskNames = function (ids) {
        const list = [];
        (Array.isArray(ids) ? ids : []).forEach(function (id) {
            const value = safeString(id);
            if (value && !userNames[value]) list.push(value);
        });
        return requestContacts(list);
    };
    window.__max2iMessageInstalled = true;
    window.__max2iMessageInstallStep = 'ready';
    post('monitor_ready', {});
    sendHeartbeat();
    } catch (e) {
        window.__max2iMessageInstalled = false;
        window.__max2iMessageInstallError = String(
            (window.__max2iMessageInstallStep || 'unknown') + ': ' + (e && e.message ? e.message : e)
        );
        console.error('[Max2iMessage] monitor install failed', e);
    }
})();
