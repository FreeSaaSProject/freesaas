# Local models (plugin `llm`)

Computes embeddings for the FreeSaaS module `memory` (search by meaning in personal chats). FreeSaaS calls the host gateway, `POST /v1/llm/jobs`:

```json
{"op": "embed", "model": "qwen3-embedding:0.6b", "texts": ["…"]}
```

The answer has `vectors`: base64 of little-endian float32. Up to 64 texts per call. Nothing is stored, texts are not logged.

The plugin runs its own `ollama serve` (127.0.0.1:11435, models in `models/`), so an Ollama used by somebody else on this machine stays as it is.

## Setup (macOS)

```bash
cd workers/plugins/llm && mkdir -p ollama
curl -fL https://github.com/ollama/ollama/releases/download/v0.13.3/ollama-darwin.tgz | tar xz -C ollama
# host.local.json: enabled_plugins += "llm"; gateway.clients[] of the instance: scopes += "llm.jobs"
./workers/bin/freesaas-workers start llm     # downloads the model (0.6 GB) on the first start
# restart the dashboard process so the gateway reads the new scope
```

FreeSaaS: `/edge-hosts` → host → tick the service «Personal memory».

Vectors of different models cannot be compared. After changing the model of `memory.embed_model` everything is indexed again.

Tests: `python workers/plugins/llm/tests/test_llm.py`.
