# Producción: servidor, MySQL y despliegue automático

Guía para poner TuneSA en **https://group-cyp.com** (VPS Ubuntu con Nginx y MySQL), y para que cada `git push`
a `master` se publique solo. Al final: la app móvil apuntando a ese dominio.

Lo que tienes que reemplazar en los comandos:

| Marcador | Qué es | Ejemplo |
|---|---|---|
| `IP_DEL_SERVIDOR` | IP pública del VPS | `203.0.113.10` |
| `CLAVE_MYSQL` | Contraseña del usuario MySQL `tunesa` | (larga y única) |

**Servidor actual (verificado el 27/10/2026):**

| Dato | Valor |
|---|---|
| Carpeta del proyecto | `/var/www/group-cyp.com/app` (clon de git) |
| Usuario dueño (el que despliega) | `cyp`. Root no puede usar git ahí (*dubious ownership*): siempre `sudo -u cyp -H …` |
| PHP | 8.2 (CLI y FPM), pool propio `/etc/php/8.2/fpm/pool.d/group-cyp.conf` → `/run/php/group-cyp.sock` |
| Respaldos del deploy | `/var/www/group-cyp.com/backups/deploy` (home de `cyp`) |
| Otros sitios en el mismo servidor | ChatPro (crontabs de root y www-data): no se tocan |

Hasta esa fecha el crontab de `cyp` estaba **vacío**: no corría el scheduler ni el despliegue automático;
los pushes no llegaban a producción. Ver pasos 9 y 10.

Todo lo de los pasos 1 a 9 se hace **una sola vez**. Después, cada push a `master` que pase las pruebas se despliega solo (paso 10).

---

## 0. Resumen de cómo queda

```
GitHub (master) ◀──git fetch cada 2 min── cron del servidor (scripts/deploy.sh --if-changed)
                                │
                                ▼
VPS Ubuntu ─ /var/www/group-cyp.com/app  (clon de git, .env propio)
  ├─ Nginx  ──▶ /var/www/group-cyp.com/app/public   (HTTPS con Let's Encrypt)
  ├─ PHP 8.2-FPM
  ├─ MySQL 8 (base tunesa)
  └─ cron: schedule:run cada minuto (faltas, recordatorios, cola de push/webhooks)
```

El despliegue lo hace siempre el mismo script, `scripts/deploy.sh`, dentro del servidor:
`git` al commit nuevo → `composer install --no-dev` → `npm ci && npm run build` (solo si cambió el panel) →
modo mantenimiento → `php artisan migrate --force` → `config:cache`, `route:cache`, `view:cache`, `event:cache` →
`queue:restart` → fuera de mantenimiento → `app:check-production`. Si un paso falla vuelve al commit anterior.

Requisitos mínimos: Ubuntu 22.04 o 24.04, 2 GB de RAM (1 GB + swap también sirve), 20 GB de disco.

---

## 1. DNS

En el panel de tu dominio crea:

- Registro **A** `group-cyp.com` → `IP_DEL_SERVIDOR`.
- Registro **CNAME** `www` → `group-cyp.com` (Nginx lo redirige al dominio sin www).
- Solo si cada empresa entrará por subdominio (`empresa.group-cyp.com`): registro **A** `*.group-cyp.com` → la misma IP.

Si usas Cloudflare, deja la nube en **gris** (solo DNS) hasta terminar el paso 8; luego puedes activarla
(ver "Detrás de Cloudflare" al final).

## 2. Paquetes del servidor

Entra por SSH como root (o un usuario con sudo):

```bash
sudo apt update && sudo apt -y upgrade
sudo apt -y install software-properties-common curl git unzip acl nginx mysql-server certbot python3-certbot-nginx

# PHP 8.2 con las extensiones que pide el proyecto
sudo add-apt-repository -y ppa:ondrej/php   # en Ubuntu 24.04 no hace falta, trae 8.3; el servidor usa 8.2
sudo apt update
sudo apt -y install php8.2-fpm php8.2-cli php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl \
  php8.2-gd php8.2-zip php8.2-bcmath php8.2-intl php8.2-opcache

# Composer
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer

# Node 22 (para compilar el panel con npm run build)
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt -y install nodejs

php -v && composer -V && node -v && mysql --version
```

Límites de subida (selfies, documentos, Excel). En `/etc/php/8.2/fpm/php.ini`:

```ini
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 256M
max_execution_time = 60
```

## 3. MySQL

```bash
sudo mysql
```

