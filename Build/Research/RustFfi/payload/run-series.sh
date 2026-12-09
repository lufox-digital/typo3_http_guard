#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
#
# ADR-0020 research: runs measurement series of the payload prototype and
# writes the reports to Build/Research/RustFfi/measurements/.
#
# Usage: bash run-series.sh [series ...]
#
# A series name that starts with "jit" runs with OPcache and the tracing JIT;
# one that starts with "unsettled" runs the workloads without returning memory
# to the system between implementations; "memory" runs the peak memory script;
# every other name is a plain series.
# Without arguments: plain-1 jit plain-2 plain-3 unsettled memory.
#
# Environment:
#   HGP_EXTENSION  path of the PHP extension variant (payload/ext), optional
#   HGP_SIMDJSON   path of a simdjson extension, optional
#   HGP_OPTIONS    further options for compare-payload.php, for example --quick
#   HGP_DB_OPTIONS further options for measure-db-share.php
#   HGP_OUTPUT     directory for the reports (default: ../measurements)

set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
output="${HGP_OUTPUT:-$here/../measurements}"
extensions=()
if [[ -n "${HGP_EXTENSION:-}" ]]; then
    extensions+=(-d "extension=${HGP_EXTENSION}")
fi
if [[ -n "${HGP_SIMDJSON:-}" ]]; then
    extensions+=(-d "extension=${HGP_SIMDJSON}")
fi
if [[ $# -eq 0 ]]; then
    set -- plain-1 jit plain-2 plain-3 unsettled memory
fi
# shellcheck disable=SC2206 # the options are split on purpose
options=(${HGP_OPTIONS:-})
# shellcheck disable=SC2206
database_options=(${HGP_DB_OPTIONS:-})
status=0
for series in "$@"; do
    if [[ "$series" == memory ]]; then
        timeout 3600 php "$here/measure-payload-memory.php" --series=memory --report="$output/payload-memory.json" \
            ${HGP_EXTENSION:+"--extension=${HGP_EXTENSION}"} ${HGP_SIMDJSON:+"--simdjson=${HGP_SIMDJSON}"} || status=1
        continue
    fi
    flags=()
    keep=()
    if [[ "$series" == jit* ]]; then
        flags=(-d opcache.enable_cli=1 -d opcache.jit_buffer_size=64M -d opcache.jit=tracing)
    fi
    if [[ "$series" == unsettled* ]]; then
        keep=(--keep-memory)
    fi
    echo "=== series $series: workloads ($(date -u +%H:%M:%S), load $(cut -d' ' -f1-3 /proc/loadavg))"
    timeout 7200 php "${extensions[@]}" "${flags[@]}" "$here/compare-payload.php" --series="$series" \
        --report="$output/payload-$series.json" "${keep[@]}" "${options[@]}" || status=1
    if [[ "$series" == unsettled* ]]; then
        continue
    fi
    echo "=== series $series: database share ($(date -u +%H:%M:%S), load $(cut -d' ' -f1-3 /proc/loadavg))"
    timeout 3600 php "${extensions[@]}" "${flags[@]}" "$here/measure-db-share.php" --series="$series" \
        --report="$output/payload-db-$series.json" "${database_options[@]}" || status=1
done
echo "=== done ($(date -u +%H:%M:%S), load $(cut -d' ' -f1-3 /proc/loadavg)), status $status"
exit "$status"
