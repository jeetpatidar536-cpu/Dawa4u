#!/bin/bash
# dawa4u services on a Google Cloud VM (Ubuntu). Used as the VM's startup script, so it runs on every boot.
# Settings come from the VM's metadata (set with gcloud, never stored in git):
#   d4u-secret      the shared secret from WordPress → dawa4u partners → Services (32+ characters)
#   d4u-api-domain  e.g. api.dawa4u.com (needs a DNS A record to this VM's IP)
#   d4u-origin      e.g. https://dawa4u.com
set -euo pipefail
exec > >(tee -a /var/log/dawa4u-setup.log) 2>&1
echo "== dawa4u setup $(date -u +%FT%TZ)"

# 2 GB swap so image builds and Kafka don't run out of memory on 4 GB.
if ! swapon --show | grep -q /swapfile; then
  [ -f /swapfile ] || { fallocate -l 2G /swapfile; chmod 600 /swapfile; mkswap /swapfile; }
  swapon /swapfile
  grep -q /swapfile /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# git is needed: Docker builds the services image straight from the GitHub repository.
if ! command -v git >/dev/null 2>&1; then
  apt-get update -y && apt-get install -y git ca-certificates curl
fi

if ! command -v docker >/dev/null 2>&1; then
  curl -fsSL https://get.docker.com | sh
fi
systemctl enable --now docker

mkdir -p /opt/dawa4u && cd /opt/dawa4u
curl -fsSL https://raw.githubusercontent.com/jeetpatidar536-cpu/dawa4u/stack/deploy/hostinger-compose.yml -o compose.yml

MD=http://metadata.google.internal/computeMetadata/v1/instance/attributes
get() { curl -fsS -H 'Metadata-Flavor: Google' "$MD/$1" 2>/dev/null || true; }
S="$(get d4u-secret)"
DOM="$(get d4u-api-domain)"
ORIGIN="$(get d4u-origin)"
if [ "${#S}" -lt 32 ]; then
  echo "dawa4u: no shared secret yet (metadata d4u-secret). Docker is ready; waiting."
  exit 0
fi

umask 077
{
  echo "D4U_SECRET=$S"
  echo "API_DOMAIN=${DOM:-api.dawa4u.com}"
  echo "ALLOWED_ORIGIN=${ORIGIN:-https://dawa4u.com}"
} > .env

docker compose -f compose.yml --env-file .env up -d --build
docker compose -f compose.yml ps
echo "== dawa4u services are up"
