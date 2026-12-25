# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
-include .Build/vendor/netresearch/typo3-ci-workflows/Makefile.include

.PHONY: style fix-style static architecture fuzz mutation performance native package

# The shared recipe searches the files in this variable. For more than one file
# grep would print the file names instead of the target names; -h prevents that.
help: MAKEFILE_LIST := -h $(MAKEFILE_LIST)

quality: architecture

style: ## Check code style (same as cgl)
	composer ci:test:php:cgl

fix-style: ## Fix code style (same as cgl-fix)
	composer ci:fix:php:cgl

static: ## Run PHPStan static analysis (same as phpstan)
	composer ci:test:php:phpstan

architecture: ## Check the architecture rules
	composer ci:test:php:architecture

fuzz: ## Run the deterministic input and property checks
	composer ci:test:php:fuzz

mutation: ## Measure the mutation score of the unit tests
	composer ci:test:php:mutation

performance: ## Measure the policy evaluation
	composer ci:test:php:performance

native: ## Run the native transport tests (same as test-functional)
	composer ci:test:php:functional

package: ## Build the extension archive .Build/lf_http_guard.zip
	python3 Build/Scripts/build-extension.py --output .Build/lf_http_guard.zip
