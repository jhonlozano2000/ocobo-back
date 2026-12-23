#!/bin/bash
# @author Jhon Javer Lozano Arce | 2026-12-07
set -Eeuo pipefail
umask 077
[[ $EUID == 0 && $# == 0 ]]
domain=demo.ocobodocumental.com
site=/etc/nginx/sites-available/$domain
app=/srv/ocobo-demo/api
backup=$(mktemp -d /var/backups/ocobo-demo-login-publico.XXXXXXXX)
cp -p "$site" "$backup/nginx.conf"
printf 'Resguardo: %s\n' "$backup"
cd "$app"

# Verificar los controles de acceso reales de la release antes de publicar el login.
audit=$(runuser -u ocobo-demo-api -- php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://demo.ocobodocumental.com') exit(1);
$router = $app['router'];
$allowed = ['api/login', 'api/register', 'api/2fa/verify', 'api/forgot-password', 'api/reset-password'];
$unexpected = [];
foreach ($router->getRoutes() as $route) {
    $uri = $route->uri();
    if (!str_starts_with($uri, 'api/')) continue;
    if (in_array($uri, $allowed, true) || str_starts_with($uri, 'api/publico/')) continue;
    $protected = false;
    foreach ($router->gatherRouteMiddleware($route) as $middleware) {
        if (is_string($middleware) && preg_match('/(?:Authenticate|Authorize)(?::|$)/', $middleware)) $protected = true;
    }
    if (!$protected) $unexpected[] = $uri;
}
if ($unexpected) {
    fwrite(STDERR, "Rutas de API pendientes de revisión:\n".implode("\n", array_unique($unexpected)).PHP_EOL);
    exit(1);
}
echo "OCOBO_API_VERIFICADA", PHP_EOL;
PHP
)
[[ $audit == OCOBO_API_VERIFICADA ]] || { printf '%s\n' "$audit" >&2; exit 1; }
echo "Controles de la API verificados."

live=$(systemctl show ocobo-demo-web -p WorkingDirectory --value)
[[ $live == /srv/ocobo-demo/web/releases/privada-* ]]
if LC_ALL=C grep -rlF ' / Pass:' "$live/.next/static/chunks" > "$backup/aviso-activo.txt"; then
    echo 'La release aún muestra un aviso de credenciales.' >&2
    exit 1
else
    [[ $? == 1 ]]
fi
python3 - "$site" "$backup/candidate.conf" <<'PY'
from pathlib import Path
import sys
site, candidate = map(Path, sys.argv[1:])
text = site.read_text()
for line in ('    auth_basic "OCOBO Demo privada";\n',
             '    auth_basic_user_file /etc/nginx/ocobo-demo.htpasswd;\n',
             '        proxy_set_header Authorization "";\n'):
    assert text.count(line) == 1, line
    text = text.replace(line, '')
needle = "    location / {\n        proxy_pass http://127.0.0.1:18085;"
assert text.count(needle) == 1
rules = """    # @author Jhon Javer Lozano Arce | 2026-12-07
    location ~ ^/api/register(?:/|$) { return 404; }
    location ~ ^/api/publico(?:/|$) { return 404; }
    location ~ ^/storage(?:/|$) { return 404; }
    location ~ ^/[a-z][a-z]/register/?$ { return 302 "https://ocobodocumental.com/#solicitar-demo"; }
"""
candidate.write_text(text.replace(needle, rules + needle))
PY
rollback() {
    local status=$?
    if (( status == 0 )); then return; fi
    trap - EXIT
    cp -p "$backup/nginx.conf" "$site"
    nginx -t && systemctl reload nginx
    echo 'Se recuperó la configuración anterior.' >&2
    exit "$status"
}
trap rollback EXIT
cat "$backup/candidate.conf" > "$site"
nginx -t
systemctl reload nginx
base=https://$domain
for (( i=0; i<12; i++ )); do
    if [[ $(curl -sS --max-time 8 -o "$backup/login.html" -w '%{http_code}' "$base/es/login") == 200 ]]; then break; fi
    sleep 1
done
[[ $(curl -sS --max-time 8 -o /dev/null -w '%{http_code}' "$base/es/login") == 200 ]]
[[ $(curl -sS --max-time 8 -H 'Accept: application/json' -o /dev/null -w '%{http_code}' "$base/api/getme") == 401 ]]
[[ $(curl -sS --max-time 8 -H 'Accept: application/json' -o /dev/null -w '%{http_code}' "$base/api/archivo/expedientes") == 401 ]]
[[ $(curl -sS --max-time 8 -X POST -o /dev/null -w '%{http_code}' "$base/api/register") == 404 ]]
[[ $(curl -sS --max-time 8 -o /dev/null -w '%{http_code}' "$base/api/publico/eliminaciones") == 404 ]]
[[ $(curl -sS --max-time 8 -o /dev/null -w '%{redirect_url}' "$base/es/dashboard") == "$base/es/login"* ]]
printf 'Login público verificado. API privada y registro público bloqueado. Resguardo: %s\n' "$backup"