```sql
CREATE DATABASE tunesa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'tunesa'@'localhost' IDENTIFIED BY 'CLAVE_MYSQL';
GRANT ALL PRIVILEGES ON tunesa.* TO 'tunesa'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

**Importante (triggers):** una migración crea un trigger que impide modificar las marcaciones ya registradas
(auditoría). MySQL 8 tiene el binlog activo y, sin este ajuste, rechaza crear triggers a un usuario que no es
root (`ERROR 1419 ... SUPER privilege and binary logging is enabled`). Actívalo una vez:

```bash
echo -e "[mysqld]\nlog_bin_trust_function_creators = 1" | sudo tee /etc/mysql/mysql.conf.d/tunesa.cnf
sudo systemctl restart mysql
```

(En MariaDB el archivo va en `/etc/mysql/mariadb.conf.d/`.)

## 4. Usuario de despliegue y código

El usuario `cyp` es dueño del código; PHP-FPM (`www-data`) solo escribe en `storage/` y `bootstrap/cache/`.

```bash
sudo adduser --disabled-password --gecos "" cyp
sudo usermod -aG www-data cyp
sudo mkdir -p /var/www/group-cyp.com/app && sudo chown cyp:www-data /var/www/group-cyp.com/app
sudo -iu cyp
```

El repositorio es privado: el servidor necesita una **deploy key** (solo lectura) para clonarlo.

```bash
# (como cyp)
ssh-keygen -t ed25519 -C "cyp@group-cyp" -f ~/.ssh/id_ed25519 -N ""
cat ~/.ssh/id_ed25519.pub
```

Copia esa línea en GitHub → repositorio `app-tunesa` → **Settings → Deploy keys → Add deploy key**
(sin marcar "Allow write access"). Luego:

```bash
ssh -T git@github.com            # responde "Hi lokitoweb/app-tunesa! ..." → listo
git clone git@github.com:lokitoweb/app-tunesa.git /var/www/group-cyp.com/app
cd /var/www/group-cyp.com/app
```

## 5. `.env` de producción

```bash
cd /var/www/group-cyp.com/app
cp .env.production.example .env
nano .env
```

La plantilla ya trae `APP_URL=https://group-cyp.com`, `APP_DOMAIN=group-cyp.com` y
`SANCTUM_STATEFUL_DOMAINS`. Completa lo que dice `CAMBIAR`: `DB_PASSWORD=CLAVE_MYSQL`, el correo SMTP, y para el primer arranque
`SEED_SUPERADMIN_EMAIL` / `SEED_SUPERADMIN_PASSWORD` (12+ caracteres).

```bash
sudo chgrp www-data .env && chmod 640 .env   # lo leen cyp y PHP-FPM, nadie más
composer install --no-dev --no-interaction --optimize-autoloader
php artisan key:generate
```

> `APP_KEY` cifra los secretos de "Marca y app". Guárdala en un lugar seguro: si la pierdes o la cambias,
> hay que volver a cargar esos secretos.

## 6. Permisos de `storage` y `bootstrap/cache`

```bash
# (como cyp, dentro de /var/www/group-cyp.com/app)
sudo chown -R cyp:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo setfacl -R  -m u:www-data:rwX -m u:cyp:rwX storage bootstrap/cache
sudo setfacl -dR -m u:www-data:rwX -m u:cyp:rwX storage bootstrap/cache
```

Las ACL por defecto (`-d`) hacen que los archivos nuevos (logs, selfies, caché) sigan siendo escribibles por
los dos usuarios, sin `chmod 777`.

## 7. Primer despliegue y Super Admin

```bash
# (como cyp, dentro de /var/www/group-cyp.com/app)
bash scripts/deploy.sh --force         # composer, npm build, migraciones, storage:link y cachés
php artisan db:seed --force            # crea SOLO el Super Admin (sin datos demo) con SEED_SUPERADMIN_*
```

Después borra `SEED_SUPERADMIN_PASSWORD` del `.env` y vuelve a cachear la configuración:

```bash
nano .env                              # deja SEED_SUPERADMIN_PASSWORD= vacío
php artisan config:cache
```

Al entrar por primera vez el panel pide cambiar la contraseña. Producción arranca con la base vacía: las
empresas, sedes y trabajadores se crean desde el panel (los datos de prueba de tu SQLite local no se copian).

## 8. Nginx y HTTPS

Crea `/etc/nginx/sites-available/tunesa` (`www.group-cyp.com` redirige al dominio sin www, que es el de `APP_URL`):

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name www.group-cyp.com;
    return 301 https://group-cyp.com$request_uri;
}

