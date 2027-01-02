#!/usr/bin/env bash
# Build FreeSaaS release artifacts (new UpdateEngine only):
#   - freesaas-<ver>.zip          FULL tree (private modules excluded; core apply + offline)
#   - freesaas-platform-<ver>.zip platform only: app, bin, core, updates, catalog
#   - freesaas-module-<id>-<ver>.zip  one zip per public module (stable install)
#   - freesaas-manifest.json      {kind:"full", version, sha256, artifact}
#   - freesaas-catalog.json       copy of modules-catalog.json (installable modules)
#   - modules-catalog.json        regenerated at repo root (also inside the zip)
#
# External module from another repo:
#   bin/build-release-artifacts.sh --module=id
#
# Usage:
#   PRIVATE_MODULES=likespa bin/build-release-artifacts.sh
#   PRIVATE_THEMES=likespa,balance bin/build-release-artifacts.sh
#   bin/build-release-artifacts.sh --module=id [--channel=stable]
#
# Defaults: omit private packs (likespa, fp_berd) and instance storefront themes.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="${DIST_DIR:-$ROOT/dist}"
PRIVATE_MODULES="${PRIVATE_MODULES:-likespa,fp_berd}"
PRIVATE_THEMES="${PRIVATE_THEMES:-likespa,balance}"
ONLY_MODULE=""
CHANNEL="${CHANNEL:-stable}"

for arg in "$@"; do
  case "$arg" in
    --module=*) ONLY_MODULE="${arg#--module=}" ;;
    --channel=*) CHANNEL="${arg#--channel=}" ;;
    --help|-h)
      echo "Usage: $0 [--module=id] [--channel=stable]"
      exit 0
      ;;
  esac
done

mkdir -p "$DIST"
# Canonical platform version: modules/core/module.json (root VERSION is derived).
VERSION="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo trim((string)($j["version"]??""));' "$ROOT/modules/core/module.json")"
if [[ -z "$VERSION" ]]; then
  echo "error: modules/core/module.json missing version" >&2
  exit 1
fi
printf '%s\n' "$VERSION" > "$ROOT/VERSION"

sha256_file() {
  if command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "$1" | awk '{print $1}'
  else
    sha256sum "$1" | awk '{print $1}'
  fi
}

# Sign a staged folder in place. No-op when FREESAAS_SIGN_KEY is unset.
sign_stage() {
  local dir="$1"
  if [[ -n "${FREESAAS_SIGN_KEY:-}" ]]; then
    php "$ROOT/bin/sign-release.php" sign --key="$FREESAAS_SIGN_KEY" --dir="$dir"
  fi
}

