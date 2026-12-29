#!/bin/bash
# Serves any version of the game on a database you can break. Run from the HOST.
#
#   throwaway-copy.sh up <git ref>    clone the local database, serve that version
#   throwaway-copy.sh use <git ref>   same database, another version of the code
#   throwaway-copy.sh down            stop the server, drop the database
set -euo pipefail

WEB=${WEB_CONTAINER:-PHP-AOO4-Local}
DB=${DB_CONTAINER:-aoo-engine-mariadb-aoo4-1}
SOURCE_DB=${SOURCE_DB:-aoo4}
PORT=${PORT:-9100}
COPY_DB=aoo4_throwaway     # bootstrap.php refuses to run on any other database
CODE=/tmp/aoo-throwaway    # in the web container
HERE=$(cd "$(dirname "$0")" && pwd)

in_web() { docker exec -i "$WEB" nice -n 19 bash -euo pipefail -c "$1"; }

in_db() { docker exec -i "$DB" bash -euo pipefail -c 'export MYSQL_PWD=$MYSQL_ROOT_PASSWORD; '"$1"; }

stop_server() { in_web "pkill -f '[0].0.0.0:$PORT' || true"; }

clone_database() {
    # The journals are big and no rule reads them: structure only.
    in_db "
        mariadb -uroot -e 'DROP DATABASE IF EXISTS $COPY_DB; CREATE DATABASE $COPY_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        journals='players_logs players_logs_archives players_connections audit'
        ignored=''; for t in \$journals; do ignored=\"\$ignored --ignore-table=$SOURCE_DB.\$t\"; done
        dump='nice -n 19 mariadb-dump -uroot --single-transaction --quick --default-character-set=utf8mb4'
        \$dump \$ignored $SOURCE_DB | mariadb -uroot $COPY_DB
        \$dump --no-data $SOURCE_DB \$journals | mariadb -uroot $COPY_DB"
}

serve() {
    local sha
    sha=$(git -C "$HERE" rev-parse --verify "$1^{commit}")
    stop_server
    in_web "rm -rf $CODE && mkdir -p $CODE/code"
    git -C "$(git -C "$HERE" rev-parse --show-toplevel)" archive "$sha" | in_web "tar x -C $CODE/code"
    docker cp -q "$HERE/." "$WEB:$CODE/tools"
    in_web "
        cd $CODE/code
        # A copy, not a link: Composer finds the code from where vendor/ really is.
        cp -r /var/www/html/vendor . && cp -rL /var/www/html/datas . && rm -rf img && ln -s /var/www/html/img img
        sed -E \"s/('db(name)?'[[:space:]]*=>[[:space:]]*)(\\\"[^\\\"]*\\\"|'[^']*')/\1'$COPY_DB'/\" /var/www/html/config/db_constants.php > config/db_constants.php
        php $CODE/tools/bootstrap.php $CODE/code
        vendor/bin/doctrine-migrations migrate --no-interaction --allow-no-migration --no-all-or-nothing > $CODE/migrations.log 2>&1 \\
            || { tail -n 30 $CODE/migrations.log; echo 'A migration failed: $1 cannot be deployed on $SOURCE_DB'; exit 1; }"
    docker exec -d "$WEB" bash -c "cd $CODE/code && PHP_CLI_SERVER_WORKERS=2 exec nice -n 19 php -S 0.0.0.0:$PORT > $CODE/server.log 2>&1"
    echo "$1 ($(git -C "$HERE" log -1 --format='%h %s' "$sha")) on http://$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' "$WEB" | cut -d' ' -f1):$PORT"
}

case "${1:-} ${2:+ref}" in
    'up ref') clone_database; serve "$2" ;;
    'use ref') serve "$2" ;;
    'down ') stop_server; in_web "rm -rf $CODE"; in_db "mariadb -uroot -e 'DROP DATABASE IF EXISTS $COPY_DB'" ;;
    *) sed -n '2,7s/^# \?//p' "$0"; exit 1 ;;
esac