server {
    listen 80;
    listen [::]:80;
    server_name group-cyp.com *.group-cyp.com;
    root /var/www/group-cyp.com/app/public;
    index index.php;

    client_max_body_size 25M;
    charset utf-8;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/group-cyp.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120;
    }

    location /build/ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        try_files $uri =404;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/tunesa /etc/nginx/sites-enabled/tunesa
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx

# Certificado (dominio principal)
sudo certbot --nginx -d group-cyp.com -d www.group-cyp.com --redirect -m tu-correo@ejemplo.com --agree-tos
```

Certbot agrega el bloque `listen 443 ssl` y la redirección de http a https, y renueva solo.
Si usarás subdominios por empresa, el certificado comodín (`*.group-cyp.com`) necesita validación por DNS:
`sudo certbot certonly --manual --preferred-challenges dns -d group-cyp.com -d '*.group-cyp.com'`
(o el plugin DNS de tu proveedor, p. ej. `python3-certbot-dns-cloudflare`, para que se renueve solo).

Comprueba: `https://group-cyp.com/up` debe responder 200 y `https://group-cyp.com` mostrar el login.

## 9. Configuración del servidor: un solo comando

La web (`/install`) no puede tocar el sistema operativo (crear tareas cron ni dar permisos de `sudo`):
eso es así en cualquier sistema web, por seguridad. Todo eso lo hace **un script**, una vez por servidor:

```bash
cd /var/www/group-cyp.com/app && sudo bash scripts/server-setup.sh --dry-run   # muestra lo que haría
cd /var/www/group-cyp.com/app && sudo bash scripts/server-setup.sh             # lo aplica
```

Qué hace (y nada más):

1. Revisa que estén `php`, `composer`, `git`, `npm`, `mysqldump` y el `.env`.
2. Devuelve al dueño de la carpeta los archivos de `storage/` y `bootstrap/cache` que haya dejado root.
3. Detecta el PHP-FPM del sitio y permite que el dueño lo recargue sin contraseña (solo ese comando).
4. Instala en el crontab del dueño el scheduler (cada minuto) y el despliegue automático (cada 2 minutos),
   dentro de un bloque marcado `# >>> app-tunesa`. Lo que esté fuera del bloque (otros sistemas del
   servidor) no se toca. Correrlo otra vez reemplaza el bloque: nunca duplica.
5. Si la base es MySQL local con registro binario, activa `log_bin_trust_function_creators = 1` (ahora y
   en `/etc/mysql/conf.d/zz-app-tunesa.cnf`): sin eso MySQL no deja a la app crear los triggers que
   protegen tablas como la bitácora de marcaciones, y la migración se detiene sin cambiar nada. Lee del
   `.env` solo el tipo y el host de la base, nunca la contraseña.
6. Comprueba que el servidor puede leer el repositorio y si lo hace por SSH (deploy key, §4). Si usa https,
   avisa: con el repositorio privado el despliegue automático se detendría. Solo lee; no cambia el remoto.
7. Ajusta la capacidad del pool de PHP-FPM del sitio (`pm.max_children` y compañía) a la memoria del
   servidor: 40 % de la RAM dividido entre lo que pesa de verdad cada proceso (mínimo 60 MB), hasta 50.
   Con pocos procesos, cuando muchos marcan a la vez las peticiones esperan en fila y la app se cansa de
   esperar. Solo sube, nunca baja; deja un respaldo `<pool>.conf.bak-app-tunesa` y, si la prueba de
   PHP-FPM falla, lo restaura sin cambiar nada. El pool se busca por el nombre del sitio en
   `/etc/php/<versión>/fpm/pool.d/`; si no lo encuentra, se indica con `PHP_FPM_POOL=/ruta/al.conf`.

**Para cambiarse de servidor:** clonar el proyecto, abrir `/install` y correr este script. El último paso
del instalador lo recuerda; `php artisan app:check-production` avisa si las tareas programadas no corren,
y cada despliegue avisa si `server-setup.sh` cambió y falta volver a correrlo.

**Regla para quien agregue funciones:**

- Una tarea periódica nueva (un aviso diario, un cierre mensual…) va en `routes/console.php` con
  `Schedule::…`. **No** se agrega otra línea de cron: la del scheduler ya las corre todas, y el deploy la
  publica sola.
