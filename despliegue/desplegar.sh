#!/bin/bash
# Publica (o actualiza) el ERP en erp.serenaesteve.com. Se puede lanzar las veces que haga falta:
# nunca toca datos/, y si hay migraciones nuevas el ERP pide aplicarlas al entrar como administrador.
#   sudo bash despliegue/desplegar.sh
set -euo pipefail

DOMINIO=erp.serenaesteve.com
IP_SERVIDOR=82.165.244.40
ORIGEN=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
DESTINO=/var/www/erp
ACCESO=/root/erp-acceso.txt

# 1. Extensiones de PHP: base de datos, textos y exportación a Excel
FALTAN=()
for paquete in php8.3-sqlite3 php8.3-mbstring php8.3-zip; do
  dpkg -s "$paquete" >/dev/null 2>&1 || FALTAN+=("$paquete")
done
if [ ${#FALTAN[@]} -gt 0 ]; then
  apt-get install -y "${FALTAN[@]}"
  systemctl restart apache2
fi

# 2. Solo lo que necesita la aplicación: ni el repositorio, ni las pruebas, ni los documentos
install -d -m 755 "$DESTINO"
rsync -a --delete \
  --exclude '/.git/' --exclude '/.gitignore' --exclude '/.dockerignore' --exclude '/Dockerfile' \
  --exclude '/docker-compose.yml' --exclude '/despliegue/' --exclude '/docs/' --exclude '/tests/' \
  --exclude '/datos/' --exclude '/scripts/mysql.sql' --exclude '/scripts/carga.php' \
  --exclude '/scripts/configurar-servidor.sh' --exclude '*.md' \
  --chown=root:www-data --chmod=D755,F644 "$ORIGEN/" "$DESTINO/"
install -d -m 750 -o www-data -g www-data "$DESTINO/datos"

# 3. Primera vez: instalación por terminal, antes de abrir la web, para que nadie encuentre el asistente libre.
#    Las contraseñas de la demostración están en el README público, así que aquí se ponen otras.
if [ ! -e "$DESTINO/datos/instalacion.json" ]; then
  runuser -u www-data -- php "$DESTINO/scripts/instalar.php" --perfil=distribuidora --entorno=explotacion --demo \
    --empresa="Blush Studio S.L." --nif=B12345674 --direccion="C/ de la Paz 12, 46003 Valencia" --email=hola@blush.test \
    --admin-nombre="Serena Esteve" --admin-email=serena@serenaesteve.com --admin-clave="$(openssl rand -hex 16)"
  CLAVE_ADMIN=$(openssl rand -base64 18 | tr '+/' 'xz')
  # Por la entrada estándar: la contraseña no aparece en la lista de procesos.
  # Se quita también el comercial de ejemplo que crean los datos de demostración.
  printf '%s\n' "$CLAVE_ADMIN" | runuser -u www-data -- php -r '
    $bd = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bd->prepare("UPDATE usuarios SET clave = ? WHERE email = ?")
       ->execute([password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), "serena@serenaesteve.com"]);
    $bd->exec("DELETE FROM usuarios WHERE email LIKE \"%@blush.test\"");
  ' "$DESTINO/datos/erp.sqlite"
  ( umask 077
    { echo "https://$DOMINIO"
      echo "Administración: serena@serenaesteve.com  $CLAVE_ADMIN"
    } > "$ACCESO" )
  echo "Cuenta de administración guardada en $ACCESO"
fi

# 4. Tareas programadas
install -m 644 "$ORIGEN/despliegue/erp.cron" /etc/cron.d/erp

# 5. Apache en el puerto 80 (redirección a HTTPS y verificación de Let's Encrypt)
install -m 644 "$ORIGEN/despliegue/erp.conf" /etc/apache2/sites-available/erp.conf
a2ensite -q erp.conf

# 6. HTTPS, solo cuando el DNS público apunte a este servidor (es lo que comprueba Let's Encrypt)
IP_DOMINIO=$(dig +short A "$DOMINIO" @1.1.1.1 | tail -1)
IPV6_DOMINIO=$(dig +short AAAA "$DOMINIO" @1.1.1.1 | tail -1)
if [ "$IP_DOMINIO" != "$IP_SERVIDOR" ] || [ -n "$IPV6_DOMINIO" ]; then
  apache2ctl -t 2>&1 | tail -1
  systemctl reload apache2
  echo "FALTA EL DNS: $DOMINIO tiene que tener un registro A con $IP_SERVIDOR y ningún AAAA."
  exit 0
fi

apache2ctl -t 2>&1 | tail -1
systemctl reload apache2
if [ ! -e "/etc/letsencrypt/live/$DOMINIO/fullchain.pem" ]; then
  certbot certonly --webroot -w /var/www/acme -d "$DOMINIO" --non-interactive --keep-until-expiring \
    --deploy-hook "systemctl reload apache2"
fi
install -m 644 "$ORIGEN/despliegue/erp-ssl.conf" /etc/apache2/sites-available/erp-ssl.conf
a2ensite -q erp-ssl.conf
apache2ctl -t 2>&1 | tail -1
systemctl reload apache2
sleep 1
echo "Publicado: https://$DOMINIO → $(curl -s -o /dev/null -m 10 --resolve "$DOMINIO:443:$IP_SERVIDOR" -w '%{http_code}' "https://$DOMINIO/")"
