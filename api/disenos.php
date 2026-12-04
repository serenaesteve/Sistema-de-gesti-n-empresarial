<?php
// Informes a medida (RA4 de 0491, criterio e): la empresa diseña sus propios informes sin programar.
//
// Un diseño dice de dónde salen los datos (una tabla, una consulta guardada o una vista), qué columnas se ven y con
// qué nombre, qué filtros lleva (fijos o preguntados al abrirlo), el periodo, la agrupación con subtotales, el orden,
// los totales, el gráfico y el aspecto del papel: logotipo y color de la empresa, título, texto de cabecera, pie,
// numeración de líneas y orientación. Se abre en informe.html (para imprimir o guardar en PDF) o se exporta a Excel.

const ORIGENES_DISENO = ['recurso' => 'Una tabla', 'consulta' => 'Una consulta guardada', 'vista' => 'Una vista'];
const MAX_COLUMNAS_DISENO = 12;

function listarDisenos(PDO $pdo): array {
  return array_map(fn($f) => ['id' => (int)$f['id'], 'nombre' => $f['nombre'], 'definicion' => json_decode((string)$f['definicion'], true) ?: [],
    'usuario' => $f['usuario'], 'creado' => $f['creado']], $pdo->query('SELECT * FROM informes_medida ORDER BY nombre')->fetchAll());
}

// Columnas que ofrece un origen, para el editor y para validar
function columnasOrigen(PDO $pdo, array $esquema, array $usuario, array $origen): array {
  $tipo = (string)($origen['tipo'] ?? '');
  if ($tipo === 'recurso') {
    $recurso = (string)($origen['id'] ?? '');
    if (!isset($esquema[$recurso]) || $recurso === 'usuarios') fallar('Elige de qué tabla salen los datos', 422, ['origen' => 'Elige de qué tabla salen los datos']);
    exigirPermiso($esquema, $usuario, 'ver', $recurso);
    return array_map(fn($k, $c) => ['clave' => $k, 'etiqueta' => $c['etiqueta'], 'tipo' => $c['tipo']], array_keys(camposConsulta($esquema, $recurso)), camposConsulta($esquema, $recurso));
  }
  if ($tipo === 'consulta') {
    $guardada = consultaGuardadaPara($pdo, $usuario, (int)($origen['id'] ?? 0));
    return ejecutarGuardada($pdo, $esquema, $usuario, $guardada)['columnas'];
  }
  if ($tipo === 'vista') return datosVista($pdo, (string)($origen['id'] ?? ''))['columnas'];
  fallar('Elige de dónde salen los datos', 422, ['origen' => 'Elige de dónde salen los datos']);
}

function consultaGuardadaPara(PDO $pdo, array $usuario, int $id): array {
  $guardada = array_values(array_filter(listarConsultas($pdo, $usuario), fn($c) => $c['id'] === $id))[0] ?? fallar('La consulta guardada ya no existe', 422);
  if ($guardada['tipo'] === 'sql' && $usuario['rol'] !== 'admin') fallar('Esa consulta es de la consola SQL, solo para administración', 403);
  return $guardada;
}

function ejecutarGuardada(PDO $pdo, array $esquema, array $usuario, array $guardada, array $parametros = []): array {
  if ($guardada['tipo'] === 'sql') return ejecutarSql($GLOBALS['config_erp'], $esquema, (string)$guardada['definicion']['sql'], $pdo);
  return ejecutarConstructor($pdo, $esquema, $usuario, $guardada['definicion'] + ['parametros' => $parametros]);
}

// ---------- Validar un diseño ----------

