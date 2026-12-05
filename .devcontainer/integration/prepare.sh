#!/bin/sh
# SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu

composer install --working-dir=mcp --no-interaction --no-progress

nc_image=$(awk '$1 == "-" && $2 == "nc:" { nc = $3; gsub(/[^0-9]/, "", nc); db = "" }
	$1 == "db:" { db = $2 }
	nc == "35" && db == "sqlite" && $1 == "nc_image:" { print $2; exit }' .github/workflows/integration.yml)
imap_image=$(sed -n 's/^IMAP_IMAGE=//p' mcp/tests/Integration/ci/mail-cell.sh)
[ -n "$nc_image" ] && [ -n "$imap_image" ] || { echo "Missing integration image pins" >&2; exit 1; }
docker pull "$nc_image"
docker pull "$imap_image"
RUNNER_TEMP="$MCP_IT_DOWNLOAD_CACHE" sh mcp/tests/Integration/ci/mail-cell.sh cache
MCP_IT_LOCAL=1 RUNNER_TEMP="$MCP_IT_DOWNLOAD_CACHE" sh mcp/tests/Integration/ci/harness.sh tools