- Solo si el servidor necesita algo que Laravel no puede hacer (otro cron, un servicio, un permiso), se
  agrega en `scripts/server-setup.sh` (en `CRON_LINES` o como un paso nuevo) **y** se anota en esta lista.
  El siguiente despliegue avisará que hay que volver a correrlo.

Los comandos de los apartados de abajo son lo que hace el script, por si hay que hacerlo a mano.

## 9.1 Tareas programadas, cola y recarga de PHP (a mano)

**Cron del scheduler** (faltas a la 01:30, recordatorios de entrada, limpieza de tokens y la cola de push/webhooks):

```bash
sudo crontab -u cyp -e
```

```cron
* * * * * cd /var/www/group-cyp.com/app && php artisan schedule:run >> /dev/null 2>&1
```

Con eso basta para la cola (`QUEUE_WORK_FROM_SCHEDULER=true`). Si prefieres un worker permanente,
crea `/etc/systemd/system/tunesa-queue.service`:

```ini
[Unit]
Description=TuneSA queue worker
After=network.target mysql.service

[Service]
User=cyp
Group=www-data
WorkingDirectory=/var/www/group-cyp.com/app
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now tunesa-queue
```

y pon `QUEUE_WORK_FROM_SCHEDULER=false` en el `.env` (luego `php artisan config:cache`). El deploy
reinicia los workers solo (`queue:restart`).

**Hora pico de marcaciones (ya viene configurado, sin pasos):** cada marcación encola una
geocodificación de la dirección, y Nominatim admite 1 petición por segundo (300 entradas a las 08:00
son ~5 min de cola). Por eso la geocodificación va en su propia cola de baja prioridad, `geocoding`,
y los avisos push nunca esperan detrás:

- Con el worker del scheduler (lo de arriba): escucha `default,geocoding`, los push primero.
- Con el worker permanente de systemd: el scheduler vacía `geocoding` cada minuto por su cuenta, así
  que las direcciones se llenan aunque el servicio solo escuche `default`. Si prefieres que lo haga el
  servicio, usa `--queue=default,geocoding` en su `ExecStart` (no estorba que lo hagan los dos).
- Para volver a una sola cola: `GEOCODING_QUEUE=` (vacío) en el `.env` y `php artisan config:cache`.

**Roles y permisos:** el deploy corre `RolesAndPermissionsSeeder` después de las migraciones (también
lo corre el instalador). Ya no hace falta `db:seed --class=RolesAndPermissionsSeeder` ni
`optimize:clear` a mano tras cada actualización.

**Recargar PHP-FPM tras cada deploy** (limpia OPcache). Permite que `cyp` lo haga sin contraseña:

```bash
echo 'cyp ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.2-fpm' | sudo tee /etc/sudoers.d/tunesa-deploy
sudo chmod 440 /etc/sudoers.d/tunesa-deploy
```

y define `PHP_FPM_SERVICE=php8.2-fpm` en el entorno del deploy (ya va en la línea del cron del paso 10). Sin esto el deploy funciona igual, pero PHP puede tardar en ver el código nuevo
si `opcache.validate_timestamps=0`.

## 10. Despliegue automático en cada push a master

El servidor se actualiza solo: GitHub no se conecta al servidor (no hay SSH desde Actions, ni IP ni secrets de
conexión en GitHub, y no gasta minutos de Actions). El servidor lee el repositorio con la deploy key del paso 4.

**Automático (cron).** Lo instala `scripts/server-setup.sh` (paso 9). A mano, en el crontab de `cyp`
(`sudo crontab -u cyp -e`), debajo del scheduler:

```cron
*/2 * * * * cd /var/www/group-cyp.com/app && PHP_FPM_SERVICE=php8.2-fpm bash scripts/deploy.sh --if-changed >> storage/logs/deploy.log 2>&1
```

`--if-changed` solo hace `git fetch`; si `origin/production` no cambió termina sin tocar nada.

**Solo se despliega lo que pasó las pruebas.** El servidor no sigue `master` sino la rama `production`.
GitHub Actions (`backend-tests.yml`, job `deployable`) la mueve a un commit de `master` solo cuando
pasan las tres pruebas: PHPUnit con SQLite, PHPUnit con **MySQL 8** y la compilación del panel. Un push
queda en producción unos 6 minutos después (pruebas + cron); si una prueba falla, producción sigue en
el último commit bueno. `production` solo avanza, nunca retrocede. Sin esa rama (repositorio nuevo) el
script despliega `master`; `DEPLOY_BRANCH=master` lo fuerza.

