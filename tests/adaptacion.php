<?php
// Pruebas de la v6.0 (RA4 de 0491): adaptación a la empresa, informes a medida, paneles, tokens y CORS (serena | iu)
// e integración con SBD. Se ejecutan con tests/ejecutar.sh después de tests/api.php, contra el mismo servidor.
// Uso directo: php tests/adaptacion.php http://127.0.0.1:8765 [con-sbd]
//
// Todo se prueba en una cuenta de empresa nueva (rol equipo), que es como se usa el ERP publicado.

require __DIR__ . '/marco.php';

$raiz = rtrim($argv[1] ?? 'http://127.0.0.1:8765', '/');
$base = "$raiz/api/api.php";
$conSbd = ($argv[2] ?? '') === 'con-sbd';
$superadas = 0;
$fallidas = [];

$empresa = new Sesion($base);
$otra = new Sesion($base);
$admin = new Sesion($base);
$alta = ['nombre' => 'Lluerna (pruebas)', 'email' => 'ana@lluerna.test', 'clave' => 'clave-de-ana-2026'];
$empresa->datos($empresa->post('crear-cuenta', $alta));
$otra->datos($otra->post('crear-cuenta', ['nombre' => 'Otra empresa', 'email' => 'otra@empresa.test', 'clave' => 'clave-de-otra-2026']));
$admin->datos($admin->entrar('serena@blush.test'));
$ids = [];

// Petición con cabeceras propias y sin cookies; devuelve [código, cabeceras, cuerpo]
function peticion(string $metodo, string $url, array $cabeceras = [], ?array $cuerpo = null): array {
  $c = curl_init($url);
  $respuestaCabeceras = [];
  curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $cabeceras),
    CURLOPT_HEADERFUNCTION => function ($c, $linea) use (&$respuestaCabeceras) {
      if (str_contains($linea, ':')) { [$k, $v] = explode(':', $linea, 2); $respuestaCabeceras[strtolower(trim($k))] = trim($v); }
      return strlen($linea);
    }]);
  if ($cuerpo !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($cuerpo));
  $texto = (string)curl_exec($c);
  return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $respuestaCabeceras, json_decode($texto, true)];
}

echo "\nPersonalización: campos y tablas propias (criterios a y b)\n";

