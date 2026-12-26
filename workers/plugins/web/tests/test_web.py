import http.server
import sys
import threading
import unittest
import urllib.request
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import netguard  # noqa: E402
import pages  # noqa: E402
import search  # noqa: E402


class NetGuard(unittest.TestCase):
    def test_private_addresses(self):
        for ip in ("127.0.0.1", "10.0.0.1", "192.168.1.50", "172.16.0.1", "169.254.169.254", "100.64.0.1", "0.0.0.0", "::1", "fe80::1", "fc00::1", "::ffff:127.0.0.1", "64:ff9b::7f00:1", "2002:7f00:1::", "224.0.0.1", "198.18.0.1"):
            self.assertFalse(netguard.is_public(ip), ip)
        for ip in ("8.8.8.8", "2606:4700:4700::1111", "::ffff:8.8.8.8"):
            self.assertTrue(netguard.is_public(ip), ip)

    def test_names_and_ports(self):
        for host, port in (("localhost", 80), ("127.1", 80), ("2130706433", 80), ("0x7f000001", 80), ("8.8.8.8", 22), ("", 80)):
            with self.assertRaises(netguard.Blocked, msg=host):
                netguard.resolve(host, port)

    def test_one_private_answer_refuses_the_name(self):
        with mock.patch.object(netguard.socket, "getaddrinfo", return_value=[(2, 1, 6, "", ("8.8.8.8", 80)), (2, 1, 6, "", ("10.0.0.5", 80))]):
            with self.assertRaises(netguard.Blocked):
                netguard.resolve("rebind.example", 80)

    def test_connects_to_the_checked_address(self):
        with mock.patch.object(netguard.socket, "getaddrinfo", return_value=[(2, 1, 6, "", ("8.8.8.8", 80))]), mock.patch.object(netguard.socket, "create_connection") as c:
            netguard.connect("a.example", 80, 1)
            self.assertEqual(c.call_args[0][0], ("8.8.8.8", 80))

    def test_proxy_refuses_this_machine(self):
        srv = http.server.HTTPServer(("127.0.0.1", 0), http.server.SimpleHTTPRequestHandler)
        threading.Thread(target=srv.serve_forever, daemon=True).start()
        op = urllib.request.build_opener(urllib.request.ProxyHandler({"http": netguard.GuardProxy().url}))
        for host in ("127.0.0.1", "localhost"):
            with self.assertRaises(Exception) as e:
                op.open(f"http://{host}:{srv.server_port}/", timeout=5)
            self.assertIn("403", str(e.exception))
        srv.shutdown()


class Pages(unittest.TestCase):
    def test_bad_urls(self):
        for u in ("file:///etc/passwd", "ftp://a.ru/", "http://u:p@a.ru/", "javascript:1", "http://", "http://a b.ru/"):
            with self.assertRaises(pages.PageError, msg=u):
                pages.clean_url(u)
        self.assertEqual(pages.clean_url("https://ru.wikipedia.org/wiki/Лена#x"), "https://ru.wikipedia.org/wiki/%D0%9B%D0%B5%D0%BD%D0%B0")

    def test_redirect_to_private_is_refused(self):
        with self.assertRaises(pages.PageError) as e:
            pages.get("http://127.0.0.1:80/")
        self.assertIn("blocked", str(e.exception))

    def test_bomb(self):
        import gzip

        raw = gzip.compress(b"0" * (pages.MAX_BYTES * 3))
        self.assertLessEqual(len(pages._inflate(raw, "gzip")), pages.MAX_BYTES)

    def test_passages(self):
        text = "\n".join(["Вода бывает разной. " * 20, "Длина реки Лена составляет 4294 километра. " + "x" * 300, "Погода в городе хорошая. " * 20])
        got = pages.passages(text, "какова длина реки Лены", limit=2)
        self.assertEqual(len(got), 2)
        self.assertIn("4294", got[1])


class Search(unittest.TestCase):
    def test_yandex_xml(self):
        xml = """<?xml version="1.0" encoding="utf-8"?><yandexsearch version="1.0"><response><results><grouping><group><doc id="1"><url>https://a.ru/x</url><title>Река <hlword>Лена</hlword></title><passages><passage>Длина 4294 км</passage></passages></doc></group></grouping></results></response></yandexsearch>"""
        self.assertEqual(search.parse_yandex(xml.encode()), [{"title": "Река Лена", "url": "https://a.ru/x", "snippet": "Длина 4294 км"}])
        with self.assertRaises(pages.PageError):
            search.parse_yandex(b'<yandexsearch><response><error code="42">bad key</error></response></yandexsearch>')

    def test_spare_provider(self):
        class R:
            def wait(self, host):
                pass

        bad = mock.Mock(side_effect=pages.PageError("bad_key"))
        ok = mock.Mock(return_value=[{"title": "t", "url": "https://a.ru/", "snippet": ""}])
        with mock.patch.dict(search.PROVIDERS, {"yandex": bad, "brave": ok, "wikipedia": ok}):
            r = search.search(R(), {"yandex": {"key": "k"}}, "q", 5, "ru")
        self.assertEqual((r["provider"], r["errors"]), ("wikipedia", {"yandex": "bad_key"}))

    def test_site_after_captcha_is_left_alone(self):
        s = search.SiteSearch([], 2, lambda *a: None)
        s.sites = ["yandex", "ddg"]
        s.window = mock.Mock(ok=True)
        s.window.html.return_value = ("https://yandex.ru/showcaptcha?x=1", [])
        with self.assertRaises(pages.PageError):
            s.find("yandex", "q", 5)
        self.assertEqual(s.order(), ["ddg"])
        s.window.html.return_value = ("https://duckduckgo.com/?q=q", [{"title": " A  b", "url": "https://a.ru/", "snippet": "x"}, {"title": "ad", "url": "https://duckduckgo.com/y.js?ad", "snippet": ""}])
        self.assertEqual(s.find("ddg", "q", 5), [{"title": "A b", "url": "https://a.ru/", "snippet": "x"}])
        s.find("ddg", "q", 5)
        self.assertEqual(s.order(), [])  # daily limit

    def test_bing_redirect(self):
        self.assertEqual(search.real_url("https://www.bing.com/ck/a?p=1&u=a1aHR0cHM6Ly9hLnJ1Lw&ntb=1"), "https://a.ru/")


if __name__ == "__main__":
    unittest.main()
