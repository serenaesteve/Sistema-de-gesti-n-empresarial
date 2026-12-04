<?php
// Personalización (RA4 de 0491, criterios a, b y d): cada empresa adapta el ERP sin tocar el código.
//
// Lo adaptado se guarda en la tabla «personalizaciones» de la base de datos de la empresa (la del ERP principal
// o la de su cuenta) y se mezcla con el esquema (api/esquema.php) en cada petición. Como el esquema es la única
// fuente de verdad, lo adaptado aparece solo en los formularios, los listados, la validación, el constructor de
// consultas, la importación y exportación, las copias de seguridad y en serena | iu, que monta su interfaz con él.
//
//   campo       columna nueva en una tabla del ERP (x_coleccion en productos) o campo de una tabla propia
//   tabla       tabla nueva de la empresa (x_encargos), con su menú, su formulario y su listado
//   formulario  orden, secciones, etiquetas, ayudas, obligatorios, ocultos, valores por defecto y columnas del listado
//   flujo       proceso sobre un campo de estado: pasos permitidos, datos que exige cada paso y acciones automáticas
//   vista       vista de la base de datos (CREATE VIEW) creada a partir de una consulta del constructor
//
// Lo que NO se puede adaptar desde aquí (y por qué) está en RA4.md, criterio a.

const TIPOS_PERSONALIZABLES = [
  'texto' => 'Texto corto', 'largo' => 'Texto largo', 'entero' => 'Número entero', 'moneda' => 'Importe en euros',
  'fecha' => 'Fecha', 'opcion' => 'Lista de opciones', 'casilla' => 'Sí o no', 'email' => 'Email', 'tel' => 'Teléfono',
  'nif' => 'NIF o CIF', 'cp' => 'Código postal', 'iban' => 'IBAN', 'relacion' => 'Enlace a otra tabla',
];
const COLORES_OPCION = ['gris', 'verde', 'ambar', 'azul', 'rojo', 'rosa'];
const ICONOS_TABLA = ['encargo', 'horno', 'pincel', 'caja', 'calendario', 'etiqueta', 'herramienta', 'camion', 'formularios', 'productos', 'clientes', 'alerta'];
const GRUPOS_MENU = ['Ventas', 'Compras', 'Mi empresa'];
// Tablas que no se pueden adaptar: las de usuarios y facturas tienen reglas legales o de seguridad propias
const NO_PERSONALIZABLES = ['usuarios', 'facturas'];
const MAX_CAMPOS_PERSONALIZADOS = 40;
const MAX_TABLAS_PERSONALIZADAS = 12;
const RESERVADOS = ['id', 'creado', 'lineas', 'total', 'factura', 'factura_id', 'select', 'from', 'where', 'order', 'group', 'table', 'index', 'key'];

// ---------- Lectura y mezcla con el esquema ----------

function leerPersonalizaciones(PDO $pdo): array {
  if (!columnas($pdo, 'personalizaciones')) return [];   // antes de actualizar a la v6.0
  $filas = $pdo->query('SELECT * FROM personalizaciones ORDER BY orden, id')->fetchAll();
  return array_map(fn($f) => [
    'id' => (int)$f['id'], 'tipo' => $f['tipo'], 'recurso' => $f['recurso'], 'clave' => $f['clave'],
    'definicion' => json_decode((string)$f['definicion'], true) ?: [], 'orden' => (int)$f['orden'],
  ], $filas);
}

// Devuelve el esquema con todo lo adaptado por la empresa
function personalizarEsquema(PDO $pdo, array $esquema): array {
  $lista = leerPersonalizaciones($pdo);
  if (!$lista) return $esquema;
  $porTipo = fn(string $tipo) => array_values(array_filter($lista, fn($p) => $p['tipo'] === $tipo));

  foreach ($porTipo('tabla') as $p) {
    $d = $p['definicion'];
    $esquema[$p['clave']] = [
      'titulo' => $d['titulo'], 'singular' => $d['singular'], 'femenino' => !empty($d['femenino']),
      'icono' => $d['icono'] ?? 'formularios', 'grupo' => $d['grupo'] ?? 'Mi empresa',
      'descripcion' => $d['descripcion'] ?? null, 'principal' => $d['principal'] ?? 'id',
      'permisos' => ['comercial' => ['ver', 'crear', 'editar']],
      'campos' => [], 'personalizada' => true, 'personalizacion_id' => $p['id'],
    ];
  }

  foreach ($porTipo('campo') as $p) {
    if (!isset($esquema[$p['recurso']])) continue;
    $d = $p['definicion'];
    $campo = array_filter([
      'etiqueta' => $d['etiqueta'], 'tipo' => $d['tipo'], 'obligatorio' => !empty($d['obligatorio']) ?: null,
      'opciones' => $d['opciones'] ?? null, 'colores' => $d['colores'] ?? null, 'tabla' => $d['tabla'] ?? null,
      'mostrar' => $d['mostrar'] ?? null, 'minimo' => $d['minimo'] ?? null, 'ayuda' => $d['ayuda'] ?? null,
    ], fn($v) => $v !== null);
    if (array_key_exists('defecto', $d) && $d['defecto'] !== null && $d['defecto'] !== '') $campo['defecto'] = $d['defecto'];
    if ($d['tipo'] === 'casilla') $campo['defecto'] ??= 0;
    $campo['personalizado'] = true;
    $campo['personalizacion_id'] = $p['id'];
    $esquema[$p['recurso']]['campos'][$p['clave']] = $campo;
    // En las tablas del ERP con columnas fijas, el campo nuevo se ve en el listado si se pidió
    if (!empty($d['lista']) && isset($esquema[$p['recurso']]['lista']) && !in_array($p['clave'], $esquema[$p['recurso']]['lista'], true)) {
      $esquema[$p['recurso']]['lista'][] = $p['clave'];
    }
  }

  // Tablas propias: principal y columnas por defecto
  foreach ($esquema as $id => &$modulo) {
    if (empty($modulo['personalizada'])) continue;
    $campos = array_keys($modulo['campos']);
    if ($modulo['principal'] !== 'id' && !isset($modulo['campos'][$modulo['principal']])) $modulo['principal'] = $campos[0] ?? 'id';
    $modulo['lista'] = array_slice(array_values(array_filter($campos, fn($c) => $modulo['campos'][$c]['tipo'] !== 'largo')), 0, 6);
  }
  unset($modulo);

  foreach ($porTipo('formulario') as $p) {
    if (isset($esquema[$p['recurso']])) $esquema[$p['recurso']] = aplicarFormulario($esquema[$p['recurso']], $p['definicion']);
  }
  foreach ($porTipo('flujo') as $p) {
    if (isset($esquema[$p['recurso']]['campos'][$p['definicion']['campo'] ?? ''])) $esquema[$p['recurso']]['flujo'] = $p['definicion'];
  }
  return $esquema;
}

