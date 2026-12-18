#!/bin/sh
# Container entrypoint: get the web server answering first, then run the slow
# deploy tasks in the background so a failing or slow task can never keep the
# site down (Render gives a waking service only a short time to answer).

cd /var/www || exit 1

log() {
    echo "[start] $*"
}

fix_permissions() {
    chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
}

# Fast steps the app needs before serving. A failure is logged, not fatal.
php artisan package:discover --ansi --no-interaction || log "package:discover failed"
php artisan storage:link --force --no-interaction || log "storage:link failed"
php artisan optimize:clear --no-interaction || log "optimize:clear failed"
php artisan optimize --no-interaction || log "optimize failed"
fix_permissions

# Slow deploy tasks, in order. Each runs only if the one before it succeeded,
# so migrations never run without the backup taken just before them.
run_deploy_tasks() {
    if [ "${RUN_DEPLOY_TASKS:-true}" != "true" ]; then
        log "RUN_DEPLOY_TASKS is not true; skipping deploy tasks"
        return 0
    fi

    log "deploy tasks: starting"
    if php artisan backup:before-deploy --no-interaction \
        && php artisan migrate --force --no-interaction \
        && php artisan db:seed --class=MainDataSeeder --force --no-interaction \
        && php artisan sales:backfill-legacy-receipts --all-tenants --apply --no-interaction; then
        log "deploy tasks: finished"
    else
        log "deploy tasks: FAILED (site keeps running; see the output above)"
    fi

    php artisan optimize --no-interaction || log "optimize after deploy tasks failed"
    fix_permissions
}

php-fpm -D || { log "php-fpm failed to start"; exit 1; }

run_deploy_tasks &

exec nginx -g 'daemon off;'
