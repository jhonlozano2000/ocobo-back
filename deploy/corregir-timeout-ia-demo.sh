#!/bin/bash
# @author Jhon Javer Lozano Arce | 2026-12-07
# Corrección limitada al frontend y a la ruta síncrona del demo.
set -Eeuo pipefail
umask 077
[[ $EUID == 0 ]]
unit=ocobo-demo-web.service
domain=demo.ocobodocumental.com
live=$(systemctl show "$unit" -p WorkingDirectory --value)
[[ $live == /srv/ocobo-demo/web/releases/* && -d $live/.next/static/chunks ]]
override=/etc/systemd/system/$unit.d/50-release.conf
external=$(realpath -e /etc/nginx/sites-enabled/$domain)
internal=$(realpath -e /etc/nginx/sites-enabled/ocobo-demo-interno)
backup=$(mktemp -d /var/backups/ocobo-demo-timeout.XXXXXXXX)
printf 'Resguardo: %s\n' "$backup"
cp -p "$external" "$backup/externo"
cp -p "$internal" "$backup/interno"
cp -p "$override" "$backup/unidad"
candidate=$(mktemp -d /srv/ocobo-demo/web/releases/timeout-ia.XXXXXXXX)
rsync -a --exclude=/node_modules --exclude=/.next/cache "$live/" "$candidate/"
ln -s "$live/node_modules" "$candidate/node_modules"
python3 - "$candidate/.next" "$backup" <<'PY'
import hashlib, re, sys
from pathlib import Path
root, backup = map(Path, sys.argv[1:])
old = root/'static/chunks/3ap7d4i69b2i3.js'
assert old.is_file() and not old.is_symlink()
data = old.read_bytes()
call = b'.post("/api/ia-asistente/proyectar-borrador",e)'
handler = b'("Borrador oficial generado exitosamente.")}finally{'
assert data.count(call) == 1 and data.count(handler) == 1
data = data.replace(call, call[:-1]+b',{timeout:120000})')
data = data.replace(handler, handler.replace(b'}finally{', b'}catch{}finally{'))
new = old.with_name(old.stem+'-'+hashlib.sha256(data).hexdigest()[:12]+'.js')
# Conservar la ruta anterior para pestañas que aún referencian esa release.
old.write_bytes(data)
new.write_bytes(data)
refs = 0
for p in root.rglob('*'):
    if p in (old, new) or p.is_symlink() or p.suffix not in {'.js','.json','.html','.rsc','.txt','.meta'}: continue
    source = p.read_bytes()
    if old.name.encode() in source:
        p.write_bytes(source.replace(old.name.encode(), new.name.encode()))
        refs += 1
assert refs, 'Faltan referencias al chunk'
(backup/'chunk').write_text(new.name)

route = '/api/ia-asistente/proyectar-borrador'
ext = (backup/'externo').read_text()
needle = '    location / {\n        proxy_pass http://127.0.0.1:18085;'
assert ext.count(needle) == 1 and ('location = '+route) not in ext
block = f'''    location = {route} {{
        proxy_pass http://127.0.0.1:18084;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_read_timeout 110s;
        add_header Cache-Control "private, no-store" always;
    }}
'''
(backup/'externo.nuevo').write_text(ext.replace(needle,block+needle))
inner = (backup/'interno').read_text()
loc = re.search(r'(?ms)^    location / \{\n.*?^    \}',inner)
assert loc and 'fastcgi_pass unix:/run/php/ocobo-demo.sock;' in loc[0] and ('location = '+route) not in inner
extra = loc[0].replace('location / {','location = '+route+' {\n        fastcgi_read_timeout 100s;')
(backup/'interno.nuevo').write_text(inner[:loc.start()]+extra+'\n'+inner[loc.start():])
PY
chunk=$(cat "$backup/chunk")
node --check "$candidate/.next/static/chunks/$chunk"
chown -Rh ocobo-demo-web:ocobo-demo-web "$candidate"
restore() {
    local rc=$?
    trap - EXIT
    if (( rc )); then
        cp -p "$backup/externo" "$external"
        cp -p "$backup/interno" "$internal"
        cp -p "$backup/unidad" "$override"
        systemctl daemon-reload && systemctl restart "$unit"
        nginx -t && systemctl reload nginx
    fi
    exit "$rc"
}
trap restore EXIT
cat "$backup/externo.nuevo" > "$external"
cat "$backup/interno.nuevo" > "$internal"
nginx -t
printf '[Service]\nWorkingDirectory=%s\n' "$candidate" > "$override"
systemctl daemon-reload
systemctl restart "$unit"
curl -fsS --retry 15 --retry-connrefused --retry-delay 2 --max-time 5 http://127.0.0.1:18085/es/login -o /dev/null
systemctl reload nginx
curl -fsS "https://$domain/_next/static/chunks/$chunk" -o "$backup/publicado.js"
cmp "$candidate/.next/static/chunks/$chunk" "$backup/publicado.js"
code=$(curl -sS --max-time 8 -X POST -H 'Accept: application/json' -o /dev/null -w '%{http_code}' "https://$domain/api/ia-asistente/proyectar-borrador")
[[ $code == 401 || $code == 419 ]]
printf 'Frontend de IA verificado. Ruta protegida: HTTP %s. Resguardo: %s\n' "$code" "$backup"
