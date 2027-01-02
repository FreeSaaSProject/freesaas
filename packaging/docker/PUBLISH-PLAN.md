# Docker image publication

Official images are approved after a successful local build, clean install, update, and data-persistence check. Local verify passed for `freesaas:verify-1.1.36`. Release `v1.1.37` pushed `ghcr.io/freesaasproject/freesaas` tags `1.1.37`, `1.1`, and `latest` for `linux/amd64` and `linux/arm64`. The GHCR package is public: anonymous `docker pull ghcr.io/freesaasproject/freesaas:1.1.37` works. Docker Hub was skipped because those secrets are absent.

## Image

- `Dockerfile` builds `php:8.2-apache-bookworm` with `pdo_mysql`, `curl`, `zip`, and `mbstring`.
- `docker/entrypoint.sh` creates `cfg/config.ini` from the example when the file is absent, applies `FREESAAS_DB_*`, and generates unique salts only while the example placeholders remain.
- Config, `var/`, and uploads live on volumes. Replacing the image does not wipe MySQL.
- The public image excludes `cfg/config.ini`, `var/`, dumps, private themes, `modules/fp_berd`, and `modules/likespa`.

## Local check

```bash
docker build -t freesaas:verify-1.1.36 .
bin/docker-verify.sh
```

The verify script uses Compose project `freesaas-verify` and port `18081`. It does not mount the working tree.

## Release pipeline

`.github/workflows/docker-publish.yml` builds `linux/amd64` and `linux/arm64`.

- Push happens on a published GitHub Release after CI is green.
- GHCR: `ghcr.io/freesaasproject/freesaas`
- Docker Hub: `${DOCKERHUB_USERNAME}/freesaas` when `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN` secrets exist
- Tags: the release version, `major.minor`, and `latest` on a release

`workflow_dispatch` builds without pushing unless `publish=true`.

## Run a published image

```bash
FREESAAS_IMAGE=ghcr.io/freesaasproject/freesaas:1.1.37 \
  docker compose -f docker-compose.image.yml up -d
docker compose -f docker-compose.image.yml exec app \
  php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json
```
