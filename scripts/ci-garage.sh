#!/usr/bin/env bash
# Starts a throwaway Garage S3 node for CI and creates the 10 test buckets the FileStore tests use
# (same image and garage.toml as infra/local; buckets as scripts/setup-local.ps1 makes them).
# Needs AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY (CI-only values, set in the workflow).
# Optional: GARAGE_CI_NAME (container name, default garage-ci), GARAGE_CI_PORT (host port, default 3900).
set -euo pipefail

name="${GARAGE_CI_NAME:-garage-ci}"
port="${GARAGE_CI_PORT:-3900}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

docker run -d --name "$name" -p "127.0.0.1:${port}:3900" \
  -e GARAGE_RPC_SECRET="$(openssl rand -hex 32)" \
  -e GARAGE_ADMIN_TOKEN="$(openssl rand -hex 16)" \
  -e GARAGE_METRICS_TOKEN="$(openssl rand -hex 16)" \
  -e GARAGE_DEFAULT_ACCESS_KEY="$AWS_ACCESS_KEY_ID" \
  -e GARAGE_DEFAULT_SECRET_KEY="$AWS_SECRET_ACCESS_KEY" \
  -e GARAGE_DEFAULT_BUCKET=local-smoke \
  -v "${root}/infra/local/garage/garage.toml:/etc/garage.toml:ro" \
  dxflrs/garage:v2.6.0 /garage server --single-node --default-bucket >/dev/null

# Wait until the node answers and the default key exists (single-node layout is applied at start).
for _ in $(seq 1 30); do
  if docker exec "$name" /garage key info "$AWS_ACCESS_KEY_ID" >/dev/null 2>&1; then break; fi
  sleep 2
done
docker exec "$name" /garage key info "$AWS_ACCESS_KEY_ID" >/dev/null

for bucket in vault clinical-docs recordings replay-cache staging exports public-media backups health-videos intake; do
  docker exec "$name" /garage bucket create "dorodi-test-${bucket}" >/dev/null
  docker exec "$name" /garage bucket allow --read --write --owner "dorodi-test-${bucket}" --key "$AWS_ACCESS_KEY_ID" >/dev/null
done
echo "Garage ready on 127.0.0.1:${port} with 10 test buckets."
