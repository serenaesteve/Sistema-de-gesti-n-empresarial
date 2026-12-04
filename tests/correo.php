<?php
// Pruebas de la recuperación de contraseña por correo (v6.1), contra un SMTP falso (tests/smtp_falso.php).
// Las lanza tests/ejecutar.sh. Uso: php tests/correo.php URL carpeta-de-correos ruta-sqlite ruta-correo.json

require __DIR__ . '/marco.php';

[, $raiz, $carpeta, $sqlite, $rutaCorreo] = $argv;
$base = rtrim($raiz, '/') . '/api/api.php';
$superadas = 0;
$fallidas = [];

$bd = new PDO("sqlite:$sqlite");
$bd->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$admin = new Sesion($base);
$admin->datos($admin->entrar('serena@blush.test'));
$anonima = new Sesion($base);

// Correos recibidos por una dirección, del más antiguo al más nuevo
$correos = function (string $para) use ($carpeta): array {
  $lista = array_map(fn($f) => json_decode(file_get_contents($f), true), glob("$carpeta/*.json"));
  return array_values(array_filter($lista, fn($c) => in_array($para, $c['para'], true)));
};
$ultimo = fn(string $para) => array_slice($correos($para), -1)[0] ?? null;
$tokenDe = function (array $correo): string {
  preg_match('~#/restablecer\?t=([0-9a-f]+)~', $correo['texto'], $m) or throw new Exception('El correo no trae enlace: ' . $correo['texto']);
  return $m[1];
};
$sinLimite = fn() => $bd->exec('DELETE FROM altas_cuenta');
$alta = ['nombre' => 'Olga Olvidadiza', 'email' => 'olga@empresa.test', 'clave' => 'clave-de-olga'];
$olga = new Sesion($base);
$olga->datos($olga->post('crear-cuenta', $alta));
$olga->datos($olga->post('clientes', ['nombre' => 'Cliente de Olga']));
$token = '';

echo "\nRecuperar la contraseña\n";

prueba('El ERP anuncia que tiene correo', function () use ($anonima) {
  igual(true, $anonima->datos($anonima->get('estado'))['correo']);
});
prueba('Con un email que no existe se responde igual, tarda lo mismo y no se envía nada', function () use ($anonima, $correos) {
  $inicio = microtime(true);
  igual(true, codigo(200, $anonima->post('recuperar-clave', ['email' => 'nadie@empresa.test']))['datos']['enviado']);
  igual(true, microtime(true) - $inicio >= 2.0, 'la espera iguala los tiempos');
  igual([], $correos('nadie@empresa.test'));
});
prueba('Un email mal escrito se avisa; el campo trampa no envía nada', function () use ($anonima, $correos, $alta) {
  codigo(422, $anonima->post('recuperar-clave', ['email' => "a@b.test\r\nBcc: x@y.test"]));
  codigo(200, $anonima->post('recuperar-clave', ['email' => $alta['email'], 'web' => 'http://robot.test']));
  igual([], $correos($alta['email']));
});
prueba('Con un email que existe llega un enlace con la dirección configurada; en la base de datos solo está su huella', function () use ($anonima, $correos, $tokenDe, $alta, $bd, &$token) {
  codigo(200, $anonima->post('recuperar-clave', ['email' => 'OLGA@empresa.test']));
  $recibidos = $correos($alta['email']);
  igual(1, count($recibidos));
  igual(true, str_contains($recibidos[0]['texto'], 'http://erp.prueba.test/#/restablecer?t='), 'no usa la cabecera Host');
  $token = $tokenDe($recibidos[0]);
  $guardados = $bd->query('SELECT hash FROM tokens_correo')->fetchAll(PDO::FETCH_COLUMN);
  igual([hash('sha256', $token)], $guardados);
});
prueba('Pedirlo otra vez enseguida no manda otro correo (nadie puede llenar un buzón ajeno)', function () use ($anonima, $correos, $alta) {
  codigo(200, $anonima->post('recuperar-clave', ['email' => $alta['email']]));
  igual(1, count($correos($alta['email'])));
});
prueba('La contraseña nueva se valida sin gastar el enlace', function () use ($anonima, &$token) {
  codigo(422, $anonima->post('restablecer-clave', ['token' => $token, 'clave' => 'corta']));
  codigo(422, $anonima->post('restablecer-clave', ['token' => $token, 'clave' => ' con espacios ']));
  codigo(410, $anonima->post('restablecer-clave', ['token' => str_repeat('a', 64), 'clave' => 'clave-nueva-olga']));
  codigo(410, $anonima->post('restablecer-clave', ['token' => ['a'], 'clave' => 'clave-nueva-olga']));
});
prueba('Al cambiarla: vale la nueva, no la antigua, se cierran sesiones y aplicaciones, se avisa y sus datos siguen', function () use ($base, $anonima, $olga, $alta, $correos, $ultimo, &$token) {
  $app = $olga->datos((new Sesion($base))->post('token', ['aplicacion' => 'pruebas', 'email' => $alta['email'], 'clave' => $alta['clave']]))['token'];
  codigo(200, (new Sesion($base, ["Authorization: Bearer $app"]))->get('clientes'));
  sleep(1);
  codigo(200, $anonima->post('restablecer-clave', ['token' => $token, 'clave' => 'clave-nueva-olga']));
  codigo(401, $olga->get('clientes'));
  codigo(401, (new Sesion($base, ["Authorization: Bearer $app"]))->get('clientes'));
  codigo(401, (new Sesion($base))->entrar($alta['email'], $alta['clave']));
  $nueva = new Sesion($base);
  $nueva->datos($nueva->entrar($alta['email'], 'clave-nueva-olga'));
  igual(['Cliente de Olga'], array_column($nueva->datos($nueva->get('clientes')), 'nombre'));
  igual(true, str_contains($ultimo($alta['email'])['texto'], 'ha cambiado'));
});
prueba('El enlace solo sirve una vez', function () use ($anonima, &$token) {
  codigo(410, $anonima->post('restablecer-clave', ['token' => $token, 'clave' => 'otra-clave-mas']));
});
prueba('Un enlace caducado no sirve', function () use ($anonima, $alta, $ultimo, $tokenDe, $bd, $sinLimite) {
  $sinLimite();
  $bd->exec('DELETE FROM tokens_correo');
  $anonima->post('recuperar-clave', ['email' => $alta['email']]);
  $bd->exec("UPDATE tokens_correo SET caduca = '2020-01-01 00:00:00'");
  codigo(410, $anonima->post('restablecer-clave', ['token' => $tokenDe($ultimo($alta['email'])), 'clave' => 'otra-clave-mas']));
});
prueba('Una cuenta sin acceso (pendiente) no recibe enlaces', function () use ($anonima, $admin, $correos, $bd, $sinLimite) {
  $sinLimite();
  $admin->datos($admin->post('usuarios', ['nombre' => 'Sin Acceso', 'email' => 'sinacceso@empresa.test', 'clave' => 'clave-sin-acceso', 'rol' => 'pendiente']));
  codigo(200, $anonima->post('recuperar-clave', ['email' => 'sinacceso@empresa.test']));
  igual([], $correos('sinacceso@empresa.test'));
});
prueba('La consola SQL no puede leer los enlaces', function () use ($admin) {
  codigo(422, $admin->get('consultas', ['sql' => 'SELECT * FROM tokens_correo']));
});