// Diseño del formulario y del listado de un recurso
function aplicarFormulario(array $modulo, array $d): array {
  foreach ($d['etiquetas'] ?? [] as $c => $texto) if (isset($modulo['campos'][$c])) $modulo['campos'][$c]['etiqueta'] = $texto;
  foreach ($d['ayudas'] ?? [] as $c => $texto) if (isset($modulo['campos'][$c])) $modulo['campos'][$c]['ayuda'] = $texto;
  foreach ($d['obligatorios'] ?? [] as $c) if (isset($modulo['campos'][$c]) && empty($modulo['campos'][$c]['auto'])) $modulo['campos'][$c]['obligatorio'] = true;
  foreach ($d['ocultos'] ?? [] as $c) if (isset($modulo['campos'][$c])) $modulo['campos'][$c]['oculto_formulario'] = true;
  foreach ($d['defectos'] ?? [] as $c => $valor) if (isset($modulo['campos'][$c]) && $valor !== '') $modulo['campos'][$c]['defecto'] = $valor;

  // Orden de los campos: primero los indicados, después el resto como estaban
  $orden = array_values(array_filter($d['orden'] ?? [], fn($c) => isset($modulo['campos'][$c])));
  if ($orden) {
    $ordenados = [];
    foreach ($orden as $c) $ordenados[$c] = $modulo['campos'][$c];
    $modulo['campos'] = $ordenados + $modulo['campos'];
  }

  $secciones = [];
  foreach ($d['secciones'] ?? [] as $s) {
    $campos = array_values(array_filter($s['campos'] ?? [], fn($c) => isset($modulo['campos'][$c])));
    if ($campos) $secciones[] = ['titulo' => (string)$s['titulo'], 'campos' => $campos];
  }
  if ($secciones) $modulo['secciones'] = $secciones;

  $columnas = array_values(array_filter($d['columnas'] ?? [], fn($c) => isset($modulo['campos'][$c]) || $c === 'lineas'));
  if ($columnas) $modulo['lista'] = $columnas;
  if (!empty($d['descripcion'])) $modulo['descripcion'] = (string)$d['descripcion'];
  return $modulo;
}

// ---------- Lo que ve la pantalla «Personalizar» ----------

function resumenPersonalizacion(PDO $pdo, array $esquemaBase, array $esquema, array $usuario): array {
  $lista = leerPersonalizaciones($pdo);
  $recursos = [];
  foreach ($esquema as $id => $modulo) {
    if (in_array($id, NO_PERSONALIZABLES, true) || !puede($esquema, $usuario, 'ver', $id)) continue;
    $recursos[] = [
      'id' => $id, 'titulo' => $modulo['titulo'], 'singular' => $modulo['singular'], 'personalizada' => !empty($modulo['personalizada']),
      'personalizacion_id' => $modulo['personalizacion_id'] ?? null, 'icono' => $modulo['icono'], 'grupo' => $modulo['grupo'],
      'campos' => array_map(fn($c, $d) => [
        'clave' => $c, 'etiqueta' => $d['etiqueta'], 'tipo' => $d['tipo'], 'obligatorio' => !empty($d['obligatorio']),
        'auto' => !empty($d['auto']), 'personalizado' => !empty($d['personalizado']), 'personalizacion_id' => $d['personalizacion_id'] ?? null,
        'opciones' => $d['opciones'] ?? null, 'tabla' => $d['tabla'] ?? null, 'base' => isset($esquemaBase[$id]['campos'][$c]),
        'etiqueta_original' => $esquemaBase[$id]['campos'][$c]['etiqueta'] ?? null,
      ], array_keys($modulo['campos']), $modulo['campos']),
      'lista' => $modulo['lista'] ?? null, 'tiene_lineas' => !empty($modulo['lineas']),
      'filas' => (int)$pdo->query("SELECT COUNT(*) FROM $id")->fetchColumn(),
    ];
  }
  return [
    'recursos' => $recursos,
    'formularios' => array_column(array_map(fn($p) => [$p['recurso'], $p['definicion']], array_filter($lista, fn($p) => $p['tipo'] === 'formulario')), 1, 0),
    'flujos' => array_column(array_map(fn($p) => [$p['recurso'], $p['definicion'] + ['id' => $p['id']]], array_filter($lista, fn($p) => $p['tipo'] === 'flujo')), 1, 0),
    'vistas' => listarVistas($pdo),
    'tipos' => TIPOS_PERSONALIZABLES, 'colores' => COLORES_OPCION, 'iconos' => ICONOS_TABLA, 'grupos' => GRUPOS_MENU,
    'relacionables' => array_values(array_map(fn($id) => ['id' => $id, 'titulo' => $esquema[$id]['titulo']],
      array_filter(array_keys($esquema), fn($id) => !in_array($id, ['usuarios', 'incidencias'], true) && puede($esquema, $usuario, 'ver', $id)))),
    'acciones' => ACCIONES_FLUJO,
    'cambios' => array_map(fn($f) => array_merge($f, ['id' => (int)$f['id']]), $pdo->query("SELECT id, detalle, usuario, fecha FROM registro WHERE accion = 'personalizar' ORDER BY id DESC LIMIT 30")->fetchAll()),
  ];
}

// ---------- Utilidades ----------

// «Colección de 2026» -> «coleccion_de_2026»
function identificador(string $texto, int $maximo = 40): string {
  $texto = mb_strtolower(trim($texto));
  $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c', 'à' => 'a', 'è' => 'e', 'ò' => 'o', 'ï' => 'i', 'l·l' => 'll']);
  $texto = preg_replace('/[^a-z0-9]+/', '_', $texto);
  return substr(trim($texto, '_'), 0, $maximo);
}

function guardarPersonalizacion(PDO $pdo, string $tipo, string $recurso, string $clave, array $definicion, ?int $id = null, ?int $orden = null): int {
  $json = json_encode($definicion, JSON_UNESCAPED_UNICODE);
  if ($id) {
    $pdo->prepare('UPDATE personalizaciones SET definicion = ? WHERE id = ?')->execute([$json, $id]);
    return $id;
  }
  $orden ??= (int)$pdo->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM personalizaciones')->fetchColumn();
  $pdo->prepare('INSERT INTO personalizaciones (tipo, recurso, clave, definicion, orden) VALUES (?, ?, ?, ?, ?)')
      ->execute([$tipo, $recurso, $clave, $json, $orden]);
  return (int)$pdo->lastInsertId();
}

function personalizacionPorId(PDO $pdo, int $id, string $tipo): array {
  foreach (leerPersonalizaciones($pdo) as $p) if ($p['id'] === $id && $p['tipo'] === $tipo) return $p;
  fallar('No existe esa personalización. Recarga la página.', 404);
}

function texto(array $entrada, string $clave, int $maximo = 80): string {
  $v = $entrada[$clave] ?? '';
  return is_scalar($v) ? mb_substr(trim((string)$v), 0, $maximo) : '';
}

// ---------- Campos ----------

