#!/usr/bin/env bash
# Suspensión del HOSTING de group-cyp.com por falta de pago (independiente de suspender el sistema o una empresa).
# Corta SOLO este sitio en Nginx (los demás, p. ej. ChatPro, no se tocan) y muestra «Hosting suspendido».
# La app recibe el mismo aviso en JSON (SERVICE_SUSPENDED). No borra nada. Corre como root.
#
#   hosting-suspension programar 12:01   # se suspende solo a esa hora (hora de Lima)
#   hosting-suspension cancelar          # cancela la programación
#   hosting-suspension suspender         # corta ya
#   hosting-suspension reactivar         # vuelve todo a la normalidad
#   hosting-suspension estado
set -euo pipefail

SITE=/var/www/group-cyp.com
APP_USER=cyp
MARK="$SITE/HOSTING_SUSPENDIDO"
PAGE_DIR="$SITE/suspendido"
SNIPPET=/etc/nginx/snippets/hosting-suspendido.conf
CRON_SAVE="$SITE/crontab-$APP_USER.guardado"
SELF=/usr/local/sbin/hosting-suspension
TZ_LOCAL=America/Lima
UNIT=hosting-suspender

[[ $EUID -eq 0 ]] || { echo "Corre como root."; exit 1; }

write_page() {
  mkdir -p "$PAGE_DIR"
  cat > "$PAGE_DIR/index.html" <<'HTML'
<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Hosting suspendido</title>
<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f4f5f7;font-family:system-ui,Segoe UI,Arial,sans-serif;color:#1f2937}
.c{max-width:480px;margin:24px;padding:40px 32px;background:#fff;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.08);text-align:center}
h1{font-size:1.5rem;margin:0 0 12px;color:#b91c1c}p{line-height:1.5;margin:0 0 8px;color:#4b5563}</style></head>
<body><div class="c"><h1>Hosting suspendido</h1>
<p>El servicio de hosting de este sitio está suspendido por falta de pago.</p>
<p>Comunícate con tu proveedor del servicio para reactivarlo.</p></div></body></html>
HTML
  chmod 755 "$PAGE_DIR"; chmod 644 "$PAGE_DIR/index.html"
}

write_snippet() {
  mkdir -p "$(dirname "$SNIPPET")"
  cat > "$SNIPPET" <<CONF
# Hosting suspendido: si existe el archivo, todo el sitio responde 503 (lo gestiona hosting-suspension).
if (-f $MARK) { return 503; }
error_page 503 @hosting_suspendido;
location @hosting_suspendido {
    default_type application/json;   # aquí y no dentro del if: Nginx no lo admite ahí (la página .html sale como text/html)
    if (\$request_uri ~ ^/api/) {
        return 503 '{"success":false,"message":"Hosting suspendido por falta de pago. Comunícate con tu proveedor.","code":"SERVICE_SUSPENDED"}';
    }
    if (\$request_method !~ ^(GET|HEAD)\$) { return 303 /; }   # un formulario enviado también termina en el aviso
    root $PAGE_DIR;
    add_header Cache-Control "no-store" always;
    add_header Retry-After 3600 always;
    rewrite ^ /index.html break;
}
CONF
}

# Añade el include tras cada «server_name ... group-cyp.com ...;» (solo este sitio). Respaldo + nginx -t, o deshace.
patch_nginx() {
  write_snippet
  local files f backup=/root/nginx-respaldo-$(date +%Y%m%d-%H%M%S)
  files=$(grep -lE 'server_name[^;]*group-cyp\.com' /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf 2>/dev/null || true)
  [[ -n "$files" ]] || { echo "No encontré la configuración de group-cyp.com en Nginx."; exit 1; }
  mkdir -p "$backup"
  for f in $files; do
    cp -a "$(readlink -f "$f")" "$backup/$(basename "$f")"
    if ! grep -q 'hosting-suspendido.conf' "$f"; then
      sed -i -E "/server_name[^;]*group-cyp\.com[^;]*;/a\\    include $SNIPPET;" "$(readlink -f "$f")"
    fi
  done
  if ! nginx -t 2>/dev/null; then
    echo "Nginx rechazó el cambio; lo deshice. NO SE SUSPENDIÓ NADA. Motivo:"; nginx -t || true
    : > "$SNIPPET"   # vacío siempre es válido, aunque el include ya estuviera puesto
    for f in $files; do cp -a "$backup/$(basename "$f")" "$(readlink -f "$f")"; done
    exit 1
  fi
}

suspender() {
  patch_nginx
  write_page
  if [[ ! -f "$MARK" ]]; then
    crontab -u "$APP_USER" -l > "$CRON_SAVE" 2>/dev/null || : > "$CRON_SAVE"   # guarda las tareas y las detiene
    crontab -u "$APP_USER" -r 2>/dev/null || true
    systemctl list-unit-files tunesa-queue.service >/dev/null 2>&1 && systemctl stop tunesa-queue || true
  fi
  date -Is > "$MARK"
  systemctl reload nginx
  echo "HOSTING SUSPENDIDO: group-cyp.com muestra el aviso. Tareas automáticas detenidas."
}

reactivar() {
  rm -f "$MARK"
  if [[ -f "$CRON_SAVE" ]]; then
    if [[ -s "$CRON_SAVE" ]]; then crontab -u "$APP_USER" "$CRON_SAVE"; fi
    rm -f "$CRON_SAVE"
  fi
  systemctl list-unit-files tunesa-queue.service >/dev/null 2>&1 && systemctl start tunesa-queue || true
  systemctl stop "$UNIT.timer" 2>/dev/null || true
  systemctl reload nginx
  echo "HOSTING REACTIVADO: group-cyp.com vuelve a la normalidad. Tareas automáticas restauradas."
}

programar() {
  local hhmm=${1:-}; [[ "$hhmm" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || { echo "Uso: hosting-suspension programar HH:MM"; exit 1; }
  [[ -x "$SELF" ]] || { echo "Instala primero el script en $SELF"; exit 1; }
  local target now; target=$(date -d "TZ=\"$TZ_LOCAL\" $hhmm" +%s); now=$(date +%s)
  (( target > now )) || { echo "Esa hora ya pasó hoy ($TZ_LOCAL). Usa «suspender» si es ahora."; exit 1; }
  # Se valida ahora, sin cortar nada: si Nginx no lo acepta se sabe al programar y no a la hora del corte
  patch_nginx; write_page
  systemctl stop "$UNIT.timer" 2>/dev/null || true
  systemctl reset-failed "$UNIT.service" 2>/dev/null || true   # un corte fallido anterior bloquea el nombre
  systemd-run --unit="$UNIT" --on-active="$((target - now))s" "$SELF" suspender >/dev/null
  echo "Programado: se suspende hoy a las $hhmm (hora de Lima). Para cancelar: hosting-suspension cancelar"
}

case "${1:-estado}" in
  suspender) suspender ;;
  reactivar) reactivar ;;
  programar) programar "${2:-}" ;;
  cancelar)  systemctl stop "$UNIT.timer" 2>/dev/null && echo "Programación cancelada." || echo "No había nada programado." ;;
  estado)
    systemctl is-failed --quiet "$UNIT.service" && { echo "OJO: el último corte programado FALLÓ:"; journalctl -u "$UNIT.service" -n 8 --no-pager -o cat; } || true
    [[ -f "$MARK" ]] && echo "Estado: SUSPENDIDO desde $(cat "$MARK")" || echo "Estado: ACTIVO"
    systemctl list-timers "$UNIT.timer" --no-pager 2>/dev/null | sed -n '1,2p' ;;
  *) echo "Uso: hosting-suspension {programar HH:MM|cancelar|suspender|reactivar|estado}"; exit 1 ;;
esac
