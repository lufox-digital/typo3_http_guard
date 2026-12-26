#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
# GitHub refuses downloads of its archives for a while when there were many
# (HTTP 429). Composer repeats other failed downloads by itself, but gives up
# on this one. The workflows therefore install packages with this script.
set -euo pipefail
log=$(mktemp)
trap 'rm -f -- "$log"' EXIT
for pause in 60 180 none; do
    if composer "$@" 2>&1 | tee "$log"; then
        exit 0
    fi
    if [[ "$pause" == none ]] || ! grep -qE 'HTTP/[0-9.]+ 429' "$log"; then
        exit 1
    fi
    printf 'GitHub limits the downloads at the moment. Next attempt in %s seconds.\n' "$pause"
    sleep "$pause"
done
