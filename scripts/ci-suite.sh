#!/bin/bash
# Installs the locked dependencies of a checkout, builds its assets and runs its whole test suite.
# Usage: scripts/ci-suite.sh DIR REPORT
# Failing tests do not fail this script, compare-junit.php judges them; a suite that stops without a report does.
set -euo pipefail

cd "$1"
report=$2
rm -f "$report"
[ -f .env ] || cp .env.testing .env
composer install --no-interaction --prefer-dist
npm ci
npm run build
php -d memory_limit=-1 vendor/bin/pest --parallel --colors=never --log-junit "$report" || echo "pest exited with $?"
if [ ! -s "$report" ]; then
	echo "The suite wrote no report" >&2
	exit 1
fi
