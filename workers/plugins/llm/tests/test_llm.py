import base64
import json
import struct
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import worker  # noqa: E402


class Fake:
    ready = ["m"]
    error = ""
    fail = False

    def embed(self, model, texts):
        if self.fail:
            raise worker.LlmError("model_unavailable")
        return [[1.0, -0.5] for _ in texts]


class Req:
    client_id = "test"

    def __init__(self, method, path, body=None):
        self.method, self.path, self.body = method, path, body

    def json(self):
        return json.loads(json.dumps(self.body))


class Jobs(unittest.TestCase):
    def setUp(self):
        self.api = worker.Api(Fake(), "1")

    def job(self, **d):
        return self.api.handle(Req("POST", "/jobs", {"op": "embed", "model": "m", "texts": ["a"], **d}))

    def test_vectors(self):
        code, r = self.job(texts=["a", "b"])
        self.assertEqual((code, r["dim"], len(r["vectors"])), (200, 2, 2))
        self.assertEqual(struct.unpack("<2f", base64.b64decode(r["vectors"][0])), (1.0, -0.5))
        self.assertEqual(self.api.status()["texts"], 2)

    def test_refusals(self):
        self.assertEqual(self.job(op="chat")[0], 400)
        for bad in ([], ["x"] * 65, [""], [1], "a", ["x" * 20001]):
            self.assertEqual(self.job(texts=bad)[0], 400)
        self.assertEqual(self.job(model="other")[0], 503)
        self.assertEqual(self.api.handle(Req("GET", "/jobs"))[0], 404)

    def test_busy_and_failure_release_the_slot(self):
        self.api.active = worker.MAX_ACTIVE
        self.assertEqual(self.job()[0], 429)
        self.api.active = 0
        self.api.ollama.fail = True
        self.assertEqual(self.job()[0], 502)
        self.assertEqual((self.api.active, self.api.failed), (0, 1))


if __name__ == "__main__":
    unittest.main()
