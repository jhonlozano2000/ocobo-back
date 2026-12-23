#!/bin/bash
# @author Jhon Javer Lozano Arce | 2026-12-08
set -Eeuo pipefail
umask 077
[[ $EUID == 0 && $# == 1 ]] || { echo 'Uso como root: publicar-logo-demo.sh <paquete>'; exit 1; }
bundle=$(realpath -e "$1")
(cd "$bundle"; sha256sum -c --strict SHA256SUMS)
service=ocobo-demo-web.service
releases=/srv/ocobo-demo/web/releases
override=/etc/systemd/system/$service.d/50-release.conf
live=$(systemctl show "$service" -p WorkingDirectory --value)
[[ $live == "$releases/"* && -d $live/node_modules && -d $live/.next/static/chunks && -f $override ]]
backup=$(mktemp -d /var/backups/ocobo-demo-logo.XXXXXXXX)
cp -a "$override" "$backup/50-release.conf"
candidate=$(mktemp -d "$releases/logo-20261208.XXXXXXXX")
rsync -a --exclude=/node_modules --exclude=/.next/cache --exclude=/.git "$live/" "$candidate/"
ln -s "$live/node_modules" "$candidate/node_modules"
install -d -m 0755 "$candidate/public/images"
image_hash=$(sha256sum "$bundle/ocobo-logo.jpg")
image=ocobo-logo-${image_hash:0:12}.jpg
install -m 0644 "$bundle/ocobo-logo.jpg" "$candidate/public/images/$image"

python3 - "$candidate/.next" "$image" "$backup/chunks.txt" <<'PY'
import hashlib
from pathlib import Path
import re
import sys

root = Path(sys.argv[1])
chunks = root / 'static/chunks'
if any(path.is_symlink() for path in (root, chunks.parent, chunks)):
    raise SystemExit('La carpeta de chunks de la copia debe ser un directorio normal.')
logo = re.compile(
    rb'\(0,([\w$]+)\.jsxs\)\("svg",\{width:"1\.4583em",height:"1em",viewBox:"0 0 35 24",'
    rb'fill:"none",xmlns:"http://www\.w3\.org/2000/svg",\.\.\.([\w$]+),'
    rb'children:\[(?=[^\]]*M0\.00188479 0V7\.47707)[^\]]*\]\}\)'
)
url = ('/images/' + sys.argv[2]).encode('ascii')

def replace_logo(match):
    return (b'(0,' + match[1] + b'.jsx)("img",{...' + match[2]
            + b',src:"' + url + b'",alt:"",width:32,height:32,className:"shrink-0 rounded-md"})')

renamed = {}
for old in chunks.glob('*.js'):
    if old.is_symlink():
        continue
    result, count = logo.subn(replace_logo, old.read_bytes())
    if not count:
        continue
    new = old.with_name(old.stem + '-logo-' + hashlib.sha256(result).hexdigest()[:12] + '.js')
    new.write_bytes(result)
    old.unlink()
    renamed[old.name.encode()] = new.name.encode()
if not renamed:
    raise SystemExit('No se encontró el logo de Vuexy en la release.')

refs = 0
for path in root.rglob('*'):
    if path.is_symlink() or path.suffix not in {'.js', '.json', '.rsc', '.html', '.meta', '.txt'}:
        continue
    data = path.read_bytes()
    revised = logo.sub(replace_logo, data) if path.suffix == '.js' else data
    for old, new in renamed.items():
        revised = revised.replace(old, new)
    if revised != data:
        path.write_bytes(revised)
        refs += 1
if not refs:
    raise SystemExit('No se encontró ninguna referencia a los chunks actualizados.')
Path(sys.argv[3]).write_bytes(b'\n'.join(renamed.values()) + b'\n')
PY
while IFS= read -r chunk; do node --check "$candidate/.next/static/chunks/$chunk"; done < "$backup/chunks.txt"
chown -Rh ocobo-demo-web:ocobo-demo-web "$candidate"

smoke=ocobo-demo-logo-smoke-${candidate##*.}
trap 'systemctl stop "$smoke" >/dev/null 2>&1 || true' EXIT
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
systemd-run --quiet --collect --unit="$smoke" --uid=ocobo-demo-web --working-directory="$candidate" \
    /usr/bin/node node_modules/next/dist/bin/next start -H 127.0.0.1 -p "$port"
origin=http://127.0.0.1:$port
curl -fsS --retry 10 --retry-connrefused --retry-delay 2 --max-time 10 \
    -H 'Host: demo.ocobodocumental.com' "$origin/es/login" -o "$backup/login.html"
verified=no
while IFS= read -r chunk; do
    if grep -Fq "$chunk" "$backup/login.html"; then
        curl -fsS --max-time 10 "$origin/_next/static/chunks/$chunk" -o "$backup/login.js"
        grep -Fq "/images/$image" "$backup/login.js"
        verified=yes
        break
    fi
done < "$backup/chunks.txt"
[[ $verified == yes ]]
curl -fsS --max-time 10 "$origin/images/$image" -o "$backup/smoke.jpg"
cmp "$backup/smoke.jpg" "$bundle/ocobo-logo.jpg"
systemctl stop "$smoke"
trap - EXIT
printf 'Logo verificado en el login local.\n'

printf '[Service]\nWorkingDirectory=%s\n' "$candidate" > "$backup/50-release.next"
install -m 0644 "$backup/50-release.next" "$override"
systemctl daemon-reload
if ! systemctl restart "$service" ||
   ! curl -fsS --retry 10 --retry-connrefused --retry-delay 2 --max-time 10 \
        "https://demo.ocobodocumental.com/images/$image" -o "$backup/public.jpg" ||
   ! cmp "$backup/public.jpg" "$bundle/ocobo-logo.jpg"; then
    install -m 0644 "$backup/50-release.conf" "$override"
    systemctl daemon-reload
    systemctl restart "$service"
    echo 'Se recuperó la release anterior de la demo.'
    exit 1
fi
printf 'Logo publicado en %s. Resguardo: %s\n' "$candidate" "$backup"
