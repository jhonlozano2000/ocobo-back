#!/bin/bash
# @author Jhon Javer Lozano Arce | 2026-12-08
set -Eeuo pipefail
umask 077
[[ $EUID == 0 && $# == 1 ]] || { echo 'Uso como root: publicar-demo.sh <paquete>'; exit 1; }
bundle=$(realpath -e "$1")
api=/srv/ocobo-demo/api
web=/srv/ocobo-demo/web/releases
service=ocobo-demo-web.service
override=/etc/systemd/system/$service.d/50-release.conf
live=$(systemctl show "$service" -p WorkingDirectory --value)
api_user=ocobo-demo-api
web_user=ocobo-demo-web
[[ $live == "$web/"* && -d $live/.next/static/chunks && -d $live/node_modules && -f $override && -f $api/vendor/autoload.php ]] ||
    { echo 'Falta la release compilada o la configuración de la demo.'; exit 1; }
(cd "$bundle"; sha256sum --strict -c SHA256SUMS)

read -rsp 'Contraseña pública nueva de la demo: ' password
printf '\n'
[[ ${#password} -ge 8 ]]
export OCOBO_DEMO_PASSWORD="$password" NEXT_PUBLIC_OCOBO_DEMO_PASSWORD="$password"
unset password
smoke=
cleanup() {
    if [[ -n $smoke ]]; then systemctl stop "$smoke" >/dev/null 2>&1 || true; fi
    unset OCOBO_DEMO_PASSWORD NEXT_PUBLIC_OCOBO_DEMO_PASSWORD
}
trap cleanup EXIT

cd "$api"
readarray -t meta < <(runuser -u "$api_user" -- php <<'PHP'
<?php
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim((string) config('app.url'), '/') !== 'https://demo.ocobodocumental.com'
    || config('filesystems.default') !== 'local') {
    exit(1);
}
echo DB::connection()->getDatabaseName(), PHP_EOL, config('filesystems.disks.local.root'), PHP_EOL;
PHP
)
[[ ${#meta[@]} == 2 && ${meta[0]} =~ ^[a-zA-Z0-9_]*demo[a-zA-Z0-9_]*$ && ${meta[1]} == "$api/"* ]]
database=${meta[0]}
storage=${meta[1]}
[[ -d $storage ]]
backup=$(mktemp -d /var/backups/ocobo-demo-publicacion.XXXXXXXX)
printf 'Resguardo: %s\n' "$backup"
cp -a "$override" "$backup/50-release.conf"
template="$storage/plantillas/Ocobo - Plantilla TRD.xlsx"
if [[ -f $template ]]; then cp -a "$template" "$backup/TRD-anterior.xlsx"; fi
install -d -m 0750 -o "$api_user" -g "$api_user" "$storage/plantillas"
install -m 0640 -o "$api_user" -g "$api_user" "$bundle/Ocobo - Plantilla TRD.xlsx" "$template"
cmp "$template" "$bundle/Ocobo - Plantilla TRD.xlsx"
printf 'Plantilla TRD instalada y verificada.\n'

candidate=$(mktemp -d "$web/publicacion-20261208.XXXXXXXX")
rsync -a --exclude=/node_modules --exclude=/.next/cache --exclude=/.git "$live/" "$candidate/"
ln -s "$live/node_modules" "$candidate/node_modules"
python3 - "$candidate/.next" "$backup/chunk.txt" <<'PY'
import hashlib
import json
import os
from pathlib import Path
import re
import sys
root = Path(sys.argv[1])
if any(p.is_symlink() for p in (root, root / 'static', root / 'static/chunks')):
    raise SystemExit('La ruta de chunks de la copia debe ser un directorio normal.')
# Identificar la credencial por su contexto, no por otros literales iguales.
pattern = re.compile(rb'(admin@admin\.com"\}\)," / Pass:",\s*" ",\(0,[\w$.]+\)\("span",\{className:"font-medium",children:)("12345678")')
matches = []
for path in (root / 'static/chunks').glob('*.js'):
    content = path.read_bytes()
    if pattern.search(content):
        matches.append((path, content))
if len(matches) != 1:
    raise SystemExit('No se encontró un único chunk con el aviso de credenciales.')
old, content = matches[0]
password = json.dumps(os.environ['OCOBO_DEMO_PASSWORD'], ensure_ascii=True).encode()
content, count = pattern.subn(lambda match: match[1] + password, content)
if count != 1:
    raise SystemExit('El aviso de credenciales no es único.')
new = old.with_name(old.stem + '-demo-' + hashlib.sha256(content).hexdigest()[:12] + '.js')
new.write_bytes(content)
references = 0
for path in root.rglob('*'):
    if path == old or path == new or path.is_symlink() or path.suffix not in {'.js', '.json', '.rsc', '.html', '.meta', '.txt'}:
        continue
    data = path.read_bytes()
    if old.name.encode() in data:
        path.write_bytes(data.replace(old.name.encode(), new.name.encode()))
        references += 1
if not references:
    raise SystemExit('Falta una referencia al chunk en la release.')
old.unlink()
Path(sys.argv[2]).write_text(new.name)
PY
chown -R -h "$web_user:$web_user" "$candidate"

smoke=ocobo-demo-smoke-${candidate##*.}
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
systemd-run --quiet --collect --unit="$smoke" --uid="$web_user" --working-directory="$candidate" \
    /usr/bin/node node_modules/next/dist/bin/next start -H 127.0.0.1 -p "$port"
curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 2 --max-time 10 \
    -H 'Host: demo.ocobodocumental.com' "http://127.0.0.1:$port/es/login" -o "$backup/smoke.html"
chunk=$(<"$backup/chunk.txt")
grep -Fq "$chunk" "$backup/smoke.html"
curl --fail --silent --show-error --max-time 10 "http://127.0.0.1:$port/_next/static/chunks/$chunk" -o "$backup/smoke.js"
python3 - "$backup/smoke.js" <<'PY'
import json
import os
from pathlib import Path
import sys
assert json.dumps(os.environ['OCOBO_DEMO_PASSWORD'], ensure_ascii=True) in Path(sys.argv[1]).read_text()
PY
systemctl stop "$smoke"
smoke=
printf 'Login compilado verificado en puerto local.\n'

# Copia reciente del esquema exacto antes de la primera escritura.
mysqldump --protocol=socket --single-transaction --no-tablespaces --set-gtid-purged=OFF --triggers "$database" |
    gzip > "$backup/database.sql.gz"
gzip -t "$backup/database.sql.gz"
sha256sum "$backup/database.sql.gz" > "$backup/SHA256SUMS"
sha256sum -c "$backup/SHA256SUMS"
# Cargar la clase directamente evita cambiar el autoloader de la release.
install -d -m 0750 -o root -g "$api_user" "$api/database/seeders/Demo"
install -m 0640 -o root -g "$api_user" "$bundle/PublicacionDemoSeeder.php" "$api/database/seeders/Demo/PublicacionDemoSeeder.php"
runuser -u "$api_user" -- env OCOBO_DEMO_PASSWORD="$OCOBO_DEMO_PASSWORD" php <<'PHP'
<?php
require 'vendor/autoload.php';
require 'database/seeders/Demo/PublicacionDemoSeeder.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['mail.default' => 'array', 'broadcasting.default' => 'null']);
$app->make(Database\Seeders\Demo\PublicacionDemoSeeder::class)->run();
echo "Seeder aplicado.\n";
foreach (['R' => 'ventanilla_radica_reci', 'E' => 'ventanilla_radica_enviados', 'I' => 'ventanilla_radica_internos'] as $tipo => $tabla) {
    echo "$tipo: ".DB::table($tabla)->where('num_radicado', 'like', "OCOBO-DEMO-$tipo-%")->count().PHP_EOL;
}
echo 'PQRS vinculadas: '.DB::table('ventanilla_pqrs as p')->join('ventanilla_radica_reci as r', 'r.id', '=', 'p.ventanilla_radica_reci_id')->where('r.num_radicado', 'like', 'OCOBO-DEMO-R-%')->count().PHP_EOL;
echo 'Usuarios de ensayo: '.DB::table('users')->where('email', 'like', 'demo.%@example.invalid')->count().PHP_EOL;
PHP

printf '[Service]\nWorkingDirectory=%s\n' "$candidate" > "$backup/50-release.next"
install -m 0644 "$backup/50-release.next" "$override"
systemctl daemon-reload
if ! systemctl restart "$service" ||
   ! curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 2 --max-time 10 -o /dev/null \
       -H 'Host: demo.ocobodocumental.com' 'http://127.0.0.1:18085/es/login'; then
    install -m 0644 "$backup/50-release.conf" "$override"
    systemctl daemon-reload
    systemctl restart "$service"
    echo 'Se recuperó el frontend anterior. El seeder ya se había aplicado.'
    exit 1
fi
printf 'Demo publicada en %s. Resguardo: %s\n' "$candidate" "$backup"
