#!/bin/bash
# Conecta el ERP publicado con un buzón de correo y manda una prueba. Si la prueba falla, todo queda como estaba.
#   sudo bash despliegue/configurar-correo.sh
set -euo pipefail

DESTINO=/var/www/erp
ARCHIVO="$DESTINO/datos/correo.json"
URL=https://erp.serenaesteve.com/

read -rp "Buzón que envía los correos [noreply@serenaesteve.com]: " BUZON
BUZON=${BUZON:-noreply@serenaesteve.com}
read -rp "Servidor SMTP [smtp.ionos.es]: " SERVIDOR
SERVIDOR=${SERVIDOR:-smtp.ionos.es}
read -rsp "Contraseña del buzón (no se ve al escribir): " CLAVE
echo
read -rp "Enviar la prueba a: " PRUEBA

ANTERIOR=$(mktemp)
trap 'rm -f "$ANTERIOR"' EXIT
HABIA=0
if [ -e "$ARCHIVO" ]; then cp -p "$ARCHIVO" "$ANTERIOR"; HABIA=1; fi

# Por la entrada estándar: la contraseña no aparece en la lista de procesos
( umask 027
  printf '%s' "$CLAVE" | php -r '
    echo json_encode(["host" => $argv[2], "puerto" => 587, "usuario" => $argv[1], "clave" => stream_get_contents(STDIN),
      "remitente" => $argv[1], "nombre" => "serena | blush", "url" => $argv[3]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  ' "$BUZON" "$SERVIDOR" "$URL" > "$ARCHIVO" )
chown www-data:www-data "$ARCHIVO"
chmod 640 "$ARCHIVO"

if runuser -u www-data -- php "$DESTINO/scripts/probar-correo.php" "$PRUEBA"; then
  echo "Listo: el ERP ya envía correos. Mira que la prueba haya llegado a $PRUEBA (y que no esté en spam)."
else
  if [ "$HABIA" = 1 ]; then cp -p "$ANTERIOR" "$ARCHIVO"; else rm -f "$ARCHIVO"; fi
  echo "No se ha guardado nada: el ERP sigue como estaba." >&2
  exit 1
fi