prueba('Un campo propio se crea como columna nueva y aparece en el esquema, la validación y el listado', function () use ($empresa, &$ids) {
  $r = $empresa->datos($empresa->post('personalizar', ['recurso' => 'productos', 'etiqueta' => 'Colección', 'tipo' => 'opcion',
    'opciones' => ['albufera', 'horta'], 'obligatorio' => true, 'lista' => true], ['que' => 'campo']));
  igual('x_coleccion', $r['clave']);
  $esquema = $empresa->datos($empresa->get('esquema'));
  igual('opcion', $esquema['productos']['campos']['x_coleccion']['tipo']);
  // Productos no tiene columnas fijas (se ven todas); en pedidos, que sí las tiene, «lista» añade la columna
  igual(false, isset($esquema['productos']['lista']));
  $empresa->datos($empresa->post('personalizar', ['recurso' => 'pedidos', 'etiqueta' => 'Canal de venta', 'tipo' => 'opcion', 'opciones' => ['comercial', 'online'], 'lista' => true], ['que' => 'campo']));
  igual(['cliente_id', 'lineas', 'fecha', 'estado', 'x_canal_de_venta'], $empresa->datos($empresa->get('esquema'))['pedidos']['lista']);
  $creado = $empresa->datos($empresa->post('productos', ['nombre' => 'Plato llano', 'precio' => 18.5, 'stock' => 10, 'x_coleccion' => 'horta']));
  igual('horta', $creado['x_coleccion']);
  $json = codigo(422, $empresa->post('productos', ['nombre' => 'Taza', 'precio' => 9, 'stock' => 5, 'x_coleccion' => 'marte']));
  igual(true, isset($json['errores']['x_coleccion']));
  $ids['producto'] = $creado['id'];
});
prueba('El tipo «sí o no» guarda verdadero o falso y entiende «sí»', function () use ($empresa, &$ids) {
  $empresa->datos($empresa->post('personalizar', ['recurso' => 'productos', 'etiqueta' => 'Apto para lavavajillas', 'tipo' => 'casilla', 'defecto' => 'sí'], ['que' => 'campo']));
  igual(true, $empresa->datos($empresa->get('productos', ['id' => $ids['producto']]))['x_apto_para_lavavajillas'], 'los registros que ya existían toman el valor por defecto');
  $p = $empresa->datos($empresa->put('productos', $ids['producto'], ['nombre' => 'Plato llano', 'precio' => 18.5, 'stock' => 10, 'x_coleccion' => 'horta', 'x_apto_para_lavavajillas' => 'no']));
  igual(false, $p['x_apto_para_lavavajillas']);
});
prueba('Una tabla propia tiene menú, permisos, relaciones y CRUD como las del ERP', function () use ($empresa, &$ids) {
  $r = $empresa->datos($empresa->post('personalizar', ['titulo' => 'Encargos', 'singular' => 'encargo', 'icono' => 'encargo', 'campos' => [
    ['etiqueta' => 'Título', 'tipo' => 'texto', 'obligatorio' => true], ['etiqueta' => 'Cliente', 'tipo' => 'relacion', 'tabla' => 'clientes', 'obligatorio' => true],
    ['etiqueta' => 'Producto', 'tipo' => 'relacion', 'tabla' => 'productos'], ['etiqueta' => 'Cantidad', 'tipo' => 'entero', 'minimo' => 1],
    ['etiqueta' => 'Precio pactado', 'tipo' => 'moneda'],
    ['etiqueta' => 'Fase', 'tipo' => 'opcion', 'opciones' => ['presupuesto', 'aprobado', 'entregado', 'cancelado'], 'obligatorio' => true],
    ['etiqueta' => 'Entregado el', 'tipo' => 'fecha'], ['etiqueta' => 'Pedido', 'tipo' => 'relacion', 'tabla' => 'pedidos'],
  ]], ['que' => 'tabla']));
  igual('x_encargos', $r['clave']);
  igual(['titulo', 'cliente_id', 'producto_id', 'cantidad', 'precio_pactado', 'fase', 'entregado_el', 'pedido_id'], $r['campos']);
  igual(true, in_array('x_encargos', array_column($empresa->datos($empresa->get('menu')), 'id'), true));
  igual(['ver', 'crear', 'editar', 'borrar'], $empresa->datos($empresa->get('sesion'))['permisos']['x_encargos']);
  $ids['cliente'] = $empresa->datos($empresa->post('clientes', ['nombre' => 'Arrossos Sequiol', 'estado' => 'activo']))['id'];
  $encargo = $empresa->datos($empresa->post('x_encargos', ['titulo' => 'Platos con logo', 'cliente_id' => $ids['cliente'], 'fase' => 'presupuesto']));
  igual('Arrossos Sequiol', $encargo['cliente'], 'la relación muestra el nombre');
  codigo(422, $empresa->post('x_encargos', ['titulo' => 'Sin cliente', 'fase' => 'presupuesto']));
  $ids['encargo'] = $encargo['id'];
});
prueba('Lo adaptado por una empresa no existe para las demás ni para el ERP principal', function () use ($otra, $admin) {
  codigo(404, $otra->get('x_encargos'));
  igual(false, isset($otra->datos($otra->get('esquema'))['productos']['campos']['x_coleccion']));
  igual(false, isset($admin->datos($admin->get('esquema'))['x_encargos']));
});
prueba('Los campos del ERP no se pueden borrar; un tipo no se puede cambiar', function () use ($empresa) {
  $resumen = $empresa->datos($empresa->get('personalizar'));
  $campo = array_values(array_filter(array_column($resumen['recursos'], null, 'id')['productos']['campos'], fn($c) => $c['clave'] === 'x_coleccion'))[0];
  $json = codigo(422, $empresa->pedir('PUT', 'personalizar', ['que' => 'campo', 'id' => $campo['personalizacion_id']], ['etiqueta' => 'Colección', 'tipo' => 'texto']));
  igual(true, isset($json['errores']['tipo']));
});

echo "\nFormularios, procesos y vistas (criterios b y d)\n";