**A mano (consola).** Cuando quieras publicar al instante:

```bash
cd /var/www/group-cyp.com/app && bash scripts/deploy.sh
```

Hace el `git pull` (fetch + reset al último `master`) y todo lo demás. No corras `git pull` por separado: el script
necesita saber qué commit había antes para volver atrás si algo falla. El script tiene un candado: si el cron y tú
coinciden, uno espera su turno sin pisar al otro.

Historial: `tail -f /var/www/group-cyp.com/app/storage/logs/deploy.log`.

Si un despliegue falla (por ejemplo, una migración con error), el script vuelve solo al commit anterior, saca la
app de mantenimiento y anota el commit fallido en `storage/framework/deploy.failed`: el cron no lo reintenta cada
2 minutos. Se vuelve a intentar al subir un commit nuevo o al correr `bash scripts/deploy.sh` a mano.

### Volver a una versión anterior

```bash
cd /var/www/group-cyp.com/app
git log --oneline -10
bash scripts/deploy.sh --ref <commit>
```

El cron volvería a subir `master` a los 2 minutos: para un rollback que dure, revierte el commit en GitHub
(`git revert`) y haz push. Las migraciones ya aplicadas no se deshacen solas.

## 11. Verificación final

```bash
cd /var/www/group-cyp.com/app
php artisan app:check-production     # APP_DEBUG, HTTPS, cookie segura, cola, correo y base de datos
php artisan about --only=environment,cache,drivers
curl -I https://group-cyp.com/up
```

- Entra al panel como Super Admin, cambia la contraseña y crea la empresa.
- En **Configuración → Marca y app** de la empresa, "URL base de la API" puede quedar vacía (se usa `APP_URL`).
- Marca una asistencia desde la app (ver sección 13) y revisa que aparezca en el panel.

Si no llegan las notificaciones push (Firebase), el diagnóstico revisa cada eslabón (credenciales,
push activo por empresa, celulares registrados, cola) sin mostrar secretos; con `--user` revisa a una
persona y le manda un push de prueba real:

```bash
sudo -u cyp php artisan push:diagnose
sudo -u cyp php artisan push:diagnose --user=correo@empresa.com
```

Respaldo diario de la base (recomendado):

```cron
30 3 * * * mysqldump --single-transaction -u tunesa -p'CLAVE_MYSQL' tunesa | gzip > /home/cyp/backups/tunesa-$(date +\%F).sql.gz
```

(crea antes `/home/cyp/backups` y borra los viejos de vez en cuando; mejor aún, guarda la clave en
`~/.my.cnf` con `chmod 600` en lugar de escribirla en el crontab).

## 12. Si usas un panel de hosting (cPanel, Hostinger, Plesk)

- **Raíz del dominio**: apúntala a la carpeta `public/` del proyecto (no a la raíz).
- **PHP**: elige 8.2 o superior con las extensiones del paso 2 en el selector de PHP.
- **MySQL**: crea base y usuario con el asistente del panel y usa esos datos en el `.env`. Muchos hostings
  compartidos **no** permiten crear triggers (no puedes cambiar `log_bin_trust_function_creators`): si
  `migrate` falla con el error 1419, pide al soporte que lo active o usa un VPS.
- **Sin SSH**: sube el proyecto con `vendor/` y `public/build` ya incluidos y abre `https://group-cyp.com/install`:
  el asistente pide los datos de MySQL, crea las tablas y el Super Admin. En ese caso no hay deploy automático.
- **Con SSH** (Terminal del panel): sigue los pasos 4–7 y el cron del paso 10 con el "Cron Jobs" del panel. Si el
  hosting no tiene Node, compila en tu PC (`npm ci && npm run build`), sube `public/build` y usa `SKIP_NPM=1`
  en la línea del cron.

## 13. App móvil: apuntar al dominio de producción

La app no necesita recompilarse para cambiar de servidor, pero conviene que el APK que distribuyas ya traiga
el dominio final.

**APK nuevo con el dominio de producción** (recomendado para Play Store o para repartir el APK):

1. `mobile/env/prod.json` ya tiene `"API_BASE_URL": "https://group-cyp.com"`.
2. Compila: `cd mobile && scripts/build_apk.sh prod release`.
   En GitHub se compila solo en cada push a `master` que toque `mobile/` (entorno `prod`, release), o a mano en
   **Actions → App móvil: APK → Run workflow**. Un tag `v1.0.0` adjunta el APK y el `.aab` al Release.
   Para un APK de producción de verdad hacen falta los secrets de firma `ANDROID_KEYSTORE_BASE64`,
   `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS` y `ANDROID_KEY_PASSWORD`; sin ellos sale firmado con la llave
   debug (sirve para probar, no para Play Store) y un tag `v*` falla a propósito.
   Todo esto necesita minutos de Actions; el build de iOS (macOS) cuenta 10 veces.
