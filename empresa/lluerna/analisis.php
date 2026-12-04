<?php
// Consultas guardadas, informes a medida y paneles de control de Lluerna Ceràmica (empresa ficticia).
// Lo usa cargar.php. Cada pieza pasa por la misma validación que en la pantalla (validarDiseno, validarPanel…).

function cargarAnalisis(PDO $pdo, array $esquema, array $usuario): array {
  $hoy = date('Y-m-d');
  $conSbd = configSbd() !== null;

  // ---------- Consultas guardadas (criterio c): las que preguntan un dato cada vez ----------
  $consultas = [
    'Clientes de un canal' => ['recurso' => 'clientes', 'columnas' => ['empresa', 'nombre', 'ciudad', 'telefono', 'x_condiciones_pago'], 'orden' => 'empresa', 'dir' => 'asc',
      'filtros' => [['campo' => 'x_canal', 'operador' => 'igual', 'valor' => 'restaurante', 'preguntar' => true, 'pregunta' => 'Canal (restaurante, hotel, tienda, distribuidor o particular)']]],
    'Pedidos de un cliente desde una fecha' => ['recurso' => 'pedidos', 'columnas' => ['id', 'fecha', 'estado', 'x_canal_venta', 'total', 'factura'],
      'filtros' => [['campo' => 'cliente', 'operador' => 'contiene', 'valor' => '', 'preguntar' => true, 'pregunta' => 'Cliente o parte de su nombre'],
                    ['campo' => 'fecha', 'operador' => 'mayor_igual', 'valor' => '', 'preguntar' => true, 'pregunta' => 'Desde la fecha']]],
    'Lotes de una pieza' => ['recurso' => 'x_lotes_de_produccion', 'columnas' => ['codigo', 'fase', 'piezas', 'piezas_buenas', 'mermas', 'horno', 'fecha_fin'], 'orden' => 'codigo', 'dir' => 'desc',
      'filtros' => [['campo' => 'producto', 'operador' => 'contiene', 'valor' => '', 'preguntar' => true, 'pregunta' => 'Pieza (por ejemplo, «Plato llano»)']]],
    'Ventas de cada mes por canal de venta' => ['recurso' => 'pedidos', 'agrupar' => 'fecha__mes', 'cruzar' => 'x_canal_venta', 'agregacion' => 'suma', 'sobre' => 'total',
      'filtros' => [['campo' => 'estado', 'operador' => 'distinto', 'valor' => 'cancelado']]],
    'Piezas con poco stock' => ['recurso' => 'productos', 'columnas' => ['nombre', 'x_coleccion', 'stock', 'x_plazo_fabricacion'], 'orden' => 'stock', 'dir' => 'asc',
      'filtros' => [['campo' => 'stock', 'operador' => 'menor', 'valor' => '25'], ['campo' => 'x_coleccion', 'operador' => 'distinto', 'valor' => 'complementos']]],
  ];
  foreach ($consultas as $nombre => $definicion) {
    construirConsulta($esquema, $usuario, $definicion + ['parametros' => array_fill(0, 3, 'x')]);   // comprueba que es válida
    guardarConsulta($pdo, $usuario, ['nombre' => $nombre, 'tipo' => 'constructor', 'definicion' => $definicion]);
  }
  $idConsulta = fn(string $nombre) => (int)$pdo->query('SELECT id FROM consultas WHERE nombre = ' . $pdo->quote($nombre))->fetchColumn();

  // ---------- Informes a medida (criterio e) ----------
  $mermas = columnasOrigen($pdo, $esquema, $usuario, ['tipo' => 'vista', 'id' => 'v_mermas_por_horno']);
  $informes = [
    ['nombre' => 'Hoja de producción del taller', 'subtitulo' => 'Lotes que están en el torno, secándose o en el horno',
      'origen' => ['tipo' => 'recurso', 'id' => 'x_lotes_de_produccion'],
      'columnas' => [['clave' => 'codigo'], ['clave' => 'producto', 'etiqueta' => 'Pieza'], ['clave' => 'piezas', 'total' => true], ['clave' => 'horno'], ['clave' => 'fecha_inicio', 'etiqueta' => 'Empezado']],
      'filtros' => [['campo' => 'fase', 'operador' => 'distinto', 'valor' => 'en almacén'], ['campo' => 'fase', 'operador' => 'distinto', 'valor' => 'descartado']],
      'agrupar' => 'fase', 'orden' => 'fecha_inicio', 'dir' => 'asc',
      'aspecto' => ['logo' => true, 'numerar' => true, 'firma' => true, 'cabecera' => 'Para colgar en el taller cada lunes. Marca cada lote cuando pase de fase y apúntalo en el ERP.']],
    ['nombre' => 'Ventas por cliente', 'subtitulo' => 'Pedidos no cancelados, con el total de cada cliente',
      'origen' => ['tipo' => 'recurso', 'id' => 'pedidos'],
      'columnas' => [['clave' => 'id', 'etiqueta' => 'Pedido'], ['clave' => 'fecha'], ['clave' => 'x_canal_venta', 'etiqueta' => 'Canal'], ['clave' => 'total', 'etiqueta' => 'Importe sin IVA', 'total' => true]],
      'filtros' => [['campo' => 'estado', 'operador' => 'distinto', 'valor' => 'cancelado']], 'periodo' => 'fecha', 'agrupar' => 'cliente', 'orden' => 'fecha', 'dir' => 'asc',
      'grafico' => ['tipo' => 'barras', 'valor' => 'total'], 'aspecto' => ['logo' => true, 'numerar' => false]],
    ['nombre' => 'Tarifa de precios', 'subtitulo' => 'Vajilla de gres torneada a mano en Manises',
      'origen' => ['tipo' => 'recurso', 'id' => 'productos'],
      'columnas' => [['clave' => 'nombre', 'etiqueta' => 'Pieza'], ['clave' => 'categoria', 'etiqueta' => 'Tipo'], ['clave' => 'x_lavavajillas', 'etiqueta' => 'Lavavajillas'], ['clave' => 'precio', 'etiqueta' => 'Precio sin IVA']],
      'filtros' => [], 'agrupar' => 'x_coleccion', 'orden' => 'nombre', 'dir' => 'asc',
      'aspecto' => ['logo' => true, 'numerar' => false, 'cabecera' => 'Tarifa para restaurantes, hoteles y tiendas. Pedido mínimo: 12 piezas por referencia. Encargos con logotipo o esmalte propio: pide presupuesto.',
        'pie' => 'Precios sin IVA, válidos hasta el 31/12/2026. Lluerna Ceràmica S.L. (empresa ficticia).']],
    ['nombre' => 'Libro de facturas emitidas', 'subtitulo' => 'Para la gestoría',
      'origen' => ['tipo' => 'recurso', 'id' => 'facturas'],
      'columnas' => [['clave' => 'numero'], ['clave' => 'fecha'], ['clave' => 'cliente'], ['clave' => 'nif', 'etiqueta' => 'NIF'], ['clave' => 'base', 'total' => true], ['clave' => 'cuota', 'etiqueta' => 'IVA', 'total' => true], ['clave' => 'total', 'total' => true]],
      'filtros' => [], 'periodo' => 'fecha', 'orden' => 'numero', 'dir' => 'asc',
      'aspecto' => ['logo' => true, 'numerar' => true, 'orientacion' => 'horizontal', 'pie' => 'Las rectificativas restan (serie LR).']],
    ['nombre' => 'Mermas por horno', 'subtitulo' => 'Piezas perdidas en los lotes terminados',
      'origen' => ['tipo' => 'vista', 'id' => 'v_mermas_por_horno'],
      'columnas' => [['clave' => $mermas[0]['clave'], 'etiqueta' => 'Horno'], ['clave' => $mermas[1]['clave'], 'etiqueta' => 'Piezas perdidas', 'total' => true]],
      'agrupar' => '', 'aspecto' => ['logo' => true]],
  ];
  foreach ($informes as $entrada) {
    $d = validarDiseno($pdo, $esquema, $usuario, $entrada);
    $pdo->prepare('INSERT INTO informes_medida (nombre, definicion, usuario) VALUES (?, ?, ?)')->execute([$d['nombre'], json_encode($d['definicion'], JSON_UNESCAPED_UNICODE), $usuario['nombre']]);
  }

  // ---------- Paneles de control (criterio f) ----------
  $desdeAno = date('Y') . '-01-01';
  $paneles = [
    ['nombre' => 'Dirección', 'descripcion' => 'Cómo va el negocio: ventas, facturación y clientes.', 'widgets' => array_values(array_filter([
      ['fuente' => 'indicador', 'titulo' => 'Ventas del mes', 'parametros' => ['indicador' => 'ventas', 'periodo' => 'mes']],
      ['fuente' => 'indicador', 'titulo' => 'Ticket medio del trimestre', 'parametros' => ['indicador' => 'ticket', 'periodo' => 'trimestre']],
      ['fuente' => 'indicador', 'titulo' => 'Facturado este año', 'parametros' => ['indicador' => 'facturado', 'periodo' => 'ano']],
      ['fuente' => 'indicador', 'titulo' => 'Entregados sin factura', 'parametros' => ['indicador' => 'por_facturar']],
      ['fuente' => 'informe', 'titulo' => 'Ventas de los últimos 12 meses', 'presentacion' => 'columnas', 'ancho' => 2, 'parametros' => ['informe' => 'ventas_periodo', 'periodo' => '12m', 'agrupacion' => 'mes']],
      $conSbd ? ['fuente' => 'procedimiento', 'titulo' => 'Ventas por canal este año', 'presentacion' => 'barras', 'ancho' => 2, 'parametros' => ['procedimiento' => 'ventas_por_canal', 'valores' => [$desdeAno, $hoy]]]
        : ['fuente' => 'reparto', 'titulo' => 'Clientes por canal', 'presentacion' => 'anillo', 'ancho' => 2, 'parametros' => ['recurso' => 'clientes', 'campo' => 'x_canal']],
      ['fuente' => 'informe', 'titulo' => 'Mejores clientes del año', 'presentacion' => 'barras', 'ancho' => 2, 'parametros' => ['informe' => 'ventas_cliente', 'periodo' => 'ano']],
      $conSbd ? ['fuente' => 'procedimiento', 'titulo' => 'Clientes a los que llamar (más de 60 días sin comprar)', 'presentacion' => 'tabla', 'ancho' => 2, 'parametros' => ['procedimiento' => 'clientes_dormidos', 'valores' => [60]]] : null,
      $conSbd ? ['fuente' => 'procedimiento', 'titulo' => 'Margen por colección este año', 'presentacion' => 'tabla', 'ancho' => 4, 'parametros' => ['procedimiento' => 'ventas_por_coleccion', 'valores' => [$desdeAno, $hoy]]] : null,
    ]))],
    ['nombre' => 'Taller', 'descripcion' => 'Lo que hay que tornear, cocer y entregar. Se mira cada mañana.', 'widgets' => array_values(array_filter([
      ['fuente' => 'recuento', 'titulo' => 'Lotes en el taller', 'parametros' => ['recurso' => 'x_lotes_de_produccion', 'campo' => 'fase', 'valor' => ['torneado', 'secado', 'bizcocho', 'esmaltado', 'cocción']]],
      ['fuente' => 'recuento', 'titulo' => 'Encargos en producción', 'parametros' => ['recurso' => 'x_encargos', 'campo' => 'fase', 'valor' => ['aprobado', 'en producción', 'listo']]],
      ['fuente' => 'indicador', 'titulo' => 'Piezas con stock bajo', 'parametros' => ['indicador' => 'stock_bajo']],
      ['fuente' => 'reparto', 'titulo' => 'Encargos por fase', 'presentacion' => 'anillo', 'parametros' => ['recurso' => 'x_encargos', 'campo' => 'fase', 'ocultar' => ['entregado', 'cancelado']]],
      ['fuente' => 'vista', 'titulo' => 'Encargos en curso', 'ancho' => 2, 'parametros' => ['vista' => 'v_encargos_en_curso']],
      $conSbd ? ['fuente' => 'procedimiento', 'titulo' => 'Qué tornear (para 30 días)', 'ancho' => 2, 'parametros' => ['procedimiento' => 'reposicion', 'valores' => [30]]]
        : ['fuente' => 'consulta', 'titulo' => 'Piezas con poco stock', 'ancho' => 2, 'parametros' => ['consulta' => $idConsulta('Piezas con poco stock')]],
      ['fuente' => 'lista', 'titulo' => 'Últimos lotes', 'ancho' => 2, 'parametros' => ['recurso' => 'x_lotes_de_produccion', 'limite' => 6]],
      $conSbd ? ['fuente' => 'procedimiento', 'titulo' => 'Mermas por horno este año', 'presentacion' => 'barras', 'ancho' => 2, 'parametros' => ['procedimiento' => 'mermas_por_horno', 'valores' => [$desdeAno, $hoy]]]
        : ['fuente' => 'vista', 'titulo' => 'Mermas por horno', 'presentacion' => 'barras', 'ancho' => 2, 'parametros' => ['vista' => 'v_mermas_por_horno']],
    ]))],
    ['nombre' => 'Comercial', 'descripcion' => 'Para preparar las visitas y las llamadas.', 'widgets' => [
      ['fuente' => 'indicador', 'titulo' => 'Pedidos este mes', 'parametros' => ['indicador' => 'pedidos', 'periodo' => 'mes']],
      ['fuente' => 'indicador', 'titulo' => 'Clientes nuevos este año', 'parametros' => ['indicador' => 'clientes_nuevos', 'periodo' => 'ano']],
      ['fuente' => 'indicador', 'titulo' => 'Pedidos pendientes', 'parametros' => ['indicador' => 'pendientes']],
      ['fuente' => 'recuento', 'titulo' => 'Clientes potenciales', 'parametros' => ['recurso' => 'clientes', 'campo' => 'estado', 'valor' => ['potencial']]],
      ['fuente' => 'reparto', 'titulo' => 'Clientes por canal', 'presentacion' => 'anillo', 'ancho' => 2, 'parametros' => ['recurso' => 'clientes', 'campo' => 'x_canal']],
      ['fuente' => 'lista', 'titulo' => 'Últimos pedidos', 'ancho' => 2, 'parametros' => ['recurso' => 'pedidos', 'limite' => 6]],
      ['fuente' => 'consulta', 'titulo' => 'Ventas de cada mes por canal de venta', 'ancho' => 4, 'parametros' => ['consulta' => $idConsulta('Ventas de cada mes por canal de venta')]],
    ]],
  ];
  foreach ($paneles as $i => $entrada) {
    $d = validarPanel($esquema, $entrada);
    $pdo->prepare('INSERT INTO paneles (nombre, descripcion, widgets, orden, usuario) VALUES (?, ?, ?, ?, ?)')
        ->execute([$d['nombre'], $d['descripcion'], json_encode($d['widgets'], JSON_UNESCAPED_UNICODE), $i + 1, $usuario['nombre']]);
  }
  return [count($consultas), count($informes), count($paneles)];
}