prueba('El diseño del formulario cambia nombres, orden, secciones, ayudas y columnas', function () use ($empresa) {
  $empresa->datos($empresa->pedir('PUT', 'personalizar', ['que' => 'formulario', 'tabla' => 'clientes'], [
    'etiquetas' => ['nombre' => 'Nombre comercial'], 'ayudas' => ['nif' => 'Con su letra'], 'orden' => ['nombre', 'empresa'],
    'secciones' => [['titulo' => 'Contacto', 'campos' => ['email', 'telefono']]], 'columnas' => ['nombre', 'ciudad'], 'ocultos' => ['iban']]));
  $c = $empresa->datos($empresa->get('esquema'))['clientes'];
  igual('Nombre comercial', $c['campos']['nombre']['etiqueta']);
  igual(['nombre', 'empresa'], array_slice(array_keys($c['campos']), 0, 2));
  igual('Contacto', $c['secciones'][0]['titulo']);
  igual(['nombre', 'ciudad'], $c['lista']);
  igual(true, $c['campos']['iban']['oculto_formulario']);
});
prueba('No se puede ocultar un campo obligatorio sin valor por defecto', function () use ($empresa) {
  $json = codigo(422, $empresa->pedir('PUT', 'personalizar', ['que' => 'formulario', 'tabla' => 'productos'], ['ocultos' => ['precio']]));
  igual(true, isset($json['errores']['ocultos.precio']));
});
prueba('Un proceso con un estado al que no se llega se rechaza', function () use ($empresa) {
  $json = codigo(422, $empresa->pedir('PUT', 'personalizar', ['que' => 'flujo', 'tabla' => 'x_encargos'], ['campo' => 'fase', 'transiciones' => ['presupuesto' => ['aprobado']]]));
  igual(true, str_contains($json['errores']['transiciones'], 'entregado'));
});
prueba('El proceso no deja saltarse pasos y pide los datos de cada paso', function () use ($empresa, &$ids) {
  $empresa->datos($empresa->pedir('PUT', 'personalizar', ['que' => 'flujo', 'tabla' => 'x_encargos'], [
    'campo' => 'fase', 'nombre' => 'Encargo a medida',
    'transiciones' => ['presupuesto' => ['aprobado', 'cancelado'], 'aprobado' => ['entregado', 'cancelado']],
    'requisitos' => ['aprobado' => ['producto_id', 'cantidad', 'precio_pactado'], 'entregado' => ['entregado_el']],
    'acciones' => ['entregado' => ['tipo' => 'crear_pedido', 'cliente' => 'cliente_id', 'producto' => 'producto_id', 'cantidad' => 'cantidad', 'precio' => 'precio_pactado', 'guardar_en' => 'pedido_id']]]));
  $cuerpo = ['titulo' => 'Platos con logo', 'cliente_id' => $ids['cliente']];
  $json = codigo(422, $empresa->put('x_encargos', $ids['encargo'], $cuerpo + ['fase' => 'entregado']));
  igual(true, str_contains($json['errores']['fase'], 'solo se puede pasar a'));
  $json = codigo(422, $empresa->put('x_encargos', $ids['encargo'], $cuerpo + ['fase' => 'aprobado']));
  igual(['producto_id', 'cantidad', 'precio_pactado'], array_keys($json['errores']));
  codigo(422, $empresa->post('x_encargos', $cuerpo + ['fase' => 'aprobado']));   // un registro nuevo empieza en el paso inicial
});
prueba('Al llegar a «entregado», el ERP crea solo el pedido, con el precio pactado y reservando stock', function () use ($empresa, &$ids) {
  $cuerpo = ['titulo' => 'Platos con logo', 'cliente_id' => $ids['cliente'], 'producto_id' => $ids['producto'], 'cantidad' => 6, 'precio_pactado' => 24.1];
  $empresa->datos($empresa->put('x_encargos', $ids['encargo'], $cuerpo + ['fase' => 'aprobado']));
  $r = $empresa->datos($empresa->put('x_encargos', $ids['encargo'], $cuerpo + ['fase' => 'entregado', 'entregado_el' => date('Y-m-d')]));
  igual(true, str_contains($r['_automatico']['mensaje'], 'pedido'));
  $pedido = $empresa->datos($empresa->get('pedidos', ['id' => $r['pedido_id']]));
  igual([24.1, 6], [$pedido['lineas'][0]['precio'], $pedido['lineas'][0]['cantidad']]);
  igual(4, $empresa->datos($empresa->get('productos', ['id' => $ids['producto']]))['stock']);
  codigo(422, $empresa->put('x_encargos', $ids['encargo'], $cuerpo + ['fase' => 'presupuesto']));   // el último paso ya no se cambia
});
prueba('«Sumar al stock»: lo fabricado entra en el almacén al llegar al paso', function () use ($empresa, &$ids) {
  $empresa->datos($empresa->post('personalizar', ['titulo' => 'Lotes', 'singular' => 'lote', 'icono' => 'horno', 'campos' => [
    ['etiqueta' => 'Código', 'tipo' => 'texto', 'obligatorio' => true], ['etiqueta' => 'Pieza', 'tipo' => 'relacion', 'tabla' => 'productos', 'obligatorio' => true],
    ['etiqueta' => 'Piezas buenas', 'tipo' => 'entero'], ['etiqueta' => 'Fase', 'tipo' => 'opcion', 'opciones' => ['torneado', 'en almacén'], 'obligatorio' => true]]], ['que' => 'tabla']));
  $empresa->datos($empresa->pedir('PUT', 'personalizar', ['que' => 'flujo', 'tabla' => 'x_lotes'], ['campo' => 'fase', 'transiciones' => ['torneado' => ['en almacén']],
    'requisitos' => ['en almacén' => ['piezas_buenas']], 'acciones' => ['en almacén' => ['tipo' => 'sumar_stock', 'producto' => 'pieza_id', 'cantidad' => 'piezas_buenas']]]));
  $lote = $empresa->datos($empresa->post('x_lotes', ['codigo' => 'L-1', 'pieza_id' => $ids['producto'], 'fase' => 'torneado']));
  $r = $empresa->datos($empresa->put('x_lotes', $lote['id'], ['codigo' => 'L-1', 'pieza_id' => $ids['producto'], 'piezas_buenas' => 30, 'fase' => 'en almacén']));
  igual(true, str_contains($r['_automatico']['mensaje'], '30 uds.'));
  igual(34, $empresa->datos($empresa->get('productos', ['id' => $ids['producto']]))['stock']);
});
prueba('Una vista se crea en la base de datos (CREATE VIEW) y se consulta y exporta', function () use ($empresa, &$ids) {
  $r = $empresa->datos($empresa->post('personalizar', ['titulo' => 'Encargos entregados', 'consulta' => ['recurso' => 'x_encargos',
    'columnas' => ['titulo', 'cliente', 'cantidad'], 'filtros' => [['campo' => 'fase', 'operador' => 'igual', 'valor' => 'entregado']]]], ['que' => 'vista']));
  igual('v_encargos_entregados', $r['clave']);
  igual(true, str_starts_with($r['sql'], 'CREATE VIEW v_encargos_entregados AS SELECT'));
  $datos = $empresa->datos($empresa->get('vistas', ['vista' => 'v_encargos_entregados']));
  igual([['titulo' => 'Platos con logo', 'cliente' => 'Arrossos Sequiol', 'cantidad' => 6]], $datos['filas']);
  [$codigo, $csv] = $empresa->get('vistas', ['vista' => 'v_encargos_entregados', 'formato' => 'csv']);
  igual(true, $codigo === 200 && str_contains($csv, 'Arrossos Sequiol'));
  $ids['vista'] = $r['id'];
});
prueba('Al borrar un campo, sus datos se van, las vistas que lo usan se quitan con aviso y el formulario se limpia', function () use ($empresa) {
  $resumen = $empresa->datos($empresa->get('personalizar'));
  $cantidad = array_values(array_filter(array_column($resumen['recursos'], null, 'id')['x_encargos']['campos'], fn($c) => $c['clave'] === 'cantidad'))[0];
  codigo(409, $empresa->pedir('DELETE', 'personalizar', ['que' => 'campo', 'id' => $cantidad['personalizacion_id']]));   // el proceso lo usa
  $empresa->datos($empresa->pedir('DELETE', 'personalizar', ['que' => 'flujo', 'tabla' => 'x_encargos']));
  $r = $empresa->datos($empresa->pedir('DELETE', 'personalizar', ['que' => 'campo', 'id' => $cantidad['personalizacion_id']]));
  igual(1, count($r['avisos']));
  igual([], $empresa->datos($empresa->get('vistas')));
  igual(false, array_key_exists('cantidad', $empresa->datos($empresa->get('x_encargos', ['id' => 1]))));
});
prueba('El paquete de personalización se exporta y se aplica en otra empresa', function () use ($empresa, $otra) {
  $paquete = $empresa->datos($empresa->get('personalizar', ['que' => 'exportar']));
  igual(true, count($paquete['personalizaciones']) >= 10);
  $r = $otra->datos($otra->post('personalizar', $paquete, ['que' => 'importar']));
  igual(true, in_array('Tabla Encargos', $r['aplicados'], true));
  igual(true, isset($otra->datos($otra->get('esquema'))['productos']['campos']['x_coleccion']));
  igual('Nombre comercial', $otra->datos($otra->get('esquema'))['clientes']['campos']['nombre']['etiqueta']);
});