// Valida la definición de un campo nuevo o editado. $anterior: la definición actual al editar.
function definicionCampo(array $esquema, array $entrada, ?array $anterior = null): array {
  $errores = [];
  $etiqueta = texto($entrada, 'etiqueta', 60);
  if ($etiqueta === '') $errores['etiqueta'] = 'Escribe cómo se llama el campo';
  $tipo = $anterior['tipo'] ?? texto($entrada, 'tipo', 20);
  if ($anterior && isset($entrada['tipo']) && $entrada['tipo'] !== $anterior['tipo']) {
    $errores['tipo'] = 'El tipo no se puede cambiar porque los datos guardados dejarían de valer. Crea un campo nuevo.';
  }
  if (!isset(TIPOS_PERSONALIZABLES[$tipo])) $errores['tipo'] = 'Elige un tipo de la lista';

  $d = ['etiqueta' => $etiqueta, 'tipo' => $tipo, 'obligatorio' => !empty($entrada['obligatorio']),
    'lista' => !empty($entrada['lista']), 'ayuda' => texto($entrada, 'ayuda', 160) ?: null];

  if ($tipo === 'opcion') {
    $opciones = array_values(array_unique(array_filter(array_map(fn($o) => is_scalar($o) ? mb_strtolower(mb_substr(trim((string)$o), 0, 40)) : '', (array)($entrada['opciones'] ?? [])), fn($o) => $o !== '')));
    if (count($opciones) < 2) $errores['opciones'] = 'Escribe al menos dos opciones';
    if (count($opciones) > 20) $errores['opciones'] = 'Como mucho 20 opciones';
    $colores = [];
    foreach ($opciones as $i => $o) {
      $color = $entrada['colores'][$o] ?? null;
      $colores[$o] = in_array($color, COLORES_OPCION, true) ? $color : COLORES_OPCION[$i % count(COLORES_OPCION)];
    }
    $d['opciones'] = $opciones;
    $d['colores'] = $colores;
  }
  if ($tipo === 'relacion') {
    $tabla = $anterior['tabla'] ?? texto($entrada, 'tabla', 40);
    if (!isset($esquema[$tabla]) || in_array($tabla, ['usuarios', 'incidencias'], true)) $errores['tabla'] = 'Elige a qué tabla enlaza';
    else {
      $d['tabla'] = $tabla;
      $d['mostrar'] = $esquema[$tabla]['principal'] === 'id' ? 'id' : $esquema[$tabla]['principal'];
    }
  }
  if ($tipo === 'entero' && isset($entrada['minimo']) && $entrada['minimo'] !== '' && $entrada['minimo'] !== null) {
    if (filter_var($entrada['minimo'], FILTER_VALIDATE_INT) === false) $errores['minimo'] = 'Escribe un número entero';
    else $d['minimo'] = (int)$entrada['minimo'];
  }

  $defecto = $entrada['defecto'] ?? null;
  if ($defecto !== null && $defecto !== '' && !$errores) {
    if ($tipo === 'casilla') $d['defecto'] = valorCasilla($defecto) ?? 0;
    elseif ($tipo === 'fecha' && $defecto === 'hoy') $d['defecto'] = 'hoy';
    elseif ($tipo === 'opcion') {
      if (!in_array(mb_strtolower((string)$defecto), $d['opciones'], true)) $errores['defecto'] = 'El valor por defecto tiene que ser una de las opciones';
      else $d['defecto'] = mb_strtolower((string)$defecto);
    } elseif (in_array($tipo, ['texto', 'largo', 'entero', 'moneda'], true) && is_scalar($defecto)) {
      $d['defecto'] = $tipo === 'entero' ? (int)$defecto : ($tipo === 'moneda' ? round((float)$defecto, 2) : mb_substr((string)$defecto, 0, 255));
    }
  } elseif ($tipo === 'opcion' && !empty($d['obligatorio']) && !$errores) {
    $d['defecto'] = $d['opciones'][0];   // un campo obligatorio de opciones empieza en la primera
  }

  if ($errores) fallar('Revisa los campos marcados', 422, $errores);
  return $d;
}

function valorCasilla(mixed $v): ?int {
  if (is_bool($v)) return (int)$v;
  $t = mb_strtolower(trim((string)$v));
  if (in_array($t, ['1', 'si', 'sí', 's', 'true', 'verdadero', 'on', 'x', 'yes'], true)) return 1;
  if (in_array($t, ['0', 'no', 'n', 'false', 'falso', 'off', ''], true)) return 0;
  return null;
}

function crearCampo(PDO $pdo, array $esquema, array $usuario, array $entrada): array {
  $recurso = texto($entrada, 'recurso', 40);
  if (!isset($esquema[$recurso]) || in_array($recurso, NO_PERSONALIZABLES, true)) fallar('Elige en qué tabla va el campo', 422, ['recurso' => 'Elige en qué tabla va el campo']);
  $propia = !empty($esquema[$recurso]['personalizada']);
  $d = definicionCampo($esquema, $entrada);

  $personalizados = count(array_filter(leerPersonalizaciones($pdo), fn($p) => $p['tipo'] === 'campo'));
  if ($personalizados >= MAX_CAMPOS_PERSONALIZADOS) fallar('Has llegado al máximo de ' . MAX_CAMPOS_PERSONALIZADOS . ' campos propios. Borra alguno que ya no uses.', 422);

  // En las tablas del ERP, los campos propios empiezan por x_: una versión nueva nunca chocará con ellos
  $base = identificador(texto($entrada, 'clave', 40) ?: $d['etiqueta'], 36);
  if ($base === '' || ctype_digit($base[0])) fallar('Revisa los campos marcados', 422, ['etiqueta' => 'El nombre tiene que empezar por una letra']);
  $clave = $propia ? $base : "x_$base";
  if ($d['tipo'] === 'relacion' && !str_ends_with($clave, '_id')) $clave .= '_id';
  if (in_array($clave, RESERVADOS, true) || isset($esquema[$recurso]['campos'][$clave]) || in_array($clave, columnas($pdo, $recurso), true)) {
    fallar('Revisa los campos marcados', 422, ['etiqueta' => 'Ya hay un campo con ese nombre en esta tabla']);
  }

  $tipoSql = tiposSql($pdo)[$d['tipo']];
  if ($d['tipo'] === 'relacion' && !esMysql($pdo)) $tipoSql .= " REFERENCES {$d['tabla']}(id)";
  conVistasRecreadas($pdo, $esquema, $usuario, fn() => $pdo->exec("ALTER TABLE $recurso ADD COLUMN $clave $tipoSql"));
  // Los registros que ya existen toman el valor por defecto (si lo hay y no es «hoy»)
  if (array_key_exists('defecto', $d) && $d['defecto'] !== 'hoy') $pdo->prepare("UPDATE $recurso SET $clave = ?")->execute([$d['defecto']]);
  $id = guardarPersonalizacion($pdo, 'campo', $recurso, $clave, $d);
  registrar($pdo, 'personalizar', $recurso, $id, "Campo «{$d['etiqueta']}» ($clave, " . mb_strtolower(TIPOS_PERSONALIZABLES[$d['tipo']]) . ") añadido a {$esquema[$recurso]['titulo']}");
  return ['id' => $id, 'clave' => $clave];
}

function editarCampo(PDO $pdo, array $esquema, int $id, array $entrada): array {
  $p = personalizacionPorId($pdo, $id, 'campo');
  $d = definicionCampo($esquema, $entrada + ['tabla' => $p['definicion']['tabla'] ?? null], $p['definicion']);
  // Las opciones que ya se usan no se pueden quitar: los registros quedarían con un valor que no existe
  if ($d['tipo'] === 'opcion') {
    $usadas = $pdo->query("SELECT DISTINCT {$p['clave']} FROM {$p['recurso']} WHERE {$p['clave']} IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $quitadas = array_values(array_diff($usadas, $d['opciones']));
    if ($quitadas) fallar('Revisa los campos marcados', 422, ['opciones' => 'No puedes quitar «' . implode('», «', $quitadas) . '»: hay registros que la usan. Cámbialos antes.']);
  }
  guardarPersonalizacion($pdo, 'campo', $p['recurso'], $p['clave'], $d, $id);
  registrar($pdo, 'personalizar', $p['recurso'], $id, "Campo «{$d['etiqueta']}» ({$p['clave']}) modificado");
  return ['id' => $id];
}

function borrarCampo(PDO $pdo, array $esquema, array $usuario, int $id): array {
  $p = personalizacionPorId($pdo, $id, 'campo');
  $clave = $p['clave'];
  // Otro campo o un proceso que dependa de este
  foreach (leerPersonalizaciones($pdo) as $otro) {
    if ($otro['tipo'] === 'flujo' && $otro['recurso'] === $p['recurso'] && in_array($clave, flujoCamposUsados($otro['definicion']), true)) {
      fallar("No se puede borrar: el proceso de {$esquema[$p['recurso']]['titulo']} usa este campo. Quítalo del proceso antes.", 409);
    }
  }
  $avisos = conVistasRecreadas($pdo, $esquema, $usuario, function () use ($pdo, $p, $clave) {
    if (!esMysql($pdo)) {
      // SQLite no puede quitar una columna con una clave ajena: se reconstruye la tabla sin ella
      foreach ($pdo->query("PRAGMA foreign_key_list({$p['recurso']})")->fetchAll() as $fk) {
        if ($fk['from'] === $clave) { reconstruirSinColumna($pdo, $p['recurso'], $clave); return; }
      }
    }
    $pdo->exec("ALTER TABLE {$p['recurso']} DROP COLUMN $clave");
  }, $clave);
  $pdo->prepare('DELETE FROM personalizaciones WHERE id = ?')->execute([$id]);
  // Se quita también de los diseños de formulario
  foreach (leerPersonalizaciones($pdo) as $f) {
    if ($f['tipo'] !== 'formulario' || $f['recurso'] !== $p['recurso']) continue;
    guardarPersonalizacion($pdo, 'formulario', $f['recurso'], $f['clave'], quitarDeFormulario($f['definicion'], $clave), $f['id']);
  }
  registrar($pdo, 'personalizar', $p['recurso'], $id, "Campo «{$p['definicion']['etiqueta']}» ($clave) borrado con sus datos");
  return ['id' => $id, 'avisos' => $avisos];
}

function quitarDeFormulario(array $d, string $clave): array {
  foreach (['orden', 'obligatorios', 'ocultos', 'columnas'] as $k) if (isset($d[$k])) $d[$k] = array_values(array_diff($d[$k], [$clave]));
  foreach (['etiquetas', 'ayudas', 'defectos'] as $k) unset($d[$k][$clave]);
  foreach ($d['secciones'] ?? [] as $i => $s) $d['secciones'][$i]['campos'] = array_values(array_diff($s['campos'], [$clave]));
  return $d;
}

// Copia la tabla sin una columna (SQLite, cuando la columna tiene clave ajena)
function reconstruirSinColumna(PDO $pdo, string $tabla, string $columna): void {
  $sql = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($tabla))->fetchColumn();
  $quedan = array_values(array_diff(columnas($pdo, $tabla), [$columna]));
  // Se quita la definición de la columna (añadida con ALTER: «, x_algo INTEGER REFERENCES otra(id)»)
  $nuevo = preg_replace('/,\s*"?' . preg_quote($columna, '/') . '"?\s+[A-Z]+(\(\d+(,\d+)?\))?(\s+REFERENCES\s+\w+\s*\(id\))?/i', '', $sql, 1);
  $lista = implode(', ', $quedan);
  $pdo->exec("ALTER TABLE $tabla RENAME TO {$tabla}__viejo");
  $pdo->exec($nuevo);
  $pdo->exec("INSERT INTO $tabla ($lista) SELECT $lista FROM {$tabla}__viejo");
  $pdo->exec("DROP TABLE {$tabla}__viejo");
}

