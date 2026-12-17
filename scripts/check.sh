#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
python3 scripts/deploy_security_test.py
python3 scripts/opsvault_setup_test.py
python3 central/build.py
for file in central/*.php central/dist/action.php; do php -l "$file"; done
node central/sheets_test.cjs
# Run all integration tests against the artifact that will actually be deployed.
suite=$(mktemp -d)
trap 'rm -rf -- "$suite"' EXIT
cp central/dist/action.php "$suite/action.php"
cp central/*test*.php central/*test*.py "$suite/"
php "$suite/tests.php"
php "$suite/mapping_test.php"
php "$suite/postback_test.php"
php "$suite/partner_test.php"
php "$suite/aff1_test.php"
php "$suite/partner_privacy_test.php"
php "$suite/poll_test.php"
php "$suite/ui_test.php"
php "$suite/google_test.php"
php "$suite/tiktok_test.php"
php "$suite/overview_test.php"
php "$suite/queue_monitor_test.php"
php "$suite/opsvault_test.php"
python3 "$suite/http_test.py"
python3 "$suite/accounts_http_test.py"
python3 "$suite/manual_import_test.py"
python3 "$suite/opsvault_http_test.py"
