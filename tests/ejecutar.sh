#!/usr/bin/env bash
# Ejecuta las pruebas automáticas con servidores PHP propios y bases de datos temporales:
# no toca datos/erp.sqlite ni datos/instalacion.json, ni necesita Apache.
#
#   bash tests/ejecutar.sh                          instalación + API (+ navegador si hay Playwright)
#   SOLO_API=1 bash tests/ejecutar.sh               sin las pruebas en el navegador
#   PYTHON=ruta/python bash tests/ejecutar.sh       con el Python que tenga Playwright
#   CAPTURAS=docs/capturas bash tests/ejecutar.sh   guarda capturas de pantalla
#
# Entornos que se preparan:
#   :8766  ERP sin instalar           → tests/instalacion.php (asistente, módulos, ajustes, supuestos)
#   :8765  ERP instalado por terminal → tests/api.php y tests/navegador.py (perfil completo con demo)
#   :8767  ERP sin instalar           → asistente de instalación en el navegador
set -euo pipefail
cd "$(dirname "$0")/.."

TEMPORAL=$(mktemp -d)
SERVIDORES=()
trap 'kill "${SERVIDORES[@]}" 2>/dev/null || true; rm -rf "$TEMPORAL"' EXIT

# arrancar <puerto> <carpeta> [umbral]: servidor PHP con su propia base de datos e instalacion.json.
# El umbral de consultas lentas a 0 hace que se anoten todas (para probar esa parte).
arrancar() {
  mkdir -p "$TEMPORAL/$2"
  ERP_SQLITE="$TEMPORAL/$2/erp.sqlite" ERP_INSTALACION="$TEMPORAL/$2/instalacion.json" ERP_UMBRAL_LENTA="${3:-500}" \
  ERP_INTEGRACIONES="$TEMPORAL/integraciones.json" \
    php -S "127.0.0.1:$1" -t . >"$TEMPORAL/$2.log" 2>&1 &
  SERVIDORES+=($!)
  for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:$1/" && return; sleep 0.1; done
}

# v6.0: si hay SBD (el motor de bases de datos propio, otro repositorio), se arranca uno temporal en :8768
# con una base para la empresa de pruebas y se prueban también la sincronización y los procedimientos almacenados.
SBD_RAIZ=${SBD_RAIZ:-$(cd .. && pwd)/sbd}
[ -d "$SBD_RAIZ/sbd" ] || SBD_RAIZ=/root/sbd
CON_SBD=""
if [[ -d "$SBD_RAIZ/sbd" ]]; then
  sbd() { (cd "$SBD_RAIZ" && python3 -m sbd "$TEMPORAL/sbd" -e "$1"); }
  mkdir -p "$TEMPORAL/sbd"
  sbd 'crear usuario admin clave "admin-de-pruebas-2026" puede todo
crear base empresa
crear usuario erp_empresa clave "erp-de-pruebas-2026" puede todo en empresa' >/dev/null
  CLAVE_SBD=$(sbd 'crear clave api para erp_empresa llamada "pruebas"' | grep -o 'sbd_k[^ ]*')
  # exec: el proceso que se guarda (y se para al final) es el propio servidor, no una subshell
  (cd "$SBD_RAIZ" && exec python3 -m sbd servidor "$TEMPORAL/sbd" --puerto 8768 >"$TEMPORAL/sbd.log" 2>&1) &
  SERVIDORES+=($!)
  for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:8768/salud" && break; sleep 0.1; done
  printf '{"sbd":{"ana@lluerna.test":{"url":"http://127.0.0.1:8768","clave":"%s","base":"empresa"}}}' "$CLAVE_SBD" > "$TEMPORAL/integraciones.json"
  CON_SBD="con-sbd"
fi

echo "Pruebas de instalación y configuración (ERP sin instalar en :8766)"
arrancar 8766 sin-instalar
php tests/instalacion.php "http://127.0.0.1:8766" "$TEMPORAL/sin-instalar/instalacion.json"

echo
echo "Pruebas de la API (instalación desatendida, perfil completo con demo, en :8765)"
mkdir -p "$TEMPORAL/instalado"
php scripts/instalar.php --perfil=distribuidora --empresa="Blush Studio S.L." --nif=B12345674 \
  --direccion="C/ de la Paz 12, 46003 Valencia" --email=hola@blush.test \
  --admin-nombre="Serena Esteve" --admin-email=serena@blush.test --admin-clave=blush2026 --demo --entorno=pruebas \
  --sqlite="$TEMPORAL/instalado/erp.sqlite" --instalacion="$TEMPORAL/instalado/instalacion.json" >/dev/null
arrancar 8765 instalado 0
php tests/api.php "http://127.0.0.1:8765"

echo
echo "Pruebas de la adaptación a la empresa (v6.0, RA4) en una cuenta de empresa nueva${CON_SBD:+, con SBD en :8768}"
php tests/adaptacion.php "http://127.0.0.1:8765" $CON_SBD