// ---------- Tablas propias ----------

function crearTablaPropia(PDO $pdo, array $esquema, array $entrada): array {
  $errores = [];
  $titulo = texto($entrada, 'titulo', 40);
  $singular = mb_strtolower(texto($entrada, 'singular', 40));
  if ($titulo === '') $errores['titulo'] = 'Escribe el nombre de la tabla, en plural (Encargos)';
  if ($singular === '') $errores['singular'] = 'Escribe cómo se llama un registro (encargo)';
  $icono = in_array($entrada['icono'] ?? '', ICONOS_TABLA, true) ? $entrada['icono'] : 'formularios';
  $grupo = in_array($entrada['grupo'] ?? '', GRUPOS_MENU, true) ? $entrada['grupo'] : 'Mi empresa';
  $clave = 'x_' . identificador($titulo, 30);
  if ($clave === 'x_' || ctype_digit($clave[2] ?? '0')) $errores['titulo'] = 'El nombre tiene que empezar por una letra';
  elseif (isset($esquema[$clave]) || columnas($pdo, $clave)) $errores['titulo'] = 'Ya hay una tabla con ese nombre';
  $campos = array_values(array_filter((array)($entrada['campos'] ?? []), 'is_array'));
  if (!$campos) $errores['campos'] = 'Añade al menos un campo';
  if ($errores) fallar('Revisa los campos marcados', 422, $errores);
  $propias = count(array_filter(leerPersonalizaciones($pdo), fn($p) => $p['tipo'] === 'tabla'));
  if ($propias >= MAX_TABLAS_PERSONALIZADAS) fallar('Has llegado al máximo de ' . MAX_TABLAS_PERSONALIZADAS . ' tablas propias.', 422);

  $d = ['titulo' => $titulo, 'singular' => $singular, 'femenino' => !empty($entrada['femenino']), 'icono' => $icono,
    'grupo' => $grupo, 'descripcion' => texto($entrada, 'descripcion', 200) ?: null, 'principal' => null];
  $mysql = esMysql($pdo);
  $pdo->exec("CREATE TABLE $clave (id " . ($mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT')
    . ', creado ' . ($mysql ? 'TIMESTAMP' : 'DATETIME') . ' DEFAULT CURRENT_TIMESTAMP)' . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ''));
  $id = guardarPersonalizacion($pdo, 'tabla', $clave, $clave, $d);

  // Los campos se crean uno a uno, como si se añadieran después (mismo código y mismas comprobaciones)
  $esquemaConTabla = personalizarEsquema($pdo, $esquema);
  $creados = [];
  foreach ($campos as $i => $campo) {
    try {
      $creados[] = crearCampo($pdo, $esquemaConTabla, usuarioActual() ?? ['rol' => 'admin'], ['recurso' => $clave] + $campo)['clave'];
    } catch (ErrorApi $e) {
      fallar("Campo " . ($i + 1) . ': ' . (array_values($e->errores)[0] ?? $e->getMessage()), 422, ["campos.$i" => array_values($e->errores)[0] ?? $e->getMessage()]);
    }
    $esquemaConTabla = personalizarEsquema($pdo, $esquema);
  }
  $principal = texto($entrada, 'principal', 40);
  $d['principal'] = in_array($principal, $creados, true) ? $principal : ($creados[0] ?? 'id');
  guardarPersonalizacion($pdo, 'tabla', $clave, $clave, $d, $id);
  crearIndice($pdo, "idx_{$clave}_creado", $clave, 'creado');
  registrar($pdo, 'personalizar', $clave, $id, "Tabla propia «{$titulo}» ($clave) creada con " . count($creados) . ' campos');
  return ['id' => $id, 'clave' => $clave, 'campos' => $creados];
}

function editarTablaPropia(PDO $pdo, array $esquema, int $id, array $entrada): array {
  $p = personalizacionPorId($pdo, $id, 'tabla');
  $d = $p['definicion'];
  $titulo = texto($entrada, 'titulo', 40);
  $singular = mb_strtolower(texto($entrada, 'singular', 40));
  $errores = [];
  if ($titulo === '') $errores['titulo'] = 'Escribe el nombre de la tabla';
  if ($singular === '') $errores['singular'] = 'Escribe cómo se llama un registro';
  if ($errores) fallar('Revisa los campos marcados', 422, $errores);
  $principal = texto($entrada, 'principal', 40);
  $d = ['titulo' => $titulo, 'singular' => $singular, 'femenino' => !empty($entrada['femenino']),
    'icono' => in_array($entrada['icono'] ?? '', ICONOS_TABLA, true) ? $entrada['icono'] : $d['icono'],
    'grupo' => in_array($entrada['grupo'] ?? '', GRUPOS_MENU, true) ? $entrada['grupo'] : $d['grupo'],
    'descripcion' => texto($entrada, 'descripcion', 200) ?: null,
    'principal' => isset($esquema[$p['clave']]['campos'][$principal]) ? $principal : $d['principal']] ;
  guardarPersonalizacion($pdo, 'tabla', $p['clave'], $p['clave'], $d, $id);
  registrar($pdo, 'personalizar', $p['clave'], $id, "Tabla propia «{$titulo}» modificada");
  return ['id' => $id];
}

