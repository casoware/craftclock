#!/usr/bin/env bash
# Rebuild every image in docs/images from the committed plugin code (or a given tree-ish).
set -euo pipefail
cd "$(dirname "$0")"

../../bin/build-zip.sh "${1:-HEAD}"
trap 'docker compose --profile tools down --volumes --remove-orphans' EXIT
docker compose up --detach --wait wordpress
docker compose run --rm --name craftclock-demo-setup setup
docker compose run --rm --name craftclock-demo-capture capture
