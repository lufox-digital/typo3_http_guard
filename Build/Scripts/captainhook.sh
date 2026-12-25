#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
# The hooks that CaptainHook writes end with success when their executable is
# missing. Build/captainhook.json therefore names this file, which every checkout
# has, and a checkout without the development dependencies refuses the commit.
set -euo pipefail
captain=.Build/vendor/bin/captainhook
if [[ ! -x "$captain" ]]; then
    printf '%s is missing, so that no local check can run.\n' "$captain" >&2
    printf 'Run "composer install" in %s, then repeat the Git command.\n' "$PWD" >&2
    exit 1
fi
exec "$captain" "$@"