function borrarTablaPropia(PDO $pdo, array $esquema, array $usuario, int $id, array $entrada): array {
  $p = personalizacionPorId($pdo, $id, 'tabla');
  $clave = $p['clave'];
  if (mb_strtolower(texto($entrada, 'confirmacion', 60)) !== mb_strtolower($p['definicion']['titulo'])) {
    fallar('Revisa los campos marcados', 422, ['confirmacion' => "Escribe «{$p['definicion']['titulo']}» para confirmar"]);
  }
  foreach ($esquema as $otro => $modulo) {
    if ($otro === $clave) continue;
    foreach ($modulo['campos'] as $c => $def) {
      if (($def['tabla'] ?? null) === $clave) fallar("No se puede borrar: el campo «{$def['etiqueta']}» de {$modulo['titulo']} enlaza con esta tabla. Bórralo antes.", 409);
    }
  }
  $filas = (int)$pdo->query("SELECT COUNT(*) FROM $clave")->fetchColumn();
  $avisos = conVistasRecreadas($pdo, $esquema, $usuario, fn() => $pdo->exec("DROP TABLE $clave"), null, $clave);
  $pdo->prepare('DELETE FROM personalizaciones WHERE recurso = ?')->execute([$clave]);
  registrar($pdo, 'personalizar', $clave, $id, "Tabla propia «{$p['definicion']['titulo']}» ($clave) borrada con sus $filas registros");
  return ['id' => $id, 'avisos' => $avisos];
}

// ---------- Diseño de formularios y listados ----------