echo "\nConsultas, informes a medida y paneles (criterios c, e y f)\n";

prueba('Una consulta guardada pregunta su dato en cada ejecución', function () use ($empresa) {
  $empresa->datos($empresa->post('clientes', ['nombre' => 'Hotel Vora Mar', 'ciudad' => 'Dénia', 'estado' => 'activo']));
  $id = $empresa->datos($empresa->post('consultas', ['nombre' => 'Clientes de una ciudad', 'tipo' => 'constructor', 'definicion' => [
    'recurso' => 'clientes', 'columnas' => ['nombre', 'ciudad'], 'filtros' => [['campo' => 'ciudad', 'operador' => 'igual', 'preguntar' => true, 'pregunta' => 'Ciudad']]]]))['id'];
  $guardada = array_values(array_filter($empresa->datos($empresa->get('consultas'))['guardadas'], fn($c) => $c['id'] === $id))[0];
  igual([['indice' => 0, 'etiqueta' => 'Ciudad', 'tipo' => 'texto', 'operador' => 'igual']], $guardada['preguntas']);
  $json = codigo(422, $empresa->get('consultas', ['guardada' => $id]));
  igual(true, isset($json['errores']['parametros.0']));
  igual([['nombre' => 'Hotel Vora Mar', 'ciudad' => 'Dénia']], $empresa->datos($empresa->get('consultas', ['guardada' => $id, 'p0' => 'Dénia']))['filas']);
});
prueba('Un informe a medida agrupa con subtotales, pregunta el periodo y se exporta a Excel', function () use ($empresa, &$ids) {
  $d = $empresa->datos($empresa->post('disenos', ['nombre' => 'Ventas por cliente', 'origen' => ['tipo' => 'recurso', 'id' => 'pedidos'],
    'columnas' => [['clave' => 'id'], ['clave' => 'total', 'etiqueta' => 'Importe', 'total' => true]], 'agrupar' => 'cliente', 'periodo' => 'fecha',
    'grafico' => ['tipo' => 'barras', 'valor' => 'total'], 'aspecto' => ['logo' => true, 'numerar' => true]]));
  $r = $empresa->datos($empresa->get('disenos', ['id' => $d['id'], 'datos' => 1, 'desde' => date('Y-01-01'), 'hasta' => date('Y-12-31')]));
  igual('Arrossos Sequiol', $r['grupos'][0]['valor']);
  igual(144.6, $r['grupos'][0]['subtotales']['total']);
  igual(144.6, $r['totales']['total']);
  igual('Importe', $r['columnas'][1]['etiqueta']);
  igual(1, count($r['grafico']['filas']));
  [$codigo, $xlsx] = $empresa->get('disenos', ['id' => $d['id'], 'datos' => 1, 'formato' => 'xlsx']);
  igual(true, $codigo === 200 && str_starts_with($xlsx, 'PK'), 'es un .xlsx (zip)');
  $json = codigo(422, $empresa->post('disenos', ['nombre' => 'Mal', 'origen' => ['tipo' => 'recurso', 'id' => 'pedidos'], 'columnas' => [['clave' => 'id']], 'grafico' => ['tipo' => 'barras', 'valor' => 'id']]));
  igual(true, isset($json['errores']['grafico']));
});
prueba('Un panel calcula cada pieza por separado: si una falla, las demás se ven', function () use ($empresa) {
  $p = $empresa->datos($empresa->post('paneles', ['nombre' => 'Dirección', 'widgets' => [
    ['fuente' => 'indicador', 'titulo' => 'Ventas del mes', 'parametros' => ['indicador' => 'ventas', 'periodo' => 'mes']],
    ['fuente' => 'reparto', 'titulo' => 'Encargos por fase', 'parametros' => ['recurso' => 'x_encargos', 'campo' => 'fase']],
    ['fuente' => 'lista', 'titulo' => 'Últimos encargos', 'parametros' => ['recurso' => 'x_encargos']],
    ['fuente' => 'vista', 'titulo' => 'Una vista borrada', 'parametros' => ['vista' => 'v_no_existe']],
  ]]));
  igual(['cifra', 'anillo', 'lista', 'tabla'], array_column($p['widgets'], 'presentacion'), 'cada fuente con su forma por defecto');
  $datos = $empresa->datos($empresa->get('paneles', ['id' => $p['id'], 'datos' => 1]))['widgets'];
  igual(144.6, $datos[0]['datos']['valor']);
  igual(1, array_column($datos[1]['datos']['filas'], 'valor', 'etiqueta')['entregado']);
  igual('Platos con logo', $datos[2]['datos']['filas'][0]['titulo']);
  igual('Esa vista no existe', $datos[3]['error']);
});

