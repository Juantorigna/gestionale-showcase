#!/usr/bin/env bash
# ============================================================
#  lib.sh — Shared helpers for dev/setup.sh and dev/run.sh
#  Sourced, not executed: `source dev/lib.sh`
# ============================================================

# Run SQL as the database administrator. On a Linux machine the `root` OS user
# is allowed in through the local socket without a password. Used only for
# creating the dev database and user.
admin_sql() {
    mariadb -N -e "$1"
}

# Start the MariaDB server if it is not already answering.
ensure_db_server() {
    if ! command -v mariadb >/dev/null 2>&1; then
        echo "MariaDB is not installed. On Debian/Ubuntu: apt-get install -y mariadb-server" >&2
        return 1
    fi
    if mariadb -e "SELECT 1" >/dev/null 2>&1; then
        return 0
    fi
    echo "Starting MariaDB ..."
    mkdir -p /run/mysqld
    chown mysql:mysql /run/mysqld 2>/dev/null || true
    # Containers often have no init system, so start the server directly.
    # mariadbd-safe restarts it if it crashes; output goes to a log file.
    (nohup mariadbd-safe --user=mysql >/tmp/gestionale_dev_mariadb.log 2>&1 &)
    for _ in $(seq 1 30); do
        if mariadb -e "SELECT 1" >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    echo "MariaDB did not start. See /tmp/gestionale_dev_mariadb.log" >&2
    return 1
}