3. iOS: el `.ipa` usa el mismo `env/prod.json` (Run workflow con "Compilar iOS" marcado, o `flutter build ipa --dart-define-from-file=env/prod.json` en una Mac).

**Actualización dentro de la app (Android)**. No hay que subir ni repartir nada:

1. Cada push a `master` que toque `mobile/` compila el APK y, si está firmado con la llave de la empresa, lo publica
   en un Release `app-v<versión>` de GitHub (liviano arm64, universal y `update.json` con sus huellas SHA-256).
2. `php artisan app:sync-version` (cada 2 minutos) lo descarga a `storage/app/public/app-releases`, comprueba la huella
   y recién entonces anuncia la versión. Guarda los archivos de las 3 últimas (unos 150 MB cada una).
3. La app avisa, descarga con porcentaje, comprueba la huella y abre el instalador de Android.

En **Marca y app › App móvil › Control de versiones** se elige si la versión nueva bloquea la app y tras cuántas horas, y
se escriben las novedades. Enlace para compartir la última versión: `https://group-cyp.com/app/descargar`.
Si falla una descarga lo dice `storage/logs/laravel.log` («App: no se pudo descargar») y se reintenta a los 10 minutos.
Las apps anteriores a esta función abren ese enlace en el navegador: se instala a mano una última vez.

**Google Play**: el `.aab` se compila con `APP_CHANNEL=play`, sin el permiso de instalar apps, y lo actualiza la propia
tienda; el plazo obligatorio no le aplica (sí la «Versión mínima» con «Obligar a actualizar»). Al crear la app en Play
Console sube **la misma llave de firma** del APK: si dejas que Google genere otra, los celulares que ya tienen el APK
no podrán pasar a la versión de la tienda sin desinstalar.

**Apps ya instaladas (sin reinstalar)**:

- En el login: **"¿Otra empresa o servidor? Conectar"** → escribir `group-cyp.com` (o el código de la empresa).
  La app prueba `https://group-cyp.com/api/v1/app/config`, toma la marca y queda apuntando ahí.
- Si el servidor viejo (el túnel de Cloudflare) sigue encendido: en ese panel, **Marca y app → URL base de la
  API** = `https://group-cyp.com`. Las apps que abran contra el túnel reciben el dominio nuevo, comprueban que
  responde y se cambian solas. Cuando cierres el túnel, ya no podrán enterarse: avisa con tiempo.

Un APK de `release` exige `https://`; no apuntes una build de producción a una URL `http://`.

## Detrás de Cloudflare (nube naranja)

1. SSL/TLS en modo **Full (strict)** (el servidor ya tiene certificado de Let's Encrypt).
2. En el `.env`: `TRUSTED_PROXIES=*` (Laravel ve la IP real del usuario y el `https` original) y
   `php artisan config:cache`.
3. Para el comodín `*.group-cyp.com` con nube naranja necesitas el certificado de borde de Cloudflare
   (incluido en el plan gratis para un nivel de subdominio).

## Suspender el hosting por falta de pago

Aparte de suspender el sistema desde el panel: corta solo group-cyp.com en Nginx, muestra «Hosting suspendido»
(la app recibe `SERVICE_SUSPENDED`) y detiene las tareas de `cyp`. No borra nada ni toca los otros sitios.
Se instala una vez, como root (repetir el mismo comando si el script cambia):

```bash
install -m 755 /var/www/group-cyp.com/app/scripts/hosting-suspension.sh /usr/local/sbin/hosting-suspension
```

| Comando | Qué hace |
| --- | --- |
| `hosting-suspension programar 12:01` | Valida Nginx ya y corta hoy a esa hora (Lima). Se pierde si el servidor se reinicia antes |
| `hosting-suspension cancelar` | Anula lo programado |
| `hosting-suspension suspender` | Corta en ese momento |
| `hosting-suspension reactivar` | Vuelve a la normalidad y restaura las tareas |
| `hosting-suspension estado` | Activo o suspendido, lo programado y el motivo si el último corte falló |

Mientras esté suspendido nadie puede marcar asistencia y el despliegue automático se detiene.
