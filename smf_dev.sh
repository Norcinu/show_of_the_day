#!/bin/bash

DB_SERVICE="mariadb"
PHP_SERVICE="php-fpm"
WEB_SERVICE="nginx"

SERVICES=("$DB_SERVICE" "$PHP_SERVICE" "$WEB_SERVICE")
ACTION="${1:-start}"

start_stack() {
    echo "Starting local SMF development stack..."
    for service in "${SERVICES[@]}"; do
        if systemctl is-active --quiet "$service"; then
            echo "  [SKIP] $service is already running"
        else
            sudo systemctl start "$service"
            if systemctl is-active --quiet "$service"; then
                echo "  [OK] $service started"
            else
                echo "  [FAIL] $service failed to start"
            fi
        fi
    done
}

stop_stack() {
    echo "Shutting down local SMF development stack..."
    # Reverse order: web -> php -> db
    for (( i=${#SERVICES[@]}-1; i>=0; i-- )); do
        service="${SERVICES[$i]}"
        if ! systemctl is-active --quiet "$service"; then
            echo "  [SKIP] $service is already stopped"
        else
            sudo systemctl stop "$service"
            if ! systemctl is-active --quiet "$service"; then
                echo "  [OK] $service stopped"
            else
                echo "  [FAIL] $service failed to stop"
            fi
        fi
    done
}

case "$ACTION" in
    start)
        start_stack
        ;;
    stop)
        stop_stack
        ;;
    *)
        echo "Usage: $0 [start|stop]"
        exit 1
        ;;
esac