function validarDiseno(PDO $pdo, array $esquema, array $usuario, array $entrada): array {
  $errores = [];
  $nombre = texto($entrada, 'nombre', 80);
  if ($nombre === '') $errores['nombre'] = 'Ponle un nombre al informe';
  $origen = ['tipo' => (string)($entrada['origen']['tipo'] ?? ''), 'id' => is_scalar($entrada['origen']['id'] ?? null) ? $entrada['origen']['id'] : ''];
  if (!isset(ORIGENES_DISENO[$origen['tipo']])) fallar('Revisa el informe', 422, ['origen' => 'Elige de dónde salen los datos'] + $errores);
  $disponibles = array_column(columnasOrigen($pdo, $esquema, $usuario, $origen), null, 'clave');

  $columnas = [];
  foreach (array_slice(array_values(array_filter((array)($entrada['columnas'] ?? []), 'is_array')), 0, MAX_COLUMNAS_DISENO) as $c) {
    $clave = (string)($c['clave'] ?? '');
    if (!isset($disponibles[$clave])) continue;
    $columnas[] = ['clave' => $clave, 'etiqueta' => texto($c, 'etiqueta', 40) ?: $disponibles[$clave]['etiqueta'], 'tipo' => $disponibles[$clave]['tipo'],
      'total' => !empty($c['total']) && in_array($disponibles[$clave]['tipo'], ['moneda', 'entero', 'decimal'], true)];
  }
  if (!$columnas) $errores['columnas'] = 'Elige al menos una columna';

  $agrupar = (string)($entrada['agrupar'] ?? '');
  if ($agrupar !== '' && !isset($disponibles[$agrupar])) $agrupar = '';
  $orden = (string)($entrada['orden'] ?? '');
  if ($orden !== '' && !isset($disponibles[$orden])) $orden = '';

  // Filtros y periodo: solo con una tabla como origen (las consultas y vistas ya llevan los suyos)
  $filtros = [];
  $periodo = null;
  if ($origen['tipo'] === 'recurso') {
    foreach (array_slice(array_values(array_filter((array)($entrada['filtros'] ?? []), 'is_array')), 0, 8) as $i => $f) {
      $campo = (string)($f['campo'] ?? '');
      $operador = (string)($f['operador'] ?? '');
      if (!isset($disponibles[$campo]) || !isset(OPERADORES[$operador])) { $errores["filtros.$i"] = 'Filtro incompleto'; continue; }
      $preguntar = !empty($f['preguntar']);
      $valor = is_scalar($f['valor'] ?? null) ? mb_substr(trim((string)$f['valor']), 0, 120) : '';
      if (!$preguntar && $valor === '' && !in_array($operador, ['vacio', 'no_vacio'], true)) { $errores["filtros.$i"] = 'Escribe el valor o marca «preguntar al abrir»'; continue; }
      $filtros[] = ['campo' => $campo, 'operador' => $operador, 'valor' => $valor, 'preguntar' => $preguntar, 'pregunta' => texto($f, 'pregunta', 60) ?: $disponibles[$campo]['etiqueta']];
    }
    $campoPeriodo = (string)($entrada['periodo'] ?? '');
    if ($campoPeriodo !== '' && ($disponibles[$campoPeriodo]['tipo'] ?? '') === 'fecha') $periodo = $campoPeriodo;
  }

  $grafico = null;
  if (!empty($entrada['grafico']['tipo']) && in_array($entrada['grafico']['tipo'], ['columnas', 'barras'], true)) {
    $valor = (string)($entrada['grafico']['valor'] ?? '');
    if (in_array($disponibles[$valor]['tipo'] ?? '', ['moneda', 'entero', 'decimal'], true)) {
      $grafico = ['tipo' => $entrada['grafico']['tipo'], 'valor' => $valor];
      if ($agrupar === '') $errores['grafico'] = 'El gráfico resume los grupos: elige «Agrupar por»';
    } else {
      $errores['grafico'] = 'El gráfico necesita una columna de números';
    }
  }
  $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($entrada['aspecto']['color'] ?? '')) ? strtoupper($entrada['aspecto']['color']) : null;
  if ($errores) fallar('Revisa el informe', 422, $errores);

  return ['nombre' => $nombre, 'definicion' => [
    'titulo' => texto($entrada, 'titulo', 80) ?: $nombre, 'subtitulo' => texto($entrada, 'subtitulo', 160) ?: null,
    'origen' => $origen, 'columnas' => $columnas, 'filtros' => $filtros, 'periodo' => $periodo,
    'agrupar' => $agrupar ?: null, 'solo_totales' => !empty($entrada['solo_totales']) && $agrupar !== '',
    'orden' => $orden ?: null, 'dir' => ($entrada['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc',
    'grafico' => $grafico,
    'aspecto' => [
      'logo' => !empty($entrada['aspecto']['logo']), 'color' => $color, 'orientacion' => ($entrada['aspecto']['orientacion'] ?? '') === 'horizontal' ? 'horizontal' : 'vertical',
      'numerar' => !empty($entrada['aspecto']['numerar']), 'cabecera' => texto($entrada['aspecto'] ?? [], 'cabecera', 300) ?: null,
      'pie' => texto($entrada['aspecto'] ?? [], 'pie', 200) ?: null, 'firma' => !empty($entrada['aspecto']['firma']),
    ],
  ]];
}

// ---------- Ejecutar un diseño ----------

function ejecutarDiseno(PDO $pdo, array $config, array $esquema, array $usuario, array $diseno, array $entrada): array {
  $d = $diseno['definicion'];
  $inicio = hrtime(true);
  $parametros = [];
  $errores = [];

  if ($d['origen']['tipo'] === 'recurso') {
    $filtros = [];
    foreach ($d['filtros'] as $i => $f) {
      $valor = $f['valor'];
      if ($f['preguntar']) {
        $valor = is_scalar($entrada["f$i"] ?? null) ? trim((string)$entrada["f$i"]) : '';
        if ($valor === '') { $errores["f$i"] = 'Escribe ' . mb_strtolower($f['pregunta']); continue; }
        $parametros[] = ['etiqueta' => $f['pregunta'], 'valor' => $valor];
      }
      $filtros[] = ['campo' => $f['campo'], 'operador' => $f['operador'], 'valor' => $valor];
    }
    if ($d['periodo']) {
      $desde = (string)($entrada['desde'] ?? '');
      $hasta = (string)($entrada['hasta'] ?? '');
      foreach (['desde' => $desde, 'hasta' => $hasta] as $k => $v) if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $errores[$k] = 'Fecha no válida';
      if ($desde !== '') $filtros[] = ['campo' => $d['periodo'], 'operador' => 'mayor_igual', 'valor' => $desde];
      if ($hasta !== '') $filtros[] = ['campo' => $d['periodo'], 'operador' => 'menor_igual', 'valor' => $hasta];
      if ($desde !== '' || $hasta !== '') $parametros[] = ['etiqueta' => 'Periodo', 'valor' => ($desde ? date('d/m/Y', strtotime($desde)) : 'el principio') . ' – ' . ($hasta ? date('d/m/Y', strtotime($hasta)) : 'hoy')];
    }
    if ($errores) fallar('Faltan datos para abrir el informe', 422, $errores);
    $claves = array_values(array_unique(array_merge(array_column($d['columnas'], 'clave'), array_filter([$d['agrupar']]))));
    $r = ejecutarConstructor($pdo, $esquema, $usuario, ['recurso' => $d['origen']['id'], 'columnas' => $claves, 'filtros' => $filtros,
      'orden' => $d['orden'] ?? '', 'dir' => $d['dir'], 'limite' => LIMITE_FILAS]);
  } elseif ($d['origen']['tipo'] === 'consulta') {
    $r = ejecutarGuardada($pdo, $esquema, $usuario, consultaGuardadaPara($pdo, $usuario, (int)$d['origen']['id']));
  } else {
    $r = datosVista($pdo, (string)$d['origen']['id']);
  }

  $filas = $r['filas'];
  if ($d['orden'] && $d['origen']['tipo'] !== 'recurso') usort($filas, fn($a, $b) => ($d['dir'] === 'desc' ? -1 : 1) * (($a[$d['orden']] ?? null) <=> ($b[$d['orden']] ?? null)));
  // Agrupar: las filas de cada grupo juntas, en el orden en que aparece cada grupo por primera vez
  $grupos = [];
  foreach ($filas as $f) {
    $clave = $d['agrupar'] ? (string)($f[$d['agrupar']] ?? '—') : '';
    $grupos[$clave] ??= ['valor' => $clave, 'filas' => []];
    $grupos[$clave]['filas'][] = $f;
  }
  if ($d['agrupar']) ksort($grupos, SORT_NATURAL | SORT_FLAG_CASE);
  $sumables = array_column(array_filter($d['columnas'], fn($c) => $c['total']), 'tipo', 'clave');
  $sumar = function (array $filas) use ($sumables) {
    $t = [];
    foreach ($sumables as $c => $tipo) {
      $s = array_sum(array_map(fn($f) => (float)($f[$c] ?? 0), $filas));
      $t[$c] = $tipo === 'entero' ? (int)$s : round($s, 2);
    }
    return $t;
  };
  foreach ($grupos as &$g) {
    $g['subtotales'] = $sumar($g['filas']);
    $g['cuenta'] = count($g['filas']);
    if ($d['solo_totales']) $g['filas'] = [];
  }
  unset($g);

  $marca = $GLOBALS['marca_empresa'] ?? [];
  $grafico = null;
  if ($d['grafico'] && $d['agrupar']) {
    $grafico = ['tipo' => $d['grafico']['tipo'], 'formato' => $sumables[$d['grafico']['valor']] ?? 'moneda',
      'filas' => array_values(array_map(fn($g) => ['etiqueta' => $g['valor'], 'valor' => $g['subtotales'][$d['grafico']['valor']] ?? array_sum(array_map(fn($f) => (float)($f[$d['grafico']['valor']] ?? 0), $g['filas']))], $grupos))];
  }
  return [
    'id' => $diseno['id'], 'nombre' => $diseno['nombre'], 'titulo' => $d['titulo'], 'subtitulo' => $d['subtitulo'],
    'empresa' => $config['empresa'], 'marca' => ['logo' => $d['aspecto']['logo'] ? ($marca['logo'] ?? null) : null, 'color' => $d['aspecto']['color'] ?? ($marca['color'] ?? null)],
    'aspecto' => $d['aspecto'], 'columnas' => $d['columnas'], 'agrupar' => $d['agrupar'] ? ['clave' => $d['agrupar'],
      'etiqueta' => array_column(columnasOrigen($pdo, $esquema, $usuario, $d['origen']), 'etiqueta', 'clave')[$d['agrupar']] ?? $d['agrupar']] : null,
    'grupos' => array_values($grupos), 'solo_totales' => $d['solo_totales'], 'totales' => $sumar($filas), 'filas_total' => count($filas), 'limite' => count($filas) >= LIMITE_FILAS,
    'parametros' => $parametros, 'grafico' => $grafico, 'generado' => date('c'), 'usuario' => $usuario['nombre'],
    'ms' => round((hrtime(true) - $inicio) / 1e6, 1), 'filtros_preguntados' => preguntasDiseno($diseno),
  ];
}

// Lo que el informe pregunta al abrirse
function preguntasDiseno(array $diseno): array {
  $d = $diseno['definicion'];
  $preguntas = [];
  foreach ($d['filtros'] ?? [] as $i => $f) if ($f['preguntar']) $preguntas[] = ['clave' => "f$i", 'etiqueta' => $f['pregunta'], 'operador' => $f['operador']];
  return ['filtros' => $preguntas, 'periodo' => (bool)($d['periodo'] ?? null)];
}

// Para exportar: una tabla plana con la columna del grupo delante
function disenoATabla(array $r): array {
  $columnas = $r['columnas'];
  if ($r['agrupar'] && !in_array($r['agrupar']['clave'], array_column($columnas, 'clave'), true)) array_unshift($columnas, ['clave' => $r['agrupar']['clave'], 'etiqueta' => $r['agrupar']['etiqueta'], 'tipo' => 'texto']);
  $filas = [];
  foreach ($r['grupos'] as $g) {
    if ($g['filas']) array_push($filas, ...$g['filas']);
    else $filas[] = [$r['agrupar']['clave'] => $g['valor']] + $g['subtotales'];
  }
  return ['titulo' => $r['titulo'], 'columnas' => $columnas, 'filas' => $filas, 'totales' => $r['totales']];
}

function rutaDisenos(PDO $pdo, array $config, array $esquema, array $usuario, string $metodo, ?int $id): never {
  $disenos = listarDisenos($pdo);
  $diseno = $id ? (array_values(array_filter($disenos, fn($x) => $x['id'] === $id))[0] ?? fallar('Ese informe ya no existe', 404)) : null;

  if ($metodo === 'GET') {
    if (isset($_GET['columnas'])) responder(columnasOrigen($pdo, $esquema, $usuario, json_decode((string)$_GET['columnas'], true) ?: []));
    if (!$diseno) responder([
      'disenos' => array_map(fn($x) => $x + ['preguntas' => preguntasDiseno($x)], $disenos), 'origenes' => ORIGENES_DISENO, 'operadores' => array_keys(OPERADORES),
      'tablas' => array_values(array_map(fn($r) => ['id' => $r['id'], 'titulo' => $r['titulo']], recursosConsultables($esquema, $usuario))),
      'consultas' => array_map(fn($c) => ['id' => $c['id'], 'nombre' => $c['nombre']], array_values(array_filter(listarConsultas($pdo, $usuario), fn($c) => $c['tipo'] !== 'sql' || $usuario['rol'] === 'admin'))),
      'vistas' => array_map(fn($v) => ['id' => $v['clave'], 'nombre' => $v['titulo']], listarVistas($pdo)),
      'editar' => puede($esquema, $usuario, 'editar', 'disenos'), 'marca' => $GLOBALS['marca_empresa'] ?? null,
    ]);
    if (empty($_GET['datos'])) responder($diseno + ['preguntas' => preguntasDiseno($diseno)]);
    $resultado = ejecutarDiseno($pdo, $config, $esquema, $usuario, $diseno, $_GET);
    if (in_array($_GET['formato'] ?? '', ['csv', 'json', 'xlsx'], true)) {
      registrar($pdo, 'exportar', 'disenos', $id, "Informe a medida «{$diseno['nombre']}» exportado en " . strtoupper($_GET['formato']));
      exportarResultado(disenoATabla($resultado), $_GET['formato'], identificador($diseno['nombre']));
    }
    responder($resultado);
  }

  // Vista previa mientras se diseña (no guarda nada)
  if ($metodo === 'POST' && ($_GET['accion'] ?? '') === 'previsualizar') {
    $d = validarDiseno($pdo, $esquema, $usuario, leerCuerpo());
    responder(ejecutarDiseno($pdo, $config, $esquema, $usuario, ['id' => null] + $d, $_GET));
  }

  exigirPermiso($esquema, $usuario, 'editar', 'disenos');
  if ($metodo === 'DELETE') {
    exigirId($id);
    $pdo->prepare('DELETE FROM informes_medida WHERE id = ?')->execute([$id]);
    registrar($pdo, 'borrar', 'disenos', $id, "Informe a medida «{$diseno['nombre']}» borrado");
    responder(['id' => $id]);
  }
  $d = validarDiseno($pdo, $esquema, $usuario, leerCuerpo());
  $json = json_encode($d['definicion'], JSON_UNESCAPED_UNICODE);
  if ($metodo === 'POST') {
    $pdo->prepare('INSERT INTO informes_medida (nombre, definicion, usuario) VALUES (?, ?, ?)')->execute([$d['nombre'], $json, $usuario['nombre']]);
    $id = (int)$pdo->lastInsertId();
    registrar($pdo, 'crear', 'disenos', $id, "Informe a medida «{$d['nombre']}» creado");
    responder(['id' => $id] + $d, 201);
  }
  exigirId($id);
  $pdo->prepare('UPDATE informes_medida SET nombre = ?, definicion = ? WHERE id = ?')->execute([$d['nombre'], $json, $id]);
  registrar($pdo, 'editar', 'disenos', $id, "Informe a medida «{$d['nombre']}» modificado");
  responder(['id' => $id] + $d);
}
