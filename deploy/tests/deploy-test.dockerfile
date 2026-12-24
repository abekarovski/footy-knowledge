# The image deploy/tests/run.sh runs the deploy script tests in: bats, git, shellcheck, jq and PyYAML on the servers'
# Ubuntu release (24.04, noble), and Node.js (noble's nodejs, 18.x) for the node:test test of
# src/e2e/step-lookup.mjs (deploy/tests/step-lookup.test.mjs). flock, stat, sha256sum and base64 come with the base image
# (util-linux, coreutils).
FROM ubuntu:noble-20261110.1

RUN apt-get update \
    && apt-get install -y --no-install-recommends bats git shellcheck jq python3-yaml nodejs ca-certificates \
    && rm -rf /var/lib/apt/lists/*