echo "\nOtras aplicaciones: tokens y CORS (serena | iu, criterio j)\n";

$token = null;
prueba('serena | iu entra con el email y la contraseña y recibe un token (se guarda su huella)', function () use ($base, $alta, &$token) {
  [$codigo, $cabeceras, $json] = peticion('POST', "$base?recurso=token", ['Origin: https://iu.serenaesteve.com'], ['email' => $alta['email'], 'clave' => $alta['clave'], 'aplicacion' => 'serena-iu']);
  igual(201, $codigo);
  igual('https://iu.serenaesteve.com', $cabeceras['access-control-allow-origin'] ?? null);
  igual(1, preg_match('/^blush_t_[a-f0-9]{48}$/', $json['datos']['token']));
  $token = $json['datos']['token'];
  [$codigo] = peticion('POST', "$base?recurso=token", [], ['email' => $alta['email'], 'clave' => 'mala', 'aplicacion' => 'serena-iu']);
  igual(401, $codigo);
});
prueba('Con el token trabaja en la base de su empresa, sin cookies ni cabecera X-Blush', function () use ($base, &$token) {
  [$codigo, , $json] = peticion('GET', "$base?recurso=sesion", ["Authorization: Bearer $token"]);
  igual([200, 'equipo', true], [$codigo, $json['datos']['usuario']['rol'], $json['datos']['token']]);
  [, , $json] = peticion('GET', "$base?recurso=x_encargos", ["Authorization: Bearer $token"]);
  igual('Platos con logo', $json['datos'][0]['titulo']);
  [$codigo] = peticion('POST', "$base?recurso=clientes", ["Authorization: Bearer $token"], ['nombre' => 'Desde serena | iu', 'estado' => 'potencial']);
  igual(201, $codigo);
});
prueba('El navegador pregunta antes (OPTIONS) y solo las webs de la lista reciben permiso CORS', function () use ($base) {
  [$codigo, $cabeceras] = peticion('OPTIONS', "$base?recurso=clientes", ['Origin: https://iu.serenaesteve.com', 'Access-Control-Request-Method: PUT']);
  igual([204, true], [$codigo, str_contains($cabeceras['access-control-allow-headers'] ?? '', 'Authorization')]);
  [, $cabeceras] = peticion('OPTIONS', "$base?recurso=clientes", ['Origin: https://malvada.example']);
  igual(false, isset($cabeceras['access-control-allow-origin']));
});
prueba('La persona ve sus aplicaciones conectadas y puede cerrarlas; un token cerrado deja de valer', function () use ($base, $empresa, &$token) {
  $conexiones = $empresa->datos($empresa->get('tokens'));
  igual('serena | iu', $conexiones[0]['aplicacion']);
  igual('iu.serenaesteve.com', $conexiones[0]['origen']);
  $empresa->datos($empresa->delete('tokens', $conexiones[0]['id']));
  [$codigo] = peticion('GET', "$base?recurso=clientes", ["Authorization: Bearer $token"]);
  igual(401, $codigo);
  [$codigo] = peticion('GET', "$base?recurso=clientes", ['Authorization: Bearer blush_t_' . str_repeat('0', 48)]);
  igual(401, $codigo);
});