function guardarDisenoFormulario(PDO $pdo, array $esquema, string $recurso, array $entrada): array {
  if (!isset($esquema[$recurso]) || in_array($recurso, NO_PERSONALIZABLES, true)) fallar('Ese formulario no se puede adaptar', 422);
  $campos = $esquema[$recurso]['campos'];
  $existe = fn($c) => is_string($c) && isset($campos[$c]);
  $errores = [];
  $lista = fn($k) => array_values(array_unique(array_filter((array)($entrada[$k] ?? []), $existe)));
  $mapa = function (string $k, int $max) use ($entrada, $existe) {
    $r = [];
    foreach ((array)($entrada[$k] ?? []) as $c => $v) if ($existe($c) && is_scalar($v) && trim((string)$v) !== '') $r[$c] = mb_substr(trim((string)$v), 0, $max);
    return $r;
  };

  $d = [
    'orden' => $lista('orden'), 'obligatorios' => $lista('obligatorios'), 'ocultos' => $lista('ocultos'),
    'etiquetas' => $mapa('etiquetas', 60), 'ayudas' => $mapa('ayudas', 160), 'defectos' => $mapa('defectos', 255),
    'columnas' => array_values(array_unique(array_filter((array)($entrada['columnas'] ?? []), fn($c) => $existe($c) || ($c === 'lineas' && !empty($esquema[$recurso]['lineas']))))),
    'descripcion' => texto($entrada, 'descripcion', 200) ?: null, 'secciones' => [],
  ];
  foreach (array_slice((array)($entrada['secciones'] ?? []), 0, 8) as $i => $s) {
    $titulo = is_array($s) ? texto($s, 'titulo', 50) : '';
    $deSeccion = is_array($s) ? array_values(array_filter((array)($s['campos'] ?? []), $existe)) : [];
    if ($titulo === '' && $deSeccion) $errores["secciones.$i"] = 'Ponle un título a la sección';
    if ($titulo !== '') $d['secciones'][] = ['titulo' => $titulo, 'campos' => $deSeccion];
  }
  // Un campo oculto no puede ser obligatorio si no tiene valor por defecto: nadie podría rellenarlo
  foreach ($d['ocultos'] as $c) {
    $obligatorio = !empty($campos[$c]['obligatorio']) || in_array($c, $d['obligatorios'], true);
    $conDefecto = array_key_exists('defecto', $campos[$c]) || isset($d['defectos'][$c]);
    if ($obligatorio && !$conDefecto) $errores["ocultos.$c"] = "«{$campos[$c]['etiqueta']}» es obligatorio: para ocultarlo necesita un valor por defecto";
  }
  foreach ($d['defectos'] as $c => $v) {
    $def = $campos[$c];
    if ($def['tipo'] === 'opcion' && !in_array($v, $def['opciones'], true)) $errores["defectos.$c"] = 'Tiene que ser una de las opciones';
    if ($def['tipo'] === 'fecha' && $v !== 'hoy' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $errores["defectos.$c"] = 'Escribe «hoy» o una fecha aaaa-mm-dd';
    if (in_array($def['tipo'], ['entero', 'moneda'], true) && !is_numeric($v)) $errores["defectos.$c"] = 'Escribe un número';
    if (in_array($def['tipo'], ['relacion', 'clave', 'permisos'], true)) unset($d['defectos'][$c]);
  }
  if ($errores) fallar('Revisa el diseño del formulario', 422, $errores);

  $actual = array_values(array_filter(leerPersonalizaciones($pdo), fn($p) => $p['tipo'] === 'formulario' && $p['recurso'] === $recurso))[0] ?? null;
  $id = guardarPersonalizacion($pdo, 'formulario', $recurso, $recurso, $d, $actual['id'] ?? null);
  registrar($pdo, 'personalizar', $recurso, $id, "Formulario y listado de {$esquema[$recurso]['titulo']} adaptados");
  return ['id' => $id];
}

function borrarDisenoFormulario(PDO $pdo, array $esquema, string $recurso): array {
  $pdo->prepare("DELETE FROM personalizaciones WHERE tipo = 'formulario' AND recurso = ?")->execute([$recurso]);
  registrar($pdo, 'personalizar', $recurso, null, "Formulario de {$esquema[$recurso]['titulo']} devuelto a su diseño original");
  return ['recurso' => $recurso];
}

// ---------- Procesos (flujos de estados) ----------

const ACCIONES_FLUJO = [
  'poner_fecha'  => 'Poner la fecha de hoy en un campo',
  'sumar_stock'  => 'Sumar unidades al stock de un producto (lo fabricado entra en el almacén)',
  'crear_pedido' => 'Crear un pedido de venta con el cliente, el producto y la cantidad',
  'avisar'       => 'Abrir una incidencia para avisar al equipo',
];

function flujoCamposUsados(array $d): array {
  $usados = [$d['campo'] ?? ''];
  foreach ($d['requisitos'] ?? [] as $campos) array_push($usados, ...$campos);
  foreach ($d['acciones'] ?? [] as $accion) foreach (['campo', 'cliente', 'producto', 'cantidad', 'precio', 'guardar_en'] as $k) if (!empty($accion[$k])) $usados[] = $accion[$k];
  return array_values(array_unique(array_filter($usados)));
}

function guardarFlujo(PDO $pdo, array $esquema, string $recurso, array $entrada): array {
  $modulo = $esquema[$recurso] ?? fallar('Elige la tabla del proceso', 422);
  if (in_array($recurso, NO_PERSONALIZABLES, true)) fallar('Esa tabla no admite procesos', 422);
  $campo = texto($entrada, 'campo', 40);
  $def = $modulo['campos'][$campo] ?? null;
  if (!$def || $def['tipo'] !== 'opcion') fallar('Revisa los campos marcados', 422, ['campo' => 'Elige el campo de estado (una lista de opciones)']);
  $estados = $def['opciones'];
  $errores = [];

  $inicial = texto($entrada, 'inicial', 40) ?: ($def['defecto'] ?? $estados[0]);
  if (!in_array($inicial, $estados, true)) $errores['inicial'] = 'El paso inicial tiene que ser uno de los estados';

  $transiciones = [];
  foreach ($estados as $e) {
    $destinos = array_values(array_unique(array_filter((array)($entrada['transiciones'][$e] ?? []), fn($x) => in_array($x, $estados, true) && $x !== $e)));
    $transiciones[$e] = $destinos;
  }
  // Todos los estados tienen que poder alcanzarse desde el inicial
  $alcanzados = [$inicial => true];
  $pendientes = [$inicial];
  while ($pendientes) foreach ($transiciones[array_pop($pendientes)] ?? [] as $x) if (!isset($alcanzados[$x])) { $alcanzados[$x] = true; $pendientes[] = $x; }
  $sueltos = array_values(array_diff($estados, array_keys($alcanzados)));
  if ($sueltos && !$errores) $errores['transiciones'] = 'No se puede llegar a: «' . implode('», «', $sueltos) . '». Añade un paso que lleve a ' . (count($sueltos) > 1 ? 'ellos' : 'él') . '.';

  $requisitos = [];
  foreach ((array)($entrada['requisitos'] ?? []) as $estado => $campos) {
    if (!in_array($estado, $estados, true)) continue;
    $validos = array_values(array_filter((array)$campos, fn($c) => is_string($c) && isset($modulo['campos'][$c]) && $c !== $campo && empty($modulo['campos'][$c]['auto'])));
    if ($validos) $requisitos[$estado] = $validos;
  }

  $acciones = [];
  foreach ((array)($entrada['acciones'] ?? []) as $estado => $accion) {
    if (!in_array($estado, $estados, true) || !is_array($accion) || empty($accion['tipo'])) continue;
    $tipo = $accion['tipo'];
    $campoDe = fn($k, array $tipos, ?string $tabla = null) => isset($modulo['campos'][$accion[$k] ?? '']) && in_array($modulo['campos'][$accion[$k]]['tipo'], $tipos, true)
      && ($tabla === null || ($modulo['campos'][$accion[$k]]['tabla'] ?? null) === $tabla) ? $accion[$k] : null;
    if ($tipo === 'poner_fecha') {
      $c = $campoDe('campo', ['fecha']);
      if (!$c) $errores["acciones.$estado"] = 'Elige el campo de fecha que se rellena';
      else $acciones[$estado] = ['tipo' => $tipo, 'campo' => $c];
    } elseif ($tipo === 'sumar_stock') {
      $producto = $campoDe('producto', ['relacion'], 'productos');
      $cantidad = $campoDe('cantidad', ['entero']);
      if (!isset($esquema['productos'])) $errores["acciones.$estado"] = 'El módulo de Inventario no está activo';
      elseif (!$producto || !$cantidad) $errores["acciones.$estado"] = 'Elige el campo del producto y el de las unidades que entran';
      else $acciones[$estado] = ['tipo' => $tipo, 'producto' => $producto, 'cantidad' => $cantidad];
    } elseif ($tipo === 'crear_pedido') {
      $cliente = $campoDe('cliente', ['relacion'], 'clientes');
      $producto = $campoDe('producto', ['relacion'], 'productos');
      $cantidad = $campoDe('cantidad', ['entero']);
      $guardar = !empty($accion['guardar_en']) ? $campoDe('guardar_en', ['relacion'], 'pedidos') : null;
      $precio = !empty($accion['precio']) ? $campoDe('precio', ['moneda']) : null;   // precio pactado (si no, el del catálogo)
      if (!isset($esquema['pedidos'])) $errores["acciones.$estado"] = 'El módulo de Ventas no está activo';
      elseif (!$cliente || !$producto || !$cantidad) $errores["acciones.$estado"] = 'Para crear el pedido elige el campo del cliente, el del producto y el de la cantidad';
      else $acciones[$estado] = ['tipo' => $tipo, 'cliente' => $cliente, 'producto' => $producto, 'cantidad' => $cantidad, 'precio' => $precio, 'guardar_en' => $guardar];
    } elseif ($tipo === 'avisar') {
      $acciones[$estado] = ['tipo' => $tipo, 'mensaje' => texto($accion, 'mensaje', 120) ?: "Un registro ha pasado a «{$estado}»"];
    } else {
      $errores["acciones.$estado"] = 'Acción desconocida';
    }
  }
  if ($errores) fallar('Revisa el proceso', 422, $errores);

  $d = ['campo' => $campo, 'inicial' => $inicial, 'transiciones' => $transiciones, 'requisitos' => (object)$requisitos, 'acciones' => (object)$acciones,
    'nombre' => texto($entrada, 'nombre', 60) ?: "Proceso de {$modulo['titulo']}"];
  $d = json_decode(json_encode($d), true);
  $actual = array_values(array_filter(leerPersonalizaciones($pdo), fn($p) => $p['tipo'] === 'flujo' && $p['recurso'] === $recurso))[0] ?? null;
  $id = guardarPersonalizacion($pdo, 'flujo', $recurso, $campo, $d, $actual['id'] ?? null);
  registrar($pdo, 'personalizar', $recurso, $id, "Proceso «{$d['nombre']}» guardado: " . count($estados) . ' pasos, ' . count($acciones) . ' acciones automáticas');
  return ['id' => $id];
}

function borrarFlujo(PDO $pdo, array $esquema, string $recurso): array {
  $pdo->prepare("DELETE FROM personalizaciones WHERE tipo = 'flujo' AND recurso = ?")->execute([$recurso]);
  registrar($pdo, 'personalizar', $recurso, null, "Proceso de {$esquema[$recurso]['titulo']} desactivado");
  return ['recurso' => $recurso];
}

// Comprueba el paso de un estado a otro antes de guardar (lo llama crud()). Devuelve el estado anterior.
function comprobarFlujo(array $modulo, array &$datos, ?array $anterior): ?string {
  $flujo = $modulo['flujo'] ?? null;
  if (!$flujo) return null;
  $campo = $flujo['campo'];
  $nuevo = $datos[$campo] ?? null;
  $viejo = $anterior[$campo] ?? null;
  $errores = [];

  if ($anterior === null && $nuevo !== $flujo['inicial']) {
    $errores[$campo] = "Un registro nuevo empieza en «{$flujo['inicial']}»";
  } elseif ($anterior !== null && $nuevo !== $viejo && !in_array($nuevo, $flujo['transiciones'][$viejo] ?? [], true)) {
    $siguientes = $flujo['transiciones'][$viejo] ?? [];
    $errores[$campo] = $siguientes
      ? "Desde «{$viejo}» solo se puede pasar a «" . implode('» o «', $siguientes) . '»'
      : "«{$viejo}» es el último paso: ya no se puede cambiar";
  }
  if ($nuevo !== $viejo) {
    foreach ($flujo['requisitos'][$nuevo] ?? [] as $c) {
      // La acción «poner_fecha» rellena su campo sola: no se exige
      if (($flujo['acciones'][$nuevo]['tipo'] ?? '') === 'poner_fecha' && $flujo['acciones'][$nuevo]['campo'] === $c) continue;
      $valor = array_key_exists($c, $datos) ? $datos[$c] : ($anterior[$c] ?? null);
      if ($valor === null || $valor === '' || (($modulo['campos'][$c]['tipo'] ?? '') === 'casilla' && !$valor)) {
        $errores[$c] = "Hace falta para pasar a «{$nuevo}»";
      }
    }
  }
  if ($errores) fallar('Este paso del proceso no se puede dar todavía', 422, $errores);
  if ($nuevo !== $viejo && ($flujo['acciones'][$nuevo]['tipo'] ?? '') === 'poner_fecha') $datos[$flujo['acciones'][$nuevo]['campo']] = hoy();
  return $viejo;
}

// Acciones automáticas al llegar a un paso (dentro de la misma transacción que el cambio)
function accionesFlujo(PDO $pdo, array $config, array $esquema, string $recurso, int $id, ?string $viejo): array {
  $modulo = $esquema[$recurso];
  $flujo = $modulo['flujo'] ?? null;
  if (!$flujo) return [];
  $fila = obtener($pdo, $esquema, $recurso, $id);
  $nuevo = $fila[$flujo['campo']] ?? null;
  if ($nuevo === $viejo) return [];
  $accion = $flujo['acciones'][$nuevo] ?? null;
  if (!$accion) return [];
  $nombre = $modulo['principal'] === 'id' ? "{$modulo['singular']} #$id" : "{$modulo['singular']} «{$fila[$modulo['principal']]}»";

  if ($accion['tipo'] === 'crear_pedido') {
    if (!empty($accion['guardar_en']) && !empty($fila[$accion['guardar_en']])) return [];   // ya tiene pedido
    $pedidos = $esquema['pedidos'];
    $entrada = ['cliente_id' => $fila[$accion['cliente']] ?? null, 'fecha' => hoy(), 'estado' => $pedidos['flujo']['inicial'] ?? 'pendiente',
      'lineas' => [['producto_id' => $fila[$accion['producto']] ?? null, 'cantidad' => $fila[$accion['cantidad']] ?? null]]];
    foreach ($pedidos['campos'] as $c => $d) if (!isset($entrada[$c]) && array_key_exists('defecto', $d)) $entrada[$c] = $d['defecto'];
    try {
      [$datos, $lineas] = validarRegistro($pdo, $pedidos, $entrada, false);
    } catch (ErrorApi $e) {
      fallar("No se ha podido crear el pedido: revisa el cliente, el producto y la cantidad de $nombre", 422,
        array_filter([$accion['cliente'] => $e->errores['cliente_id'] ?? null, $accion['producto'] => $e->errores['lineas.0.producto_id'] ?? null, $accion['cantidad'] => $e->errores['lineas.0.cantidad'] ?? null]));
    }
    [$datos, $lineas] = antesDeGuardar($pdo, 'pedidos', $datos, $lineas, null);
    $pdo->prepare('INSERT INTO pedidos (' . implode(', ', array_keys($datos)) . ') VALUES (' . implode(', ', array_fill(0, count($datos), '?')) . ')')->execute(array_values($datos));
    $pedidoId = (int)$pdo->lastInsertId();
    guardarLineas($pdo, $pedidos, $pedidoId, $lineas);
    if (!empty($accion['precio']) && ($fila[$accion['precio']] ?? null) !== null) {
      $pdo->prepare('UPDATE pedido_lineas SET precio = ? WHERE pedido_id = ?')->execute([round((float)$fila[$accion['precio']], 2), $pedidoId]);
    }
    registrar($pdo, 'crear', 'pedidos', $pedidoId, "Pedido #$pedidoId creado automáticamente al pasar $nombre a «{$nuevo}»");
    if (!empty($accion['guardar_en'])) $pdo->prepare("UPDATE $recurso SET {$accion['guardar_en']} = ? WHERE id = ?")->execute([$pedidoId, $id]);
    return ['pedido' => $pedidoId, 'mensaje' => "Se ha creado el pedido #$pedidoId"];
  }
  if ($accion['tipo'] === 'sumar_stock') {
    $producto = (int)($fila[$accion['producto']] ?? 0);
    $unidades = (int)($fila[$accion['cantidad']] ?? 0);
    if (!$producto || $unidades <= 0) fallar("Para pasar a «{$nuevo}» hace falta el producto y las unidades", 422,
      array_filter([$accion['producto'] => $producto ? null : 'Hace falta para sumar al stock', $accion['cantidad'] => $unidades > 0 ? null : 'Escribe cuántas unidades entran']));
    sumarStock($pdo, [['producto_id' => $producto, 'cantidad' => $unidades]]);
    $nombreProducto = (string)$pdo->query('SELECT nombre FROM productos WHERE id = ' . $producto)->fetchColumn();
    registrar($pdo, 'editar', 'productos', $producto, "Stock de «{$nombreProducto}» +$unidades uds. al pasar $nombre a «{$nuevo}»");
    return ['mensaje' => "Han entrado $unidades uds. de {$nombreProducto} en el almacén"];
  }
  if ($accion['tipo'] === 'avisar' && isset($esquema['incidencias'])) {
    $pdo->prepare('INSERT INTO incidencias (titulo, fecha, tipo, gravedad, estado, descripcion) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([mb_substr("{$accion['mensaje']}: $nombre", 0, 255), hoy(), 'otro', 'media', 'abierta', "Aviso automático del proceso «{$flujo['nombre']}» de {$modulo['titulo']}."]);
    registrar($pdo, 'crear', 'incidencias', (int)$pdo->lastInsertId(), "Aviso automático: {$accion['mensaje']}");
    return ['mensaje' => 'Se ha avisado al equipo en Incidencias'];
  }
  return [];
}

// ---------- Vistas de la base de datos ----------

function listarVistas(PDO $pdo): array {
  return array_values(array_map(fn($p) => ['id' => $p['id'], 'clave' => $p['clave'], 'titulo' => $p['definicion']['titulo'],
    'descripcion' => $p['definicion']['descripcion'] ?? null, 'recurso' => $p['recurso'], 'columnas' => $p['definicion']['columnas'] ?? [],
    'consulta' => $p['definicion']['consulta'], 'sql' => $p['definicion']['sql'] ?? null],
    array_filter(leerPersonalizaciones($pdo), fn($p) => $p['tipo'] === 'vista')));
}

// SQL de una vista: el del constructor, con los valores escritos (una vista no admite parámetros)
function sqlVista(PDO $pdo, array $esquema, array $usuario, array $consulta): array {
  unset($consulta['cruzar']);
  [$sql, $valores, $columnas] = construirConsulta($esquema, $usuario, $consulta);
  foreach ($valores as $v) $sql = preg_replace('/\?/', str_replace(['\\', '$'], ['\\\\', '\\$'], $pdo->quote((string)$v)), $sql, 1);
  // Una vista devuelve todas sus filas: el límite lo pone quien la consulta
  return [preg_replace('/ LIMIT \d+$/', '', $sql), $columnas];
}

function crearVista(PDO $pdo, array $esquema, array $usuario, array $entrada): array {
  $titulo = texto($entrada, 'titulo', 60);
  if ($titulo === '') fallar('Revisa los campos marcados', 422, ['titulo' => 'Ponle un nombre a la vista']);
  $clave = 'v_' . identificador($titulo, 36);
  if ($clave === 'v_' || in_array($clave, array_column(listarVistas($pdo), 'clave'), true)) fallar('Revisa los campos marcados', 422, ['titulo' => 'Ya hay una vista con ese nombre']);
  $consulta = is_array($entrada['consulta'] ?? null) ? $entrada['consulta'] : fallar('Falta la consulta de la vista', 422);
  [$sql, $columnas] = sqlVista($pdo, $esquema, $usuario, $consulta);
  $pdo->exec("CREATE VIEW $clave AS $sql");
  $d = ['titulo' => $titulo, 'descripcion' => texto($entrada, 'descripcion', 200) ?: null, 'consulta' => $consulta, 'columnas' => $columnas, 'sql' => "CREATE VIEW $clave AS $sql"];
  $id = guardarPersonalizacion($pdo, 'vista', (string)$consulta['recurso'], $clave, $d);
  registrar($pdo, 'personalizar', 'vistas', $id, "Vista «{$titulo}» ($clave) creada sobre {$esquema[$consulta['recurso']]['titulo']}");
  return ['id' => $id, 'clave' => $clave, 'sql' => $d['sql']];
}

function borrarVista(PDO $pdo, int $id): array {
  $p = personalizacionPorId($pdo, $id, 'vista');
  $pdo->exec("DROP VIEW IF EXISTS {$p['clave']}");
  $pdo->prepare('DELETE FROM personalizaciones WHERE id = ?')->execute([$id]);
  registrar($pdo, 'personalizar', 'vistas', $id, "Vista «{$p['definicion']['titulo']}» ({$p['clave']}) borrada");
  return ['id' => $id];
}

function datosVista(PDO $pdo, string $clave): array {
  $vista = array_values(array_filter(listarVistas($pdo), fn($v) => $v['clave'] === $clave))[0] ?? fallar('Esa vista no existe', 404);
  $inicio = hrtime(true);
  $filas = $pdo->query("SELECT * FROM {$vista['clave']} LIMIT " . LIMITE_FILAS)->fetchAll();
  return $vista + ['filas' => normalizarFilas($vista['columnas'], $filas), 'ms' => round((hrtime(true) - $inicio) / 1e6, 1)];
}

// Las vistas dependen de las columnas: antes de un cambio de estructura se quitan y después se vuelven a crear.
// Las que ya no se pueden crear (usaban lo que se ha borrado) se eliminan y se avisa.
function conVistasRecreadas(PDO $pdo, array $esquema, array $usuario, callable $cambio, ?string $columna = null, ?string $tabla = null): array {
  $vistas = listarVistas($pdo);
  foreach ($vistas as $v) $pdo->exec("DROP VIEW IF EXISTS {$v['clave']}");
  $cambio();
  $avisos = [];
  $esquemaNuevo = personalizarEsquema($pdo, $esquema);
  if ($columna !== null) foreach ($esquemaNuevo as $r => $m) unset($esquemaNuevo[$r]['campos'][$columna]);
  if ($tabla !== null) unset($esquemaNuevo[$tabla]);
  foreach ($vistas as $v) {
    try {
      [$sql] = sqlVista($pdo, $esquemaNuevo, $usuario, $v['consulta']);
      $pdo->exec("CREATE VIEW {$v['clave']} AS $sql");
    } catch (Throwable $e) {
      $pdo->prepare('DELETE FROM personalizaciones WHERE id = ?')->execute([$v['id']]);
      $avisos[] = "La vista «{$v['titulo']}» usaba lo que se ha borrado y se ha eliminado";
    }
  }
  return $avisos;
}

// ---------- Paquete de personalización: exportar e importar ----------

// Todo lo adaptado en un JSON, para llevarlo a otra instalación o guardarlo con la documentación
function exportarPersonalizacion(PDO $pdo, array $config): array {
  return [
    'aplicacion' => $config['app']['nombre'], 'version' => VERSION_APP, 'fecha' => date('c'), 'empresa' => $config['empresa']['nombre'],
    'personalizaciones' => array_map(fn($p) => ['tipo' => $p['tipo'], 'recurso' => $p['recurso'], 'clave' => $p['clave'], 'definicion' => $p['definicion']], leerPersonalizaciones($pdo)),
  ];
}

// Aplica un paquete exportado. Usa las mismas funciones que la pantalla, así que todo se comprueba igual.
function importarPersonalizacion(PDO $pdo, array $esquemaBase, array $usuario, array $paquete): array {
  $lista = is_array($paquete['personalizaciones'] ?? null) ? $paquete['personalizaciones'] : fallar('El archivo no es un paquete de personalización', 422);
  $hechos = [];
  $esquema = fn() => personalizarEsquema($pdo, $esquemaBase);

  // Primero las tablas (con sus campos), después los campos sueltos y al final formularios, procesos y vistas
  $tablas = array_filter($lista, fn($p) => ($p['tipo'] ?? '') === 'tabla');
  $campos = array_filter($lista, fn($p) => ($p['tipo'] ?? '') === 'campo');
  foreach ($tablas as $t) {
    if (isset($esquema()[$t['clave']])) continue;
    $deTabla = array_values(array_filter($campos, fn($c) => $c['recurso'] === $t['clave']));
    // Los enlaces a otras tablas propias se crean después, cuando ya existan todas
    $ahora = array_values(array_filter($deTabla, fn($c) => ($c['definicion']['tipo'] ?? '') !== 'relacion' || isset($esquema()[$c['definicion']['tabla'] ?? ''])));
    $r = crearTablaPropia($pdo, $esquemaBase, $t['definicion'] + ['campos' => array_map(fn($c) => $c['definicion'] + ['clave' => preg_replace('/_id$/', '', $c['clave'])], $ahora)]);
    if (!empty($t['definicion']['principal'])) editarTablaPropia($pdo, $esquema(), $r['id'], $t['definicion']);
    $hechos[] = "Tabla {$t['definicion']['titulo']}";
    $campos = array_filter($campos, fn($c) => !in_array($c, $ahora, true));
  }
  foreach ($campos as $c) {
    if (isset($esquema()[$c['recurso']]['campos'][$c['clave']])) continue;
    crearCampo($pdo, $esquema(), $usuario, $c['definicion'] + ['recurso' => $c['recurso'], 'clave' => preg_replace(['/^x_/', '/_id$/'], '', $c['clave'])]);
    $hechos[] = "Campo {$c['definicion']['etiqueta']}";
  }
  foreach ($lista as $p) {
    if (($p['tipo'] ?? '') === 'formulario') { guardarDisenoFormulario($pdo, $esquema(), $p['recurso'], $p['definicion']); $hechos[] = "Formulario de {$p['recurso']}"; }
  }
  foreach ($lista as $p) {
    if (($p['tipo'] ?? '') === 'flujo') { guardarFlujo($pdo, $esquema(), $p['recurso'], $p['definicion']); $hechos[] = "Proceso {$p['definicion']['nombre']}"; }
  }
  foreach ($lista as $p) {
    if (($p['tipo'] ?? '') === 'vista' && !in_array($p['clave'], array_column(listarVistas($pdo), 'clave'), true)) {
      crearVista($pdo, $esquema(), $usuario, $p['definicion']);
      $hechos[] = "Vista {$p['definicion']['titulo']}";
    }
  }
  return ['aplicados' => $hechos];
}

// ---------- Rutas: api.php?recurso=personalizar ----------

function rutaPersonalizar(PDO $pdo, array $esquemaBase, array $esquema, array $usuario, string $metodo, ?int $id): never {
  $que = (string)($_GET['que'] ?? '');
  $recurso = (string)($_GET['tabla'] ?? '');
  if ($metodo === 'GET') {
    if ($que === 'exportar') {
      registrar($pdo, 'exportar', 'personalizar', null, 'Paquete de personalización exportado');
      responder(exportarPersonalizacion($pdo, $GLOBALS['config_erp']));
    }
    responder(resumenPersonalizacion($pdo, $esquemaBase, $esquema, $usuario));
  }
  exigirPermiso($esquema, $usuario, 'editar', 'personalizar');
  $entrada = $metodo === 'DELETE' && ($_SERVER['CONTENT_LENGTH'] ?? 0) == 0 ? [] : leerCuerpo();

  // SQLite: toda la operación (estructura + definición + registro) se deshace si algo falla
  $mysql = esMysql($pdo);
  if (!$mysql) $pdo->beginTransaction();
  try {
    $resultado = match ("$metodo $que") {
      'POST campo'       => crearCampo($pdo, $esquema, $usuario, $entrada),
      'PUT campo'        => editarCampo($pdo, $esquema, exigirIdDevolver($id), $entrada),
      'DELETE campo'     => borrarCampo($pdo, $esquema, $usuario, exigirIdDevolver($id)),
      'POST tabla'       => crearTablaPropia($pdo, $esquemaBase, $entrada),
      'PUT tabla'        => editarTablaPropia($pdo, $esquema, exigirIdDevolver($id), $entrada),
      'DELETE tabla'     => borrarTablaPropia($pdo, $esquema, $usuario, exigirIdDevolver($id), $entrada),
      'PUT formulario'   => guardarDisenoFormulario($pdo, $esquema, $recurso, $entrada),
      'DELETE formulario' => borrarDisenoFormulario($pdo, $esquema, $recurso),
      'PUT flujo'        => guardarFlujo($pdo, $esquema, $recurso, $entrada),
      'DELETE flujo'     => borrarFlujo($pdo, $esquema, $recurso),
      'POST vista'       => crearVista($pdo, $esquema, $usuario, $entrada),
      'DELETE vista'     => borrarVista($pdo, exigirIdDevolver($id)),
      'POST importar'    => importarPersonalizacion($pdo, $esquemaBase, $usuario, $entrada),
      default            => fallar('Operación de personalización desconocida', 400),
    };
    if (!$mysql) $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  responder($resultado, $metodo === 'POST' ? 201 : 200);
}

function exigirIdDevolver(?int $id): int {
  exigirId($id);
  return $id;
}