echo
echo "Scripts para cron (extracciones programadas y monitor del servidor)"
RUTAS=(--sqlite="$TEMPORAL/instalado/erp.sqlite" --instalacion="$TEMPORAL/instalado/instalacion.json")
comprobar() { if eval "$2" >/dev/null 2>&1; then echo -e "  \033[32m✓\033[0m $1"; else echo -e "  \033[31m✗ $1\033[0m"; exit 1; fi; }
comprobar "scripts/monitor.php guarda una muestra del servidor" "php scripts/monitor.php ${RUTAS[*]} | grep -q 'CPU'"
comprobar "scripts/tareas.php ejecuta las tareas y deja el archivo en datos/extracciones/" \
  "php scripts/tareas.php --todas ${RUTAS[*]} | grep -q '✓' && ls $TEMPORAL/instalado/extracciones/*.csv"
comprobar "scripts/copia-diaria.php guarda una copia restaurable de todos los datos" \
  "php scripts/copia-diaria.php ${RUTAS[*]} | grep -q '✓' && grep -q '\"tablas\"' $TEMPORAL/instalado/copias/diaria-*.json"
comprobar "scripts/tareas.php ejecuta también las tareas de cada cuenta, en su propia carpeta" \
  "for b in $TEMPORAL/instalado/cuentas/*.sqlite; do php -r '(new PDO(\"sqlite:\$argv[1]\"))->exec(\"UPDATE tareas SET proxima = \\x272000-01-01\\x27\");' \$b; done \
   && php scripts/tareas.php ${RUTAS[*]} | grep -q '✓ tareas@empresa.test · Ventas del mes' && ls $TEMPORAL/instalado/cuentas/extracciones/*/*.csv"
comprobar "scripts/tareas.php sin tareas pendientes no hace nada" "php scripts/tareas.php ${RUTAS[*]} | grep -q 'Ninguna tarea pendiente'"
[[ -n "$CON_SBD" ]] && comprobar "scripts/sincronizar-sbd.php sincroniza cada empresa conectada" \
  "php scripts/sincronizar-sbd.php ${RUTAS[*]} --integraciones=$TEMPORAL/integraciones.json | grep -q '✓ ana@lluerna.test'"
# La empresa ficticia del RA4 entera, en una cuenta nueva: adaptación, hojas de Excel y catorce meses de actividad
curl -s -o /dev/null -H 'X-Blush: 1' -H 'Content-Type: application/json' -d '{"nombre":"Lluerna","email":"gerencia@lluerna.test","clave":"clave-de-lluerna"}' \
  "http://127.0.0.1:8765/api/api.php?recurso=crear-cuenta"
comprobar "empresa/lluerna/cargar.php carga Lluerna Ceràmica (adaptación, Excel y actividad)" \
  "php empresa/lluerna/cargar.php --cuenta=gerencia@lluerna.test ${RUTAS[*]} | grep -q '✓ Lluerna'"

echo
echo "Pruebas de la recuperación de contraseña (SMTP falso en :8769 y ERP con correo en :8771)"
mkdir -p "$TEMPORAL/con-correo" "$TEMPORAL/correos"
php tests/smtp_falso.php 8769 "$TEMPORAL/correos" >"$TEMPORAL/smtp.log" 2>&1 &
SERVIDORES+=($!)
php scripts/instalar.php --perfil=distribuidora --empresa="Blush Studio S.L." --nif=B12345674 \
  --admin-nombre="Serena Esteve" --admin-email=serena@blush.test --admin-clave=blush2026 --entorno=pruebas \
  --sqlite="$TEMPORAL/con-correo/erp.sqlite" --instalacion="$TEMPORAL/con-correo/instalacion.json" >/dev/null
cat > "$TEMPORAL/con-correo/correo.json" <<'JSON'
{"host": "127.0.0.1", "puerto": 8769, "cifrado": "ninguno", "usuario": "erp", "clave": "clave-correcta",
 "remitente": "noreply@prueba.test", "url": "http://erp.prueba.test/"}
JSON
chmod 640 "$TEMPORAL/con-correo/correo.json"
arrancar 8771 con-correo
php tests/correo.php "http://127.0.0.1:8771" "$TEMPORAL/correos" "$TEMPORAL/con-correo/erp.sqlite" "$TEMPORAL/con-correo/correo.json"

if [[ -z "${SOLO_API:-}" ]]; then
  PYTHON=${PYTHON:-python3}   # el intérprete con Playwright (p. ej. PYTHON=.venv/bin/python)
  if "$PYTHON" -c 'import playwright' 2>/dev/null; then
    arrancar 8767 asistente
    URL_INSTALADOR="http://127.0.0.1:8767/" URL_CORREO="http://127.0.0.1:8771/" CARPETA_CORREOS="$TEMPORAL/correos" \
      "$PYTHON" tests/navegador.py "http://127.0.0.1:8765/" ${CAPTURAS:+"$(realpath "$CAPTURAS")"}
  else
    echo "(Playwright no está instalado: se omiten las pruebas en el navegador)"
  fi
fi
