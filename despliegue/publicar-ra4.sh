#!/bin/bash
# Publica el RA4 (v6.0) en erp.serenaesteve.com y pone en marcha la empresa de ejemplo, Lluerna Ceràmica.
#   sudo bash despliegue/publicar-ra4.sh [/root/serena-iu]
#
# 1. Copia de seguridad de /var/www/erp/datos (todas las cuentas incluidas).
# 2. Publica el código (desplegar.sh: nunca toca datos/) y aplica la migración 019 con su copia automática.
# 3. Crea la cuenta de empresa de Lluerna (si no existe) con una contraseña aleatoria, que se guarda en
#    /root/erp-acceso.txt (600). Es una cuenta más: solo se ve entrando con ella.
# 4. La conecta con la base «empresa» del SBD de producción (integrar-sbd.sh: usuario solo para esa base).
# 5. Carga Lluerna en su cuenta (adaptación, hojas de Excel, 14 meses de actividad, procedimientos de SBD).
# 6. Comprueba la API con token y CORS desde iu.serenaesteve.com, y publica serena | iu si se indica su carpeta.
# Si algo falla, se para y lo dice. Se puede repetir: lo que ya está hecho no se vuelve a hacer.
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "✕ hay que ejecutarlo como root" >&2; exit 1; }
RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
DOMINIO=erp.serenaesteve.com
CUENTA=gerencia@lluerna.example
ACCESO=/root/erp-acceso.txt
SERENA_IU="${1:-}"
api() { curl -s --resolve "$DOMINIO:443:127.0.0.1" "$@"; }

echo "· 1/6 copia de seguridad de los datos del ERP"
COPIA="/root/backups/erp-datos-antes-de-6.0-$(date +%Y%m%d-%H%M%S).tar.gz"
mkdir -p /root/backups
tar czf "$COPIA" -C /var/www/erp datos
chmod 600 "$COPIA"
echo "  $COPIA"

echo "· 2/6 código v6.0 y migración 019"
bash "$RAIZ/despliegue/desplegar.sh" | tail -2
runuser -u www-data -- php /var/www/erp/scripts/actualizar.php

echo "· 3/6 cuenta de Lluerna Ceràmica"
if grep -q "^Lluerna: $CUENTA " "$ACCESO" 2>/dev/null; then
  echo "  ya existe (contraseña en $ACCESO)"
else
  CLAVE=$(openssl rand -base64 18 | tr '+/' 'xz')
  RESPUESTA=$(printf '{"nombre":"Lluerna Ceràmica","email":"%s","clave":"%s"}' "$CUENTA" "$CLAVE" |
    api -H 'X-Blush: 1' -H 'Content-Type: application/json' --data-binary @- "https://$DOMINIO/api/api.php?recurso=crear-cuenta")
  echo "$RESPUESTA" | grep -q '"creada":true' || { echo "✕ no se ha podido crear la cuenta: $RESPUESTA" >&2; exit 1; }
  ( umask 077; echo "Lluerna: $CUENTA  $CLAVE   (cuenta de empresa del RA4, datos ficticios)" >> "$ACCESO" )
  echo "  creada; contraseña en $ACCESO"
fi
CLAVE=$(grep "^Lluerna: $CUENTA " "$ACCESO" | awk '{print $3}')

echo "· 4/6 base «empresa» en SBD"
bash "$RAIZ/despliegue/integrar-sbd.sh" "$CUENTA" empresa | tail -1

echo "· 5/6 datos de Lluerna"
if runuser -u www-data -- php /var/www/erp/empresa/lluerna/cargar.php --cuenta="$CUENTA" 2>/tmp/lluerna.err; then
  :
elif grep -q "ya tiene datos" /tmp/lluerna.err; then
  echo "  ya estaban cargados"
else
  cat /tmp/lluerna.err >&2; exit 1
fi

echo "· 6/6 comprobaciones"
CORS=$(api -o /dev/null -w '%{http_code}' -X OPTIONS -H 'Origin: https://iu.serenaesteve.com' -H 'Access-Control-Request-Method: GET' "https://$DOMINIO/api/api.php?recurso=clientes" -D - | grep -ci 'access-control-allow-origin: https://iu.serenaesteve.com' || true)
TOKEN=$(printf '{"email":"%s","clave":"%s","aplicacion":"pruebas"}' "$CUENTA" "$CLAVE" |
  api -H 'Content-Type: application/json' --data-binary @- "https://$DOMINIO/api/api.php?recurso=token" | python3 -c 'import json,sys; print(json.load(sys.stdin)["datos"]["token"])')
PEDIDOS=$(api -H "Authorization: Bearer $TOKEN" "https://$DOMINIO/api/api.php?recurso=pedidos" | python3 -c 'import json,sys; print(len(json.load(sys.stdin)["datos"]))')
api -o /dev/null -X DELETE -H "Authorization: Bearer $TOKEN" "https://$DOMINIO/api/api.php?recurso=token"
echo "  CORS para iu.serenaesteve.com: $([ "$CORS" -ge 1 ] && echo sí || echo NO)"
echo "  la cuenta de Lluerna ve $PEDIDOS pedidos con un token"
[ "$PEDIDOS" -gt 0 ] || { echo "✕ la API con token no devuelve los pedidos" >&2; exit 1; }

if [ -n "$SERENA_IU" ]; then
  echo "· serena | iu"
  (cd "$SERENA_IU" && python3 publicar.py | tail -1)
fi
echo "✓ RA4 publicado: https://$DOMINIO (Lluerna: $CUENTA, contraseña en $ACCESO)"