if ($conSbd) {
  echo "\nIntegración con SBD: sincronizar y procedimientos almacenados (criterios g y j)\n";

  prueba('La sincronización crea en SBD las tablas (también las propias) y copia los datos', function () use ($empresa) {
    $r = $empresa->datos($empresa->post('integraciones', [], ['accion' => 'sincronizar']));
    igual(true, in_array('tabla x_encargos creada', $r['estructura'], true));
    igual(1, $r['filas']['x_encargos']);
    $estado = $empresa->datos($empresa->get('integraciones'));
    igual(true, $estado['sbd']['conectada']);
    igual('ok', $estado['sbd']['sincronizaciones'][0]['estado']);
  });
  prueba('Un campo propio nuevo llega a SBD en la siguiente sincronización', function () use ($empresa) {
    $empresa->datos($empresa->post('personalizar', ['recurso' => 'clientes', 'etiqueta' => 'Canal', 'tipo' => 'opcion', 'opciones' => ['restaurante', 'hotel']], ['que' => 'campo']));
    $r = $empresa->datos($empresa->post('integraciones', [], ['accion' => 'sincronizar']));
    igual(true, in_array('columna clientes.x_canal añadida', $r['estructura'], true));
  });
  prueba('Se instalan los procedimientos del ERP y se ejecutan en SBD con sus parámetros', function () use ($empresa) {
    $r = $empresa->datos($empresa->post('integraciones', [], ['accion' => 'instalar']));
    igual(true, in_array('procedimiento cerrar_mes', $r['instalados'], true));
    $v = $empresa->datos($empresa->post('integraciones', ['nombre' => 'ventas_por_cliente', 'valores' => [date('Y-01-01'), date('Y-12-31')]], ['accion' => 'ejecutar']));
    igual([['cliente' => 'Arrossos Sequiol', 'pedidos' => 1, 'importe' => 144.6]], $v['filas']);
    igual('moneda', $v['columnas'][2]['tipo']);
    $json = codigo(422, $empresa->post('integraciones', ['nombre' => 'ventas_por_cliente', 'valores' => []], ['accion' => 'ejecutar']));
    igual(true, isset($json['errores']['valores.0']));
  });
  prueba('Adaptar un procedimiento: SBD lo prueba antes y, si tiene un error, el anterior sigue igual', function () use ($empresa) {
    $json = codigo(422, $empresa->post('integraciones', ['codigo' => "crear procedimiento ventas_por_cliente(desde, hasta) {\n  buscar pedidos donde fecha entre :desde y\n}", 'motivo' => 'Prueba con error'], ['accion' => 'adaptar']));
    igual(true, str_contains($json['errores']['codigo'], 'línea'));
    $v = $empresa->datos($empresa->post('integraciones', ['nombre' => 'ventas_por_cliente', 'valores' => [date('Y-01-01'), date('Y-12-31')]], ['accion' => 'ejecutar']));
    igual(1, count($v['filas']), 'el procedimiento de antes sigue funcionando');
    $empresa->datos($empresa->post('integraciones', ['codigo' => "crear procedimiento ventas_por_cliente(desde, hasta) {\n  buscar pedidos donde fecha entre :desde y :hasta mostrar id, estado\n}",
      'motivo' => 'Solo los pedidos, sin importes'], ['accion' => 'adaptar']));
    $versiones = $empresa->datos($empresa->get('integraciones', ['versiones' => 'ventas_por_cliente']));
    igual(['Solo los pedidos, sin importes', 'Procedimientos del ERP v' . (require __DIR__ . '/../api/config.php')['app']['version']], array_column($versiones, 'motivo'));
    $json = codigo(422, $empresa->post('integraciones', ['codigo' => "crear procedimiento x(a) {\n  crear tabla t { id entero }\n}", 'motivo' => 'No'], ['accion' => 'adaptar']));
    igual(true, isset($json['errores']['codigo']));
  });
  prueba('La consola de SBD solo lee', function () use ($empresa) {
    $r = $empresa->datos($empresa->post('integraciones', ['orden' => 'buscar x_encargos mostrar titulo'], ['accion' => 'consultar']));
    igual([['Platos con logo']], $r['filas']);
    codigo(422, $empresa->post('integraciones', ['orden' => 'vaciar clientes'], ['accion' => 'consultar']));
    codigo(422, $empresa->post('integraciones', ['orden' => 'buscar clientes; vaciar clientes'], ['accion' => 'consultar']));
  });
  prueba('Una empresa sin SBD conectado no puede llegar a la de otra', function () use ($otra) {
    igual(false, $otra->datos($otra->get('integraciones'))['sbd']['configurada']);
    codigo(409, $otra->post('integraciones', [], ['accion' => 'sincronizar']));
  });
} else {
  echo "\n(Sin SBD: se omiten las pruebas de la integración. tests/ejecutar.sh las lanza si encuentra SBD en \$SBD_RAIZ)\n";
}

resumen();