echo "\nCuando el correo falla\n";

prueba('Con la contraseña del buzón mal, quien pide no nota nada y administración ve una incidencia', function () use ($anonima, $admin, $rutaCorreo, $correos, $bd, $sinLimite) {
  $sinLimite();
  $bd->exec('DELETE FROM tokens_correo');
  $bien = file_get_contents($rutaCorreo);
  file_put_contents($rutaCorreo, json_encode(['clave' => 'mala'] + json_decode($bien, true)));
  try {
    codigo(200, $anonima->post('recuperar-clave', ['email' => 'serena@blush.test']));
  } finally {
    file_put_contents($rutaCorreo, $bien);
  }
  igual([], $correos('serena@blush.test'));
  $falla = array_values(array_filter($admin->datos($admin->get('incidencias')), fn($i) => $i['titulo'] === 'Falla el envío de correos'));
  igual(1, count($falla));
  igual(false, str_contains($falla[0]['descripcion'], 'mala'), 'la contraseña no aparece en la incidencia');
});
prueba('El cifrado no se puede saltar: si el servidor no lo ofrece, no se envía nada', function () use ($anonima, $rutaCorreo, $correos, $bd, $sinLimite) {
  $sinLimite();
  $bd->exec('DELETE FROM tokens_correo');
  $bien = file_get_contents($rutaCorreo);
  $configuracion = json_decode($bien, true);
  unset($configuracion['cifrado']);
  file_put_contents($rutaCorreo, json_encode($configuracion));
  try {
    codigo(200, $anonima->post('recuperar-clave', ['email' => 'serena@blush.test']));
  } finally {
    file_put_contents($rutaCorreo, $bien);
  }
  igual([], $correos('serena@blush.test'));
});
prueba('El diagnóstico del sistema muestra el correo, sin la contraseña', function () use ($admin) {
  $comprobaciones = $admin->datos($admin->get('sistema'))['comprobaciones'];
  igual('ok', array_values(array_filter($comprobaciones, fn($c) => $c['nombre'] === 'Correo saliente'))[0]['estado']);
  igual(false, str_contains(json_encode($comprobaciones), 'clave-correcta'));
});

$sinLimite();
$bd->exec('DELETE FROM tokens_correo');
resumen();
