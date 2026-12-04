<?php
// Paneles de control (RA4 de 0491, criterio f): cada empresa compone los suyos con piezas («widgets»).
//
// Una pieza tiene una fuente de datos y una forma de verla:
//   indicador     una cifra del negocio en un periodo, comparada con el periodo anterior (ventas, ticket medio…)
//   recuento      cuántos registros de una tabla cumplen una condición («encargos en el horno»)
//   reparto       cuántos registros hay de cada opción de un campo (encargos por fase), con sus colores
//   informe       un informe del ERP (ventas por mes, por cliente…) en gráfico o en tabla
//   consulta      una consulta guardada del constructor
//   vista         una vista de la base de datos
//   procedimiento el resultado de un procedimiento almacenado de SBD (integración)
//   lista         los últimos registros de una tabla
// Cada pieza se calcula por separado: si una falla, el resto del panel se ve igual y esa explica el porqué.

const PERIODOS_PANEL = [
  'mes' => 'Este mes', 'mes_anterior' => 'El mes pasado', 'trimestre' => 'Este trimestre', 'ano' => 'Este año',
  '30d' => 'Últimos 30 días', '90d' => 'Últimos 90 días', '12m' => 'Últimos 12 meses',
];
const PRESENTACIONES = ['cifra' => 'Cifra', 'columnas' => 'Columnas', 'barras' => 'Barras', 'anillo' => 'Anillo', 'tabla' => 'Tabla', 'lista' => 'Lista'];
const MAX_PIEZAS = 16;

