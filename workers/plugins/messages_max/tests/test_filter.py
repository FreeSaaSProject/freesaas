#!/usr/bin/env python3
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PLUGIN))

from filter import chat_kind, event_chat, should_batch, should_forward  # noqa: E402


def payload(**fields):
    base = {
        "chatId": "11",
        "messageId": "m1",
        "chatType": "DIALOG",
        "chatTypeKnown": True,
        "chatMuteKnown": True,
        "isMutedChat": False,
        "text": "hello",
        "hasAttachment": False,
        "isOwnMessage": False,
        "chatTitle": "Анна",
        "senderId": "2",
        "senderName": "Анна",
        "messageTime": 1700000000,
    }
    base.update(fields)
    return base


class FilterTest(unittest.TestCase):
    def test_personal_and_bot_pass(self) -> None:
        self.assertTrue(should_forward(payload()))
        self.assertTrue(should_forward(payload(chatType="BOT")))
        self.assertFalse(should_batch(payload()))
        self.assertEqual(chat_kind("DIALOG"), "direct")
        self.assertEqual(chat_kind("BOT"), "bot")

    def test_groups_are_batched(self) -> None:
        self.assertTrue(should_batch(payload(chatType="GROUP", chatTitle="Смена")))
        self.assertTrue(should_batch(payload(chatType="CHAT", chatTitle="Смена")))
        self.assertFalse(should_forward(payload(chatType="GROUP", chatTitle="Смена")))
        self.assertEqual(chat_kind("GROUP"), "group")
        self.assertEqual(chat_kind("CHAT"), "group")

    def test_channels_unknown_and_muted_stay_local(self) -> None:
        for kind in ("CHANNEL", ""):
            self.assertFalse(should_forward(payload(chatType=kind, chatTypeKnown=kind != "")))
            self.assertFalse(should_batch(payload(chatType=kind, chatTypeKnown=kind != "")))
        self.assertFalse(should_forward(payload(isMutedChat=True)))
        self.assertFalse(should_batch(payload(chatType="GROUP", isMutedChat=True)))
        self.assertFalse(should_forward(payload(chatTypeKnown=False, chatType="")))

    def test_event_maps_own_message(self) -> None:
        chat = event_chat(payload(isOwnMessage=True, text="ответ"))
        self.assertEqual(chat["kind"], "direct")
        self.assertEqual(chat["messages"][0]["direction"], "out")

    def test_group_keeps_the_writer_name(self) -> None:
        chat = event_chat(payload(chatType="GROUP", chatTitle="Смена", senderName="Борис"))
        self.assertEqual(chat["kind"], "group")
        self.assertEqual(chat["title"], "Смена")
        self.assertEqual(chat["messages"][0]["sender_name"], "Борис")

    def test_forward_keeps_the_source_name(self) -> None:
        chat = event_chat(payload(forwarded=True, forwardFrom="Канал", text="текст"))
        self.assertEqual(chat["messages"][0]["forwarded"], 1)
        self.assertEqual(chat["messages"][0]["forward_from"], "Канал")


if __name__ == "__main__":
    unittest.main()
