#!/bin/bash
# @author Jhon Javer Lozano Arce | 2026-12-08
set -Eeuo pipefail
umask 077
[[ $EUID == 0 && $# == 0 ]] || { echo 'Ejecutar como root.'; exit 1; }
domain=demo.ocobodocumental.com
service=ocobo-demo-web.service
api=/srv/ocobo-demo/api
api_user=ocobo-demo-api
web_user=ocobo-demo-web
sites=/etc/nginx/sites-available
demo=$sites/$domain
landing=$sites/ocobodocumental.com
auth=/etc/nginx/ocobo-demo.htpasswd
override=/etc/systemd/system/$service.d/50-release.conf
live=$(systemctl show "$service" -p WorkingDirectory --value)
[[ $live == /srv/ocobo-demo/web/releases/* && -d $live/.next/static/chunks && -f $override && ! -e $auth ]]
read -rsp 'Nueva contraseña privada de entrada (usuario equipo-demo): ' gate_password
printf '\n'
read -rsp 'Nueva contraseña privada de admin@admin.com: ' admin_password
printf '\n'
[[ ${#gate_password} -ge 16 && ${#admin_password} -ge 16 && $gate_password != "$admin_password" ]] ||
    { echo 'Usa dos contraseñas distintas, de al menos 16 caracteres.'; exit 1; }

cd "$api"
readarray -t metadata < <(runuser -u "$api_user" -- php <<'PHP'
<?php
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim((string) config('app.url'), '/') !== 'https://demo.ocobodocumental.com') exit(1);
echo DB::connection()->getDatabaseName(), PHP_EOL, config('session.driver'), PHP_EOL, config('session.files'), PHP_EOL;
PHP
)
[[ ${#metadata[@]} == 3 && ${metadata[0]} =~ ^[a-zA-Z0-9_]*demo[a-zA-Z0-9_]*$ ]]
[[ ${metadata[1]} == file || ${metadata[1]} == database ]] || { echo 'Revisar el driver de sesión de la demo.'; exit 1; }
sessions=${metadata[2]}
if [[ ${metadata[1]} == file ]]; then
    [[ $(realpath -e "$sessions") == "$api/storage/framework/sessions" && ! -L $sessions ]]
fi
backup=$(mktemp -d /var/backups/ocobo-demo-privada.XXXXXXXX)
printf 'Resguardo: %s\n' "$backup"
cp -a "$demo" "$backup/demo.conf"
cp -a "$landing" "$backup/landing.conf"
cp -a "$override" "$backup/50-release.conf"
mysqldump --protocol=socket --single-transaction --no-tablespaces --set-gtid-purged=OFF --triggers "${metadata[0]}" |
    gzip > "$backup/database.sql.gz"
gzip -t "$backup/database.sql.gz"

printf '%s\n' "$gate_password" | openssl passwd -6 -stdin > "$backup/basic.hash"
printf 'equipo-demo:%s\n' "$(<"$backup/basic.hash")" > "$backup/users"
install -m 0640 -o root -g www-data "$backup/users" "$auth"
python3 - "$demo" "$landing" <<'PY'
from pathlib import Path
import sys
demo, landing = map(Path, sys.argv[1:])
text = demo.read_text()
needle = '    listen 443 ssl;\n    server_name demo.ocobodocumental.com;'
assert text.count(needle) == 1
text = text.replace(needle, needle + '\n    auth_basic "OCOBO Demo privada";\n    auth_basic_user_file /etc/nginx/ocobo-demo.htpasswd;')
needle = '        proxy_set_header Host $host;'
assert text.count(needle) == 1
demo.write_text(text.replace(needle, needle + '\n        proxy_set_header Authorization "";\n        proxy_hide_header Cache-Control;\n        add_header Cache-Control "private, no-store" always;'))
text = landing.read_text()
old = 'return 302 https://demo.ocobodocumental.com/es/login;'
assert text.count(old) == 1
landing.write_text(text.replace(old, 'return 302 "https://ocobodocumental.com/#solicitar-demo";'))
PY
if ! nginx -t || ! systemctl reload nginx; then
    cp -p "$backup/demo.conf" "$demo"
    cp -p "$backup/landing.conf" "$landing"
    nginx -t && systemctl reload nginx
    echo 'Configuraciones originales recuperadas.'
    exit 1
fi
[[ $(curl -sS -o /dev/null -w '%{http_code}' --max-time 10 "https://$domain/es/login") == 401 ]]
printf 'Acceso público cerrado (401).\n'

export OCOBO_PRIVATE_ADMIN="$admin_password"
unset admin_password
runuser -m -u "$api_user" -- php <<'PHP'
<?php
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim((string) config('app.url'), '/') !== 'https://demo.ocobodocumental.com'
    || ! str_contains(DB::connection()->getDatabaseName(), 'demo')) exit(1);
DB::transaction(function () {
    $admin = App\Models\User::where('email', 'admin@admin.com')->lockForUpdate()->firstOrFail();
    $admin->forceFill([
        'password' => Hash::make(getenv('OCOBO_PRIVATE_ADMIN')), 'remember_token' => null,
    ])->save();
    $accounts = App\Models\User::where('email','like','demo.%@example.invalid')->lockForUpdate()->get();
    foreach ($accounts as $account) {
        $account->forceFill(['password' => Hash::make(bin2hex(random_bytes(24))), 'remember_token' => null])->save();
    }
    if (config('session.driver') === 'database') DB::table(config('session.table'))->delete();
    if (Schema::hasTable('personal_access_tokens')) {
        DB::table('personal_access_tokens')->where('tokenable_type',$admin->getMorphClass())
            ->whereIn('tokenable_id',$accounts->pluck('id')->push($admin->id))->delete();
    }
    echo 'Administrador y '.$accounts->count().' cuentas de prueba rotadas.', PHP_EOL;
});
PHP
unset OCOBO_PRIVATE_ADMIN
if [[ ${metadata[1]} == file ]]; then
    # Los archivos de sesión anteriores quedan bajo custodia de root.
    group=$(stat -c '%G' "$sessions")
    mode=$(stat -c '%a' "$sessions")
    tar -czf "$backup/sesiones.tgz" -C "$(dirname "$sessions")" "$(basename "$sessions")"
    moved="$sessions.anterior.$(basename "$backup")"
    mv -T "$sessions" "$moved"
    install -d -m "$mode" -o "$api_user" -g "$group" "$sessions"
    mv -T "$moved" "$backup/sesiones-anteriores"
fi
printf 'Sesiones de la demo renovadas.\n'

candidate=$(mktemp -d /srv/ocobo-demo/web/releases/privada-20261208.XXXXXXXX)
rsync -a --exclude=/node_modules --exclude=/.next/cache --exclude=/.git "$live/" "$candidate/"
ln -s "$live/node_modules" "$candidate/node_modules"
python3 - "$candidate/.next" "$backup/chunk.txt" <<'PY'
import hashlib,re,sys
from pathlib import Path
root=Path(sys.argv[1])
chunks=root/'static/chunks'
assert not any(p.is_symlink() for p in (root,chunks.parent,chunks))
pattern=re.compile(rb'\(0,[\w$]+\.jsx\)\([\w$.]+,\{icon:!1,className:"bg-\[var\(--mui-palette-primary-lightOpacity\)\]",children:\(0,[\w$]+\.jsxs\)\([\w$.]+,\{variant:"body2",color:"primary\.main",children:\["Email: ".*?" / Pass:",.*?\]\}\)\}\),')
matches=[]
for path in chunks.glob('*.js'):
    if path.is_symlink():
        continue
    data=path.read_bytes()
    updated,n=pattern.subn(b'',data)
    if n:
        matches.append((path,data,updated,n))
assert len(matches)==1 and matches[0][3]==1, 'El aviso de acceso no es único.'
old,_,data,_=matches[0]
data=data.replace(b'defaultValues:{email:"admin@admin.com",password:""}',b'defaultValues:{email:"",password:""}')
new=old.with_name(old.stem+'-private-'+hashlib.sha256(data).hexdigest()[:12]+'.js')
new.write_bytes(data)
old.unlink()
refs=0
for path in root.rglob('*'):
    if path.is_symlink() or path.suffix not in {'.js','.json','.rsc','.html','.meta','.txt'}:
        continue
    content=path.read_bytes()
    updated=content.replace(old.name.encode(),new.name.encode())
    if updated!=content:
        path.write_bytes(updated)
        refs+=1
assert refs
Path(sys.argv[2]).write_text(new.name)
PY
node --check "$candidate/.next/static/chunks/$(<"$backup/chunk.txt")"
chown -Rh "$web_user:$web_user" "$candidate"
printf '[Service]\nWorkingDirectory=%s\n' "$candidate" > "$backup/50-release.next"
install -m 0644 "$backup/50-release.next" "$override"
systemctl daemon-reload
if ! systemctl restart "$service" ||
   ! (printf 'header = "Authorization: Basic %s"\n' "$(printf '%s' "equipo-demo:$gate_password" | base64 -w0)" |
       curl --config - -fsS --retry 8 --retry-connrefused --retry-delay 2 --max-time 10 \
           "https://$domain/es/login" -o "$backup/login.html") ||
   ! grep -Fq "$(<"$backup/chunk.txt")" "$backup/login.html"; then
    install -m 0644 "$backup/50-release.conf" "$override"
    systemctl daemon-reload
    systemctl restart "$service"
    echo 'Frontend anterior recuperado. La demo sigue protegida.'
    exit 1
fi
unset gate_password
printf 'Demo privada activa. Resguardo: %s\n' "$backup"
