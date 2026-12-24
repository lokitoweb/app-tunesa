#!/usr/bin/env python3
"""Actualización dentro de la app, de verdad, en un emulador (la corre app-e2e.yml).

    python3 scripts/e2e_update.py vieja.apk nueva.apk 9.9.9 capturas/

Instala la vieja, espera la pantalla obligatoria, toca «Actualizar», da el permiso que pide Android, toca
«Instalar» y comprueba que quedó la versión nueva. El servidor ya debe ofrecerla (tabla app_releases).
"""
import os
import re
import subprocess
import sys
import time
import xml.etree.ElementTree as ET

PKG = "com.tunesa.mobile"
OLD, NEW, VERSION, SHOTS = sys.argv[1:5]
os.makedirs(SHOTS, exist_ok=True)


def adb(*args, check=False):
    return subprocess.run(["adb", *args], check=check, capture_output=True, text=True, timeout=300).stdout


def shot(name):
    with open(f"{SHOTS}/{name}.png", "wb") as f:
        f.write(subprocess.run(["adb", "exec-out", "screencap", "-p"], capture_output=True, timeout=60).stdout)


def nodes():
    adb("shell", "rm", "-f", "/sdcard/ui.xml")
    adb("shell", "uiautomator", "dump", "/sdcard/ui.xml")
    try:
        return list(ET.fromstring(adb("shell", "cat", "/sdcard/ui.xml")).iter("node"))
    except ET.ParseError:
        return []


def label(node):
    return f"{node.get('text') or ''} {node.get('content-desc') or ''}".strip()


def tap(pattern, seconds, name):
    """Espera un elemento cuyo texto cumpla el patrón y lo toca."""
    seen = []
    end = time.time() + seconds
    while time.time() < end:
        found = nodes()
        seen = [label(n) for n in found if label(n)]
        for node in found:
            if re.fullmatch(pattern, label(node), re.I):
                shot(name)
                x1, y1, x2, y2 = map(int, re.findall(r"\d+", node.get("bounds")))
                adb("shell", "input", "tap", str((x1 + x2) // 2), str((y1 + y2) // 2))
                print(f"OK: «{label(node)}»")
                return
        time.sleep(2)
    shot(f"error-{name}")
    sys.exit(f"No apareció «{pattern}» en {seconds} s. En pantalla: {seen}")


def installed():
    match = re.search(r"versionName=(\S+)", adb("shell", "dumpsys", "package", PKG))
    return match.group(1) if match else None


adb("uninstall", PKG)
adb("install", OLD, check=True)
print("Instalada:", installed())
adb("shell", "am", "start", "-n", f"{PKG}/.MainActivity")

tap("Actualizar", 90, "1-obligatoria")
time.sleep(1)
shot("2-descargando")
tap("Dar permiso", 180, "3-permiso")
tap(r".*(Allow from this source|Permitir).*", 40, "4-ajustes")
time.sleep(2)
adb("shell", "input", "keyevent", "BACK")
# Con el permiso dado la app abre sola el instalador; si Android la cerró al darlo, se retoma desde el inicio
if not adb("shell", "pidof", PKG).strip():
    adb("shell", "am", "start", "-n", f"{PKG}/.MainActivity")
    tap("Actualizar", 90, "5-retoma")
tap("Update|Install|Actualizar|Instalar", 60, "6-instalador")

end = time.time() + 120
while time.time() < end and installed() != VERSION:
    time.sleep(3)
time.sleep(3)
shot("7-final")
if installed() != VERSION:
    sys.exit(f"Quedó instalada la {installed()}, se esperaba la {VERSION}")
print("Actualizada a", VERSION)