// Indicadores con nombre propio. Cada uno: [título, formato, módulo que necesita, función(PDO, desde, hasta) → número]
function indicadoresPanel(): array {
  $ventas = fn(string $que) => function (PDO $pdo, string $d, string $h) use ($que) {
    $c = $pdo->prepare("SELECT $que FROM pedido_lineas l JOIN pedidos pe ON pe.id = l.pedido_id WHERE pe.estado <> 'cancelado' AND pe.fecha BETWEEN ? AND ?");
    $c->execute([$d, $h]);
    return (float)$c->fetchColumn();
  };
  $contar = fn(string $sql, bool $conFechas = true) => function (PDO $pdo, string $d, string $h) use ($sql, $conFechas) {
    $c = $pdo->prepare($sql);
    $c->execute($conFechas ? [$d, $h] : []);
    return (float)$c->fetchColumn();
  };
  return [
    'ventas' => ['Ventas (sin IVA)', 'moneda', 'pedidos', $ventas('COALESCE(SUM(l.cantidad * l.precio), 0)')],
    'pedidos' => ['Pedidos', 'entero', 'pedidos', $contar("SELECT COUNT(*) FROM pedidos WHERE estado <> 'cancelado' AND fecha BETWEEN ? AND ?")],
    'unidades' => ['Unidades vendidas', 'entero', 'pedidos', $ventas('COALESCE(SUM(l.cantidad), 0)')],
    'ticket' => ['Ticket medio', 'moneda', 'pedidos', function (PDO $pdo, string $d, string $h) use ($ventas, $contar) {
      $n = $contar("SELECT COUNT(*) FROM pedidos WHERE estado <> 'cancelado' AND fecha BETWEEN ? AND ?")($pdo, $d, $h);
      return $n ? round($ventas('COALESCE(SUM(l.cantidad * l.precio), 0)')($pdo, $d, $h) / $n, 2) : 0;
    }],
    'facturado' => ['Facturado (con IVA)', 'moneda', 'facturas', $contar('SELECT COALESCE(SUM(total), 0) FROM facturas WHERE fecha BETWEEN ? AND ?')],
    'clientes_nuevos' => ['Clientes nuevos', 'entero', 'clientes', $contar('SELECT COUNT(*) FROM clientes WHERE SUBSTR(creado, 1, 10) BETWEEN ? AND ?')],
    'compras' => ['Compras a proveedores', 'moneda', 'compras', $contar("SELECT COALESCE(SUM(cl.cantidad * cl.coste), 0) FROM compra_lineas cl JOIN compras co ON co.id = cl.compra_id WHERE co.estado <> 'cancelada' AND co.fecha BETWEEN ? AND ?")],
    // Sin periodo: cómo están las cosas hoy
    'pendientes' => ['Pedidos pendientes', 'entero', 'pedidos', $contar("SELECT COUNT(*) FROM pedidos WHERE estado = 'pendiente'", false)],
    'por_facturar' => ['Pedidos entregados sin factura', 'entero', 'facturas', $contar("SELECT COUNT(*) FROM pedidos pe WHERE pe.estado = 'entregado' AND NOT EXISTS (
        SELECT 1 FROM facturas f WHERE f.pedido_id = pe.id AND f.tipo = 'ordinaria' AND NOT EXISTS (SELECT 1 FROM facturas r WHERE r.rectifica_id = f.id))", false)],
    'stock_bajo' => ['Productos con stock bajo', 'entero', 'productos', fn(PDO $pdo) => (float)$pdo->query('SELECT COUNT(*) FROM productos WHERE stock < ' . (int)($GLOBALS['stock_alerta'] ?? 15))->fetchColumn()],
    'valor_almacen' => ['Valor del almacén (a precio de venta)', 'moneda', 'productos', fn(PDO $pdo) => (float)$pdo->query('SELECT COALESCE(SUM(precio * stock), 0) FROM productos WHERE stock > 0')->fetchColumn()],
  ];
}
const INDICADORES_SIN_PERIODO = ['pendientes', 'por_facturar', 'stock_bajo', 'valor_almacen'];

// [desde, hasta] de un periodo y del periodo anterior de la misma duración
function rangoPeriodo(string $periodo): array {
  $hoy = new DateTimeImmutable('today');
  [$d, $h] = match ($periodo) {
    'mes' => [$hoy->modify('first day of this month'), $hoy],
    'mes_anterior' => [$hoy->modify('first day of last month'), $hoy->modify('last day of last month')],
    'trimestre' => [$hoy->setDate((int)$hoy->format('Y'), intdiv((int)$hoy->format('n') - 1, 3) * 3 + 1, 1), $hoy],
    'ano' => [$hoy->setDate((int)$hoy->format('Y'), 1, 1), $hoy],
    '90d' => [$hoy->modify('-89 days'), $hoy],
    '12m' => [$hoy->modify('first day of this month')->modify('-11 months'), $hoy],
    default => [$hoy->modify('-29 days'), $hoy],
  };
  // El anterior: mismo número de días justo antes (para «mes», el mismo tramo del mes pasado)
  if (in_array($periodo, ['mes', 'trimestre', 'ano', 'mes_anterior'], true)) {
    $meses = ['mes' => 1, 'mes_anterior' => 1, 'trimestre' => 3, 'ano' => 12][$periodo];
    $ad = $d->modify("-$meses months");
    $ah = $periodo === 'mes_anterior' ? $ad->modify('last day of this month') : $h->modify("-$meses months");
  } else {
    $dias = (int)$d->diff($h)->days + 1;
    $ad = $d->modify("-$dias days");
    $ah = $d->modify('-1 day');
  }
  return [$d->format('Y-m-d'), $h->format('Y-m-d'), $ad->format('Y-m-d'), $ah->format('Y-m-d')];
}

// ---------- Cálculo de una pieza ----------

function datosPieza(PDO $pdo, array $config, array $esquema, array $usuario, array $w): array {
  $p = $w['parametros'] ?? [];
  switch ($w['fuente']) {
    case 'indicador': {
      $indicadores = indicadoresPanel();
      [$titulo, $formato, $recurso, $calcular] = $indicadores[$p['indicador'] ?? ''] ?? fallar('Indicador desconocido', 422);
      exigirPermiso($esquema, $usuario, 'ver', $recurso);
      if (in_array($p['indicador'], INDICADORES_SIN_PERIODO, true)) {
        return ['valor' => round($calcular($pdo, '', ''), 2), 'formato' => $formato, 'nota' => 'Ahora mismo'];
      }
      [$d, $h, $ad, $ah] = rangoPeriodo($p['periodo'] ?? 'mes');
      $actual = round($calcular($pdo, $d, $h), 2);
      $anterior = round($calcular($pdo, $ad, $ah), 2);
      return ['valor' => $actual, 'anterior' => $anterior, 'formato' => $formato, 'desde' => $d, 'hasta' => $h,
        'variacion' => $anterior ? round(($actual - $anterior) * 100 / abs($anterior), 1) : null,
        'nota' => PERIODOS_PANEL[$p['periodo'] ?? 'mes'] ?? ''];
    }

    case 'recuento': {
      $recurso = (string)($p['recurso'] ?? '');
      $modulo = $esquema[$recurso] ?? fallar('Esa tabla ya no existe', 422);
      exigirPermiso($esquema, $usuario, 'ver', $recurso);
      [$where, $valores] = filtroPieza($modulo, $p);
      $c = $pdo->prepare("SELECT COUNT(*) FROM $recurso t$where");
      $c->execute($valores);
      return ['valor' => (int)$c->fetchColumn(), 'formato' => 'entero', 'enlace' => "#/$recurso", 'nota' => $modulo['titulo']];
    }

    case 'reparto': {
      $recurso = (string)($p['recurso'] ?? '');
      $modulo = $esquema[$recurso] ?? fallar('Esa tabla ya no existe', 422);
      exigirPermiso($esquema, $usuario, 'ver', $recurso);
      $campo = (string)($p['campo'] ?? '');
      $def = $modulo['campos'][$campo] ?? null;
      if (!$def || $def['tipo'] !== 'opcion') fallar('Elige un campo de opciones', 422);
      $cuentas = $pdo->query("SELECT $campo AS valor, COUNT(*) AS n FROM $recurso GROUP BY $campo")->fetchAll(PDO::FETCH_KEY_PAIR);
      $ocultar = (array)($p['ocultar'] ?? []);
      $filas = [];
      foreach ($def['opciones'] as $o) if (!in_array($o, $ocultar, true)) $filas[] = ['etiqueta' => $o, 'valor' => (int)($cuentas[$o] ?? 0), 'color' => $def['colores'][$o] ?? 'gris'];
      return ['filas' => $filas, 'etiqueta' => 'etiqueta', 'valor' => 'valor', 'formato' => 'entero', 'enlace' => "#/$recurso", 'total' => array_sum(array_column($filas, 'valor'))];
    }

    case 'informe': {
      [$d, $h] = rangoPeriodo($p['periodo'] ?? '12m');
      $r = ejecutarInforme($pdo, $esquema, $usuario, (string)($p['informe'] ?? ''), ['desde' => $d, 'hasta' => $h, 'agrupacion' => $p['agrupacion'] ?? 'mes']);
      $g = $r['grafico'] ?? ['etiqueta' => $r['columnas'][0]['clave'], 'valor' => $r['columnas'][1]['clave'] ?? null];
      $tipoValor = array_column($r['columnas'], 'tipo', 'clave')[$g['valor']] ?? 'moneda';
      return ['filas' => array_slice($r['filas'], 0, 24), 'columnas' => $r['columnas'], 'etiqueta' => $g['etiqueta'], 'valor' => $g['valor'],
        'formato' => $tipoValor, 'totales' => $r['totales'], 'enlace' => '#/informes', 'nota' => PERIODOS_PANEL[$p['periodo'] ?? '12m'] ?? ''];
    }

    case 'consulta': {
      $guardada = array_values(array_filter(listarConsultas($pdo, $usuario), fn($c) => $c['id'] === (int)($p['consulta'] ?? 0)))[0] ?? fallar('La consulta guardada ya no existe', 422);
      if ($guardada['tipo'] === 'sql') {
        if ($usuario['rol'] !== 'admin') fallar('Esta consulta es de la consola SQL, solo para administración', 403);
        $r = ejecutarSql($config, $esquema, (string)$guardada['definicion']['sql'], $pdo);
      } else {
        $r = ejecutarConstructor($pdo, $esquema, $usuario, $guardada['definicion']);
      }
      return resultadoTabular($r) + ['enlace' => '#/consultas'];
    }

    case 'vista':
      return resultadoTabular(datosVista($pdo, (string)($p['vista'] ?? ''))) + ['enlace' => '#/vistas'];

    case 'procedimiento':
      return resultadoTabular(ejecutarProcedimientoSbd($pdo, (string)($p['procedimiento'] ?? ''), (array)($p['valores'] ?? []), false)) + ['enlace' => '#/integraciones'];

    case 'lista': {
      $recurso = (string)($p['recurso'] ?? '');
      $modulo = $esquema[$recurso] ?? fallar('Esa tabla ya no existe', 422);
      exigirPermiso($esquema, $usuario, 'ver', $recurso);
      [$sql] = consultaBase($esquema, $recurso);
      [$where, $valores] = filtroPieza($modulo, $p);
      $limite = max(3, min(10, (int)($p['limite'] ?? 5)));
      $c = $pdo->prepare("$sql$where ORDER BY t.id DESC LIMIT $limite");
      $c->execute($valores);
      $filas = array_map(fn($f) => normalizar($modulo, $f), $c->fetchAll());
      $estado = array_key_first(array_filter($modulo['campos'], fn($d) => $d['tipo'] === 'opcion'));
      $fecha = campoFecha($modulo);
      return ['filas' => array_map(fn($f) => [
        'id' => $f['id'], 'titulo' => $modulo['principal'] === 'id' ? ucfirst($modulo['singular']) . " #{$f['id']}" : (string)($f[$modulo['principal']] ?? "#{$f['id']}"),
        // Fecha y nombres enlazados (cliente, producto…); los enlaces que solo son un número no dicen nada y se omiten
        'detalle' => implode(' · ', array_filter([$fecha ? ($f[$fecha] ?? null) : null, ...array_map(fn($c) => $f[preg_replace('/_id$/', '', $c)] ?? null,
          array_keys(array_filter($modulo['campos'], fn($d) => $d['tipo'] === 'relacion' && ($d['mostrar'] ?? 'id') !== 'id')))])),
        'estado' => $estado ? $f[$estado] : null, 'color' => $estado ? ($modulo['campos'][$estado]['colores'][$f[$estado]] ?? null) : null,
      ], $filas), 'enlace' => "#/$recurso"];
    }
  }
  fallar('Fuente de datos desconocida', 422);
}

// Condición sencilla de una pieza: campo = valor (con el valor comprobado contra el esquema)
function filtroPieza(array $modulo, array $p): array {
  $campo = (string)($p['campo'] ?? '');
  if ($campo === '' || !isset($modulo['campos'][$campo]) || !isset($p['valor']) || $p['valor'] === '') return ['', []];
  $valores = array_values(array_filter((array)$p['valor'], 'is_scalar'));
  if (!$valores) return ['', []];
  return [' WHERE t.' . $campo . ' IN (' . implode(', ', array_fill(0, count($valores), '?')) . ')', $valores];
}

function resultadoTabular(array $r): array {
  $columnas = $r['columnas'] ?? [];
  // Para dibujar: mejor un importe que un recuento (en «canal, clientes, pedidos, importe» se dibuja el importe)
  $numericas = array_values(array_filter($columnas, fn($c) => in_array($c['tipo'], ['moneda', 'entero', 'decimal'], true)));
  $numerica = array_values(array_filter($numericas, fn($c) => $c['tipo'] === 'moneda'))[0] ?? ($numericas ? end($numericas) : null);
  return ['columnas' => $columnas, 'filas' => array_slice($r['filas'] ?? [], 0, 50), 'total_filas' => count($r['filas'] ?? []),
    'etiqueta' => $columnas[0]['clave'] ?? null, 'valor' => $numerica['clave'] ?? null, 'formato' => $numerica['tipo'] ?? 'entero'];
}

// ---------- Catálogo para el editor ----------

function catalogoPiezas(PDO $pdo, array $esquema, array $usuario): array {
  $indicadores = [];
  foreach (indicadoresPanel() as $id => [$titulo, $formato, $recurso]) {
    if (puede($esquema, $usuario, 'ver', $recurso)) $indicadores[] = ['id' => $id, 'titulo' => $titulo, 'formato' => $formato, 'periodo' => !in_array($id, INDICADORES_SIN_PERIODO, true)];
  }
  $tablas = [];
  foreach ($esquema as $id => $m) {
    if ($id === 'usuarios' || !puede($esquema, $usuario, 'ver', $id)) continue;
    $tablas[] = ['id' => $id, 'titulo' => $m['titulo'], 'campos' => array_values(array_map(fn($c, $d) => ['clave' => $c, 'etiqueta' => $d['etiqueta'], 'opciones' => $d['opciones']],
      array_keys(array_filter($m['campos'], fn($d) => $d['tipo'] === 'opcion')), array_filter($m['campos'], fn($d) => $d['tipo'] === 'opcion')))];
  }
  return [
    'indicadores' => $indicadores, 'tablas' => $tablas, 'periodos' => PERIODOS_PANEL, 'presentaciones' => PRESENTACIONES,
    'informes' => array_map(fn($i) => ['id' => $i['id'], 'titulo' => $i['titulo']], informesDisponibles($esquema, $usuario)),
    'consultas' => array_map(fn($c) => ['id' => $c['id'], 'nombre' => $c['nombre']], array_values(array_filter(listarConsultas($pdo, $usuario), fn($c) => $c['tipo'] !== 'sql' || $usuario['rol'] === 'admin'))),
    'vistas' => array_map(fn($v) => ['clave' => $v['clave'], 'titulo' => $v['titulo']], listarVistas($pdo)),
    'procedimientos' => integracionSbdConfigurada() ? array_map(fn($p) => ['nombre' => $p['nombre'], 'parametros' => $p['parametros']], procedimientosSbdSeguro()) : [],
    'maximo' => MAX_PIEZAS,
  ];
}

// ---------- Guardar ----------

function validarPanel(array $esquema, array $entrada): array {
  $nombre = texto($entrada, 'nombre', 60);
  $errores = [];
  if ($nombre === '') $errores['nombre'] = 'Ponle un nombre al panel';
  $piezas = [];
  foreach (array_slice(array_values(array_filter((array)($entrada['widgets'] ?? []), 'is_array')), 0, MAX_PIEZAS) as $i => $w) {
    $fuente = (string)($w['fuente'] ?? '');
    if (!in_array($fuente, ['indicador', 'recuento', 'reparto', 'informe', 'consulta', 'vista', 'procedimiento', 'lista'], true)) { $errores["widgets.$i"] = 'Fuente desconocida'; continue; }
    $porDefecto = ['indicador' => 'cifra', 'recuento' => 'cifra', 'reparto' => 'anillo', 'informe' => 'columnas', 'lista' => 'lista'][$fuente] ?? 'tabla';
    $presentacion = isset(PRESENTACIONES[$w['presentacion'] ?? '']) ? $w['presentacion'] : $porDefecto;
    // Cada fuente admite unas formas: una cifra no se dibuja como lista ni unas filas como cifra
    $admitidas = ['indicador' => ['cifra'], 'recuento' => ['cifra'], 'reparto' => ['anillo', 'barras', 'tabla'], 'informe' => ['columnas', 'barras', 'tabla'], 'lista' => ['lista']][$fuente] ?? ['tabla', 'barras', 'columnas'];
    if (!in_array($presentacion, $admitidas, true)) $presentacion = $porDefecto;
    $titulo = texto($w, 'titulo', 60);
    if ($titulo === '') $errores["widgets.$i"] = 'Ponle un título a la pieza ' . ($i + 1);
    // Los parámetros se guardan tal cual, pero solo escalares o listas de escalares: se comprueban al calcular
    $parametros = [];
    foreach ((array)($w['parametros'] ?? []) as $k => $v) {
      if (!preg_match('/^[a-z_]{1,20}$/', (string)$k)) continue;
      if (is_scalar($v) || $v === null) $parametros[$k] = is_string($v) ? mb_substr($v, 0, 120) : $v;
      elseif (is_array($v)) $parametros[$k] = array_slice(array_values(array_filter($v, fn($x) => is_scalar($x))), 0, 20);
    }
    $piezas[] = ['id' => preg_match('/^[a-z0-9]{4,12}$/', (string)($w['id'] ?? '')) ? $w['id'] : substr(bin2hex(random_bytes(4)), 0, 8),
      'fuente' => $fuente, 'titulo' => $titulo, 'presentacion' => $presentacion, 'ancho' => max(1, min(4, (int)($w['ancho'] ?? 1))), 'parametros' => (object)$parametros];
  }
  if ($errores) fallar('Revisa el panel', 422, $errores);
  return ['nombre' => $nombre, 'descripcion' => texto($entrada, 'descripcion', 160) ?: null, 'widgets' => $piezas];
}

function listarPaneles(PDO $pdo): array {
  return array_map(fn($f) => ['id' => (int)$f['id'], 'nombre' => $f['nombre'], 'descripcion' => $f['descripcion'], 'orden' => (int)$f['orden'],
    'widgets' => json_decode((string)$f['widgets'], true) ?: [], 'usuario' => $f['usuario']], $pdo->query('SELECT * FROM paneles ORDER BY orden, id')->fetchAll());
}

function rutaPaneles(PDO $pdo, array $config, array $esquema, array $usuario, string $metodo, ?int $id): never {
  $GLOBALS['stock_alerta'] = $esquema['productos']['campos']['stock']['alerta'] ?? 15;
  $paneles = listarPaneles($pdo);
  $panel = $id ? (array_values(array_filter($paneles, fn($p) => $p['id'] === $id))[0] ?? fallar('Ese panel no existe', 404)) : null;

  if ($metodo === 'GET') {
    if (!$panel) responder(['paneles' => $paneles, 'catalogo' => catalogoPiezas($pdo, $esquema, $usuario), 'editar' => puede($esquema, $usuario, 'editar', 'paneles')]);
    if (empty($_GET['datos'])) responder($panel);
    $inicio = hrtime(true);
    $panel['widgets'] = array_map(function ($w) use ($pdo, $config, $esquema, $usuario) {
      try {
        return $w + ['datos' => datosPieza($pdo, $config, $esquema, $usuario, $w)];
      } catch (ErrorApi $e) {
        return $w + ['error' => $e->getMessage()];
      } catch (Throwable $e) {
        error_log('Blush ERP (panel): ' . $e->getMessage());
        return $w + ['error' => 'No se ha podido calcular esta pieza'];
      }
    }, $panel['widgets']);
    responder($panel + ['ms' => round((hrtime(true) - $inicio) / 1e6, 1), 'generado' => date('c')]);
  }

  // Vista previa de una pieza mientras se diseña (no cambia nada)
  if ($metodo === 'POST' && ($_GET['accion'] ?? '') === 'previsualizar') {
    $w = validarPanel($esquema, ['nombre' => 'vista previa', 'widgets' => [leerCuerpo()]])['widgets'][0];
    $w['parametros'] = (array)$w['parametros'];
    try {
      responder($w + ['datos' => datosPieza($pdo, $config, $esquema, $usuario, $w)]);
    } catch (ErrorApi $e) {
      responder($w + ['error' => $e->getMessage()]);
    }
  }

  exigirPermiso($esquema, $usuario, 'editar', 'paneles');
  if ($metodo === 'DELETE') {
    exigirId($id);
    $pdo->prepare('DELETE FROM paneles WHERE id = ?')->execute([$id]);
    registrar($pdo, 'borrar', 'paneles', $id, "Panel «{$panel['nombre']}» borrado");
    responder(['id' => $id]);
  }
  // Reordenar: [id, id, …]
  if ($metodo === 'PUT' && ($_GET['accion'] ?? '') === 'ordenar') {
    foreach (array_values((array)(leerCuerpo()['orden'] ?? [])) as $i => $pid) $pdo->prepare('UPDATE paneles SET orden = ? WHERE id = ?')->execute([$i + 1, (int)$pid]);
    responder(['ok' => true]);
  }
  $d = validarPanel($esquema, leerCuerpo());
  $widgets = json_encode($d['widgets'], JSON_UNESCAPED_UNICODE);
  if ($metodo === 'POST') {
    $orden = (int)$pdo->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM paneles')->fetchColumn();
    $pdo->prepare('INSERT INTO paneles (nombre, descripcion, widgets, orden, usuario) VALUES (?, ?, ?, ?, ?)')->execute([$d['nombre'], $d['descripcion'], $widgets, $orden, $usuario['nombre']]);
    $id = (int)$pdo->lastInsertId();
    registrar($pdo, 'crear', 'paneles', $id, "Panel «{$d['nombre']}» creado con " . count($d['widgets']) . ' piezas');
    responder(['id' => $id] + $d, 201);
  }
  exigirId($id);
  $pdo->prepare('UPDATE paneles SET nombre = ?, descripcion = ?, widgets = ? WHERE id = ?')->execute([$d['nombre'], $d['descripcion'], $widgets, $id]);
  registrar($pdo, 'editar', 'paneles', $id, "Panel «{$d['nombre']}» modificado (" . count($d['widgets']) . ' piezas)');
  responder(['id' => $id] + $d);
}