if [[ -n "$ONLY_MODULE" ]]; then
  mid="$ONLY_MODULE"
  mod_dir="$ROOT/modules/$mid"
  if [[ ! -f "$mod_dir/module.json" ]]; then
    echo "Missing modules/$mid/module.json" >&2
    exit 1
  fi
  mver="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["version"]??"0.0.0";' "$mod_dir/module.json")"
  name="freesaas-module-${mid}-${mver}.zip"
  zip="$DIST/$name"
  rm -f "$zip"
  mstage="$(mktemp -d "${TMPDIR:-/tmp}/freesaas-mod.XXXXXX")"
  ( cd "$mod_dir" && tar -cf - --exclude='.DS_Store' . ) | ( cd "$mstage" && tar -xf - )
  sign_stage "$mstage"
  ( cd "$mstage" && zip -qr "$zip" . )
  rm -rf "$mstage"
  sha="$(sha256_file "$zip")"
  php -r '
    $d=["version"=>$argv[1],"channel"=>$argv[2],"kind"=>"module","module"=>$argv[3],
        "artifact"=>$argv[4],"url"=>$argv[4],"sha256"=>$argv[5]];
    file_put_contents($argv[6], json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
  ' "$mver" "$CHANNEL" "$mid" "$name" "$sha" "$DIST/freesaas-manifest.json"
  echo "Built $zip (sha256=$sha)"
  exit 0
fi

rm -f "$DIST"/freesaas-core-*.zip \
  "$DIST"/freesaas-[0-9]*.zip \
  "$DIST"/freesaas-module-*.zip \
  "$DIST"/freesaas-catalog.json \
  "$DIST"/freesaas-manifest.json

# Remote install catalog (Contents API + release asset).
PRIVATE_MODULES="$PRIVATE_MODULES" php "$ROOT/bin/build-modules-catalog.php"
PRIVATE_MODULES="$PRIVATE_MODULES" php "$ROOT/bin/build-modules-catalog.php" --out="$DIST/freesaas-catalog.json"

name="freesaas-${VERSION}.zip"
zip="$DIST/$name"
stage="$(mktemp -d "${TMPDIR:-/tmp}/freesaas-full.XXXXXX")"
# Prefer a controlled git tree (CI sets RELEASE_REF=github.sha) so local .env/dumps never ship.
RELEASE_REF="${RELEASE_REF:-}"
if [[ -n "$RELEASE_REF" ]] && git -C "$ROOT" rev-parse --verify "${RELEASE_REF}^{commit}" >/dev/null 2>&1; then
  echo "Staging from git archive $RELEASE_REF"
  git -C "$ROOT" archive --format=tar "$RELEASE_REF" | (cd "$stage" && tar -xf -)
  # Drop secrets/runtime that may still be tracked on old branches.
  rm -f "$stage/cfg/config.ini" "$stage/cfg/updates.ini" "$stage/cfg/updates.state.json" "$stage/cfg/secret.key"
  rm -rf "$stage/cfg/modules" "$stage/var" "$stage/dist" "$stage/docs/research"
  find "$stage/log" -name '*.log' -delete 2>/dev/null || true
  find "$stage/assets/uploads/logo" -mindepth 1 -delete 2>/dev/null || true
else
  echo "Staging from working tree (set RELEASE_REF for git archive)"
  (
    cd "$ROOT"
    tar -cf - \
      --exclude='./cfg/config.ini' \
      --exclude='./cfg/modules/*.ini' \
      --exclude='./cfg/updates.ini' \
      --exclude='./cfg/updates.state.json' \
      --exclude='./var' \
      --exclude='./log/*.log' \
      --exclude='./dist' \
      --exclude='./.git' \
      --exclude='./.DS_Store' \
      --exclude='./.env' \
      --exclude='./.env.*' \
      --exclude='./dumps' \
      --exclude='./dump' \
      --exclude='./backup' \
      --exclude='./backups' \
      --exclude='./*.sql' \
      --exclude='./*.dump' \
      --exclude='./**/*.sql' \
      --exclude='./**/*.dump' \
      --exclude='./assets/uploads/logo/*' \
      --exclude='./workers/host.local.json' \
      --exclude='./workers/.venv' \
      --exclude='./workers/var' \
      --exclude='./cfg/passphrase.txt' \
      --exclude='./cfg/secret.key' \
      --exclude='./docs/research' \
      --exclude='./workers/plugins/*/configs/local.ini' \
      --exclude='./workers/plugins/*/audioloader.ini' \
      --exclude='./workers/plugins/*/logs' \
      . \
    | (cd "$stage" && tar -xf -)
  )
fi

# Always strip Mac worker secrets / runtime (gitignored files can still enter working-tree stage).
rm -rf "$stage/docs/research"
rm -f "$stage/workers/host.local.json"
rm -f "$stage/cfg/passphrase.txt" "$stage/cfg/secret.key"
find "$stage/workers" -type f -path '*/configs/local.json' -delete 2>/dev/null || true
find "$stage/workers" -type f -path '*/configs/local.ini' -delete 2>/dev/null || true
find "$stage/workers" -type f -name 'audioloader.ini' -delete 2>/dev/null || true
find "$stage/workers" -type d -path '*/plugins/*/logs' -prune -exec rm -rf {} + 2>/dev/null || true
find "$stage/workers" -type d -name '.venv' -prune -exec rm -rf {} + 2>/dev/null || true
rm -rf "$stage/workers/var" 2>/dev/null || true
find "$stage/workers" -type d -name 'var' -path '*/plugins/*/var' -prune -exec rm -rf {} + 2>/dev/null || true
find "$stage/workers" -type f \( -name '*.pt' -o -name '*.onnx' -o -name '*.bin' \) -delete 2>/dev/null || true

if [[ -n "${PRIVATE_MODULES//[[:space:],]/}" ]]; then
  IFS=',' read -r -a priv <<< "$PRIVATE_MODULES"
  for mid in "${priv[@]}"; do
    mid="$(echo "$mid" | tr -d '[:space:]')"
    [[ -z "$mid" ]] && continue
    rm -rf "$stage/modules/$mid"
    echo "Excluded private module from zip: $mid"
  done
fi
if [[ -n "${PRIVATE_THEMES//[[:space:],]/}" ]]; then
  IFS=',' read -r -a priv_themes <<< "$PRIVATE_THEMES"
  for tid in "${priv_themes[@]}"; do
    tid="$(echo "$tid" | tr -d '[:space:]')"
    [[ -z "$tid" ]] && continue
    [[ "$tid" == "default" ]] && continue
    rm -rf "$stage/themes/$tid"
    echo "Excluded private theme from zip: $tid"
  done
fi
find "$stage" -name '.DS_Store' -delete 2>/dev/null || true
# Optional authenticity: FREESAAS_SIGN_KEY=<encrypted key file> (passphrase: prompt or FREESAAS_SIGN_PASSPHRASE).
# Writes release-manifest.json + .sig into the archive root; instances verify them (docs/agents/update.md).
if [[ -z "${FREESAAS_SIGN_KEY:-}" ]]; then
  echo "Not signed (set FREESAAS_SIGN_KEY to sign the archive)"
fi
sign_stage "$stage"
( cd "$stage" && zip -qr "$zip" . )

# Platform zip: core + updates only. New installs start here and add modules from the catalog.
# Re-sign after stripping product modules so the platform manifest matches the zip.
plat_name="freesaas-platform-${VERSION}.zip"
plat_zip="$DIST/$plat_name"
plat_stage="$(mktemp -d "${TMPDIR:-/tmp}/freesaas-plat.XXXXXX")"
( cd "$stage" && tar -cf - . ) | ( cd "$plat_stage" && tar -xf - )
if [[ -d "$plat_stage/modules" ]]; then
  for dir in "$plat_stage/modules"/*; do
    [[ -d "$dir" ]] || continue
    mid="$(basename "$dir")"
    if [[ "$mid" != "core" && "$mid" != "updates" ]]; then
      rm -rf "$dir"
    fi
  done
fi
rm -f "$plat_stage/release-manifest.json" "$plat_stage/release-manifest.sig"
sign_stage "$plat_stage"
( cd "$plat_stage" && zip -qr "$plat_zip" . )
rm -rf "$plat_stage"
echo "Built $plat_zip"

# Per-module zips for stable channel installs. Each zip is signed on its own.
mkdir -p "$DIST/modules"
for mf in "$stage"/modules/*/module.json; do
  [[ -f "$mf" ]] || continue
  mid="$(basename "$(dirname "$mf")")"
  [[ "$mid" == "core" ]] && continue
  mver="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["version"]??"0.0.0";' "$mf")"
  mzip="$DIST/modules/freesaas-module-${mid}-${mver}.zip"
  rm -f "$mzip"
  mstage="$(mktemp -d "${TMPDIR:-/tmp}/freesaas-mod.XXXXXX")"
  ( cd "$(dirname "$mf")" && tar -cf - --exclude='.DS_Store' --exclude='release-manifest.json' --exclude='release-manifest.sig' . ) | ( cd "$mstage" && tar -xf - )
  sign_stage "$mstage"
  ( cd "$mstage" && zip -qr "$mzip" . )
  rm -rf "$mstage"
done
echo "Built module zips in $DIST/modules"

rm -rf "$stage"
sha="$(sha256_file "$zip")"
php -r '
  $d=["version"=>$argv[1],"channel"=>$argv[2],"kind"=>"full",
      "artifact"=>$argv[3],"url"=>$argv[3],"sha256"=>$argv[4]];
  file_put_contents($argv[5], json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
' "$VERSION" "$CHANNEL" "$name" "$sha" "$DIST/freesaas-manifest.json"
echo "Built $zip (sha256=$sha)"
echo "Manifest $DIST/freesaas-manifest.json"
