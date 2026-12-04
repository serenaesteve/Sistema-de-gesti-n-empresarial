#!/bin/bash
# Conecta una empresa del ERP con una base del SBD de producción (RA4 de 0491, integración).
#   sudo bash despliegue/integrar-sbd.sh gerencia@lluerna.example empresa
#
# 1. Copia de seguridad de los datos de SBD (no se para el servidor: el «sbd» de terminal respeta sus cerrojos).
# 2. Crea la base si no existe y un usuario solo para ella («puede todo en <base>»: crea tablas y procedimientos,
#    pero no ve las demás bases ni administra el servidor).
# 3. Crea una clave de API para ese usuario y la guarda en /var/www/erp/datos/integraciones.json (root:www-data 640).
#    La clave no va nunca al repositorio. Si la empresa ya estaba conectada, no hace nada.
# Se puede repetir sin miedo: no borra ni cambia nada que ya exista.
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "✕ hay que ejecutarlo como root" >&2; exit 1; }
CUENTA=${1:?Uso: integrar-sbd.sh email-de-la-cuenta [base]}
BASE=${2:-empresa}
[[ "$BASE" =~ ^[a-z][a-z0-9_]{0,30}$ ]] || { echo "✕ nombre de base no válido: $BASE" >&2; exit 1; }
USUARIO="erp_${BASE}"
SBD=/srv/sbd/venv/bin/sbd
DATOS=/srv/sbd/datos
ARCHIVO=/var/www/erp/datos/integraciones.json
RESPALDO="/root/sbd/respaldos/$(date +%Y%m%d-%H%M%S)-antes-de-integrar-erp"
sbd() { (cd /srv/sbd && sudo -u sbd "$SBD" "$DATOS" -e "$1"); }

if [ -f "$ARCHIVO" ] && python3 -c "import json,sys; sys.exit(0 if sys.argv[2] in json.load(open(sys.argv[1])).get('sbd', {}) else 1)" "$ARCHIVO" "$CUENTA"; then
  echo "✓ $CUENTA ya está conectada a SBD ($ARCHIVO). No se cambia nada."
  exit 0
fi

echo "· 1/3 copia de seguridad de SBD"
mkdir -p "$RESPALDO" && chmod 700 "$RESPALDO"
cp -a "$DATOS" "$RESPALDO/datos"
echo "  $RESPALDO"

echo "· 2/3 base «$BASE» y usuario «$USUARIO»"
sbd "crear base $BASE si no existe" >/dev/null
if ! sbd 'usuarios' | grep -q "^$USUARIO "; then
  sbd "crear usuario $USUARIO clave \"$(openssl rand -hex 24)\" puede todo en $BASE" >/dev/null
fi

echo "· 3/3 clave de API"
CLAVE=$(sbd "crear clave api para $USUARIO llamada \"ERP serena | blush · $CUENTA\"" | grep -o 'sbd_k[^ ]*')
[ -n "$CLAVE" ] || { echo "✕ no se ha podido crear la clave de API" >&2; exit 1; }
python3 - "$ARCHIVO" "$CUENTA" "$CLAVE" "$BASE" <<'PY'
import json, os, sys
ruta, cuenta, clave, base = sys.argv[1:]
datos = json.load(open(ruta)) if os.path.exists(ruta) else {}
datos.setdefault('sbd', {})[cuenta.lower()] = {'url': 'http://127.0.0.1:8090', 'clave': clave, 'base': base}
temporal = ruta + '.tmp'
with open(temporal, 'w') as f: json.dump(datos, f, indent=2)
os.chmod(temporal, 0o640)
os.replace(temporal, ruta)
PY
chown root:www-data "$ARCHIVO"
echo "✓ $CUENTA conectada a la base «$BASE» de SBD. En el ERP: Integraciones → «Instalar los del ERP» y «Sincronizar ahora»."
