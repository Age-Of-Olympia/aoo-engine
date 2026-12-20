#!/bin/bash
#
# CI-only: write the CI database config and seed the throwaway MariaDB service
# for the Cypress tutorial E2E job (cypress_tutorial_job in .gitlab-ci.yml).
#
# Expects DB_HOST / DB_USER / DB_PASS in the environment (set by the job).
# Not used outside CI — local/devcontainer seeding goes through
# scripts/testing/reset_test_database.sh.
set -e

# 1. CI database config, pointing at the mariadb service alias.
cat > config/db_constants.php <<'PHPEOF'
<?php
define('DEV_MODE', true);
define('DB_CONSTANTS', array(
    'host'     => 'mariadb',
    'user'     => 'root',
    'psw'      => 'passwordRoot',
    'db'       => 'aoo4',
    'password' => 'passwordRoot',
    'dbname'   => 'aoo4',
    'driver'   => 'mysqli',
    'charset'  => 'utf8mb4',
));
PHPEOF

# 2. Wait for the mariadb service to accept connections (cold start).
until mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" -e "SELECT 1" >/dev/null 2>&1; do
    echo "waiting for mariadb..."
    sleep 2
done

# 3. Base schema + reference data.
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" aoo4 < db/init_noupdates.sql

# 4. init_noupdates.sql already contains the pre-snapshot schema (race_actions,
#    etc.) but not the migration-tracking row for it; record it so migrate does
#    not try to recreate existing tables. Add one INSERT IGNORE per migration
#    whose effect is already baked into init_noupdates.sql.
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" aoo4 -e "
  INSERT IGNORE INTO doctrine_migration_versions (version, executed_at, execution_time)
  VALUES ('App\\\\Migrations\\\\Version20250427223731', NOW(), 0);
"

# 5. Apply the tutorial_* migrations the Cypress spec depends on.
#    --no-all-or-nothing is mandatory (MariaDB auto-commits DDL).
vendor/bin/doctrine-migrations migrate --no-interaction --allow-no-migration --no-all-or-nothing

# 6. Cypress only (ENABLE_TUTORIAL_V2=1): the tutorial module on for everyone.
#    Cypress registers fresh players, so the module's testers list cannot
#    name them.
if [ "${ENABLE_TUTORIAL_V2:-}" = "1" ]; then
    mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" aoo4 -e "
      INSERT INTO modules (name, enabled, players) VALUES ('tutorial', 1, '[]')
      ON DUPLICATE KEY UPDATE enabled = 1;
    "
fi

# 7. Cypress only (ENABLE_BOARD_V2=1): the new board on for everyone
#    (cypress/e2e/new-board.cy.js).
if [ "${ENABLE_BOARD_V2:-}" = "1" ]; then
    mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" aoo4 -e "
      INSERT INTO modules (name, enabled, players) VALUES ('board_v2', 1, '[]')
      ON DUPLICATE KEY UPDATE enabled = 1;
    "
fi
