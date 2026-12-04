<?php
// Carga Lluerna Ceràmica S.L. (empresa ficticia, RA4 de 0491) en una cuenta de empresa del ERP: su adaptación, sus hojas
// de Excel y catorce meses de actividad, con las mismas funciones que usa el ERP al trabajar con él.
//
//   php empresa/lluerna/cargar.php --cuenta=gerencia@lluerna.example [--vaciar] [--hasta=2026-11-04]
//   php empresa/lluerna/cargar.php --principal          (en el ERP principal: solo para una instalación de pruebas vacía)
//   Pruebas: --sqlite=ruta --instalacion=ruta --integraciones=ruta
//
// Qué hace, en orden:
//   1. Datos de la empresa e identidad (logotipo, color, IBAN, condiciones de pago).
//   2. Su adaptación: personalizacion.json (campos, tablas, formularios, procesos y vistas), con importarPersonalizacion().
//   3. Sus hojas de Excel (datos/*.csv) con el importador del ERP, como haría la empresa el primer día.
//   4. La actividad día a día desde el 1 de septiembre de 2025: pedidos que pasan por su proceso (pendiente → enviado →
//      entregado) y se facturan con su fecha, lotes de producción que suman stock al llegar al almacén, encargos a medida
//      que crean su pedido al entregarse, compras a proveedores, una factura rectificativa e incidencias.
//      Todo pasa por guardarRegistro(): las mismas validaciones, procesos y reglas de stock que en la pantalla.
//   5. Consultas guardadas, informes a medida y paneles de control.
//   6. Si la cuenta tiene SBD conectado: procedimientos del ERP y de Lluerna, sincronización y cierres de mes.
// Siempre salen los mismos datos (semilla fija).

$opciones = getopt('', ['cuenta:', 'principal', 'vaciar', 'hasta:', 'sqlite:', 'instalacion:', 'integraciones:']);
if (isset($opciones['sqlite'])) putenv('ERP_SQLITE=' . $opciones['sqlite']);
if (isset($opciones['instalacion'])) putenv('ERP_INSTALACION=' . $opciones['instalacion']);
if (isset($opciones['integraciones'])) putenv('ERP_INTEGRACIONES=' . $opciones['integraciones']);
require __DIR__ . '/../../scripts/comun.php';
$config['integraciones'] = getenv('ERP_INTEGRACIONES') ?: null;

const INICIO = '2025-09-01';
$cuenta = $opciones['cuenta'] ?? null;
if ($cuenta === null && !isset($opciones['principal'])) exit("Uso: php empresa/lluerna/cargar.php --cuenta=email [--vaciar]  (o --principal)\n");
$hasta = $opciones['hasta'] ?? date('Y-m-d');
$aqui = __DIR__;
$paso = fn(string $texto) => print("· $texto\n");

try {
  [$pdo, $config, $esquema, $esquemaBase, $usuario] = abrirEmpresa($config, $esquema, $cuenta);
  if ((int)$pdo->query('SELECT COUNT(*) FROM clientes')->fetchColumn() > 0) {
    if (!isset($opciones['vaciar']) || $cuenta === null) throw new RuntimeException('La empresa ya tiene datos. Con --cuenta se puede volver a cargar desde cero añadiendo --vaciar.');
    $general = $GLOBALS['pdo_general'];
    borrarCuenta($general, $config, $usuario['id']);
    [$pdo, $config, $esquema, $esquemaBase, $usuario] = abrirEmpresa(require dirname(__DIR__, 2) . '/api/config.php', require dirname(__DIR__, 2) . '/api/esquema.php', $cuenta);
    $paso('Datos anteriores de la cuenta borrados');
  }
  mt_srand(2026);
  $GLOBALS['sin_registro'] = true;   // el historial no llena el registro de operaciones con fechas de hoy

  // ---------- 1. Empresa e identidad ----------
  $ajustes = leerAjustes($pdo, $config, $GLOBALS['catalogo']);
  $ajustes = cambiarAjustes($pdo, $ajustes, [
    'empresa' => ['nombre' => 'Lluerna Ceràmica S.L.', 'nif' => 'B98765431', 'direccion' => 'Pol. Ind. La Cova, nave 7 · 46940 Manises (València)', 'email' => 'administracion@lluerna.example'],
    'iva' => 21, 'serie_factura' => 'LL', 'serie_rectificativa' => 'LR', 'stock_minimo' => 15, 'por_pagina' => 15,
    'marca' => ['logo' => 'data:image/png;base64,' . base64_encode(file_get_contents("$aqui/logo.png")), 'color' => '#1F4E5F',
      'iban' => 'ES6690001234561234567890', 'condiciones' => 'Transferencia bancaria. Restaurantes, hoteles y tiendas: a 30 días de la fecha de factura salvo otro acuerdo.',
      'pie_factura' => 'Lluerna Ceràmica S.L. · Inscrita en el Registro Mercantil de València (datos ficticios). Sus datos se tratan solo para gestionar sus pedidos.'],
  ]);
  $config = aplicarAjustes($config, $esquemaBase, $ajustes);
  $GLOBALS['config_erp'] = $config;
  $GLOBALS['marca_empresa'] = $ajustes['marca'];
  $paso('Empresa: Lluerna Ceràmica S.L., series LL/LR, logotipo e IBAN');

  // ---------- 2. Adaptación ----------
  $pdo->beginTransaction();
  $hechos = importarPersonalizacion($pdo, $esquemaBase, $usuario, json_decode(file_get_contents("$aqui/personalizacion.json"), true));
  $pdo->commit();
  $esquema = personalizarEsquema($pdo, $esquemaBase);
  $paso('Adaptación aplicada: ' . count($hechos['aplicados']) . ' cambios (campos, tablas, formularios, procesos y vistas)');

  // ---------- 3. Hojas de Excel ----------
  foreach (['clientes', 'proveedores', 'productos'] as $recurso) {
    $r = importar($pdo, $esquema, $usuario, $recurso, ['contenido' => file_get_contents("$aqui/datos/$recurso.csv"), 'formato' => 'csv', 'nombre' => "$recurso.csv", 'modo' => 'omitir']);
    $paso("Importado $recurso.csv: {$r['importadas']} registros" . ($r['con_errores'] ?? 0 ? " ({$r['con_errores']} filas con errores)" : ''));
  }
  $pdo->exec("UPDATE productos SET creado = '" . INICIO . " 09:00:00'");

  // ---------- 4. Actividad ----------
  $pdo->beginTransaction();
  $sim = new Simulacion($pdo, $config, $esquema, $hasta);
  $sim->ejecutar();
  $pdo->commit();
  foreach ($sim->resumen() as $linea) $paso($linea);

  // ---------- 5. Consultas, informes a medida y paneles ----------
  $pdo->beginTransaction();
  require "$aqui/analisis.php";
  [$consultas, $informes, $paneles] = cargarAnalisis($pdo, $esquema, $usuario);
  $pdo->commit();
  $paso("Análisis: $consultas consultas guardadas, $informes informes a medida y $paneles paneles de control");

  // ---------- 6. SBD ----------
  $GLOBALS['sin_registro'] = false;
  if (configSbd() !== null) {
    $versionErp = instalarArchivoSbd($pdo, dirname(__DIR__, 2) . '/integraciones/sbd/procedimientos.sbd', 'Procedimientos del ERP v' . VERSION_APP);
    $propios = instalarArchivoSbd($pdo, "$aqui/procedimientos.sbd", 'Adaptados a Lluerna: plazos de fabricación, lotes en el taller, colecciones, canales y hornos');
    $sinc = sincronizarSbd($pdo, $esquema, 'manual');
    $cierres = 0;
    for ($mes = new DateTimeImmutable(INICIO); $mes->format('Y-m') < substr($hasta, 0, 7); $mes = $mes->modify('+1 month')) {
      ejecutarProcedimientoSbd($pdo, 'cerrar_mes', [$mes->format('Y-m-01'), $mes->format('Y-m-t'), $mes->format('Y-m')], false);
      $cierres++;
    }
    $paso('SBD: ' . count($versionErp['instalados']) . ' procedimientos del ERP, ' . count($propios['instalados']) . " propios, {$sinc['total']} filas sincronizadas y $cierres meses cerrados");
  } else {
    $paso('SBD: esta cuenta no tiene una base conectada (despliegue/integrar-sbd.sh)');
  }
  registrar($pdo, 'importar', 'sistema', null, 'Puesta en marcha de Lluerna: adaptación, hojas de Excel y actividad desde ' . INICIO . ' (empresa ficticia)');
  echo "✓ Lluerna Ceràmica cargada" . ($cuenta ? " en la cuenta $cuenta" : ' en el ERP principal') . "\n";
} catch (Throwable $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  fwrite(STDERR, "✗ {$e->getMessage()}" . ($e instanceof ErrorApi && $e->errores ? ' ' . json_encode($e->errores, JSON_UNESCAPED_UNICODE) : '') . "\n");
  exit(1);
}

// =====================================================================================================================
// Simulación de catorce meses de actividad
// =====================================================================================================================

final class Simulacion {
  private array $productos = [];      // id => fila
  private array $clientes = [];       // id => fila + preferencias
  private array $proveedorDe = [];    // categoría de complemento => proveedor
  private array $agenda = [];         // fecha => [[tipo, datos], …]
  private array $enTaller = [];       // producto => piezas en lotes sin terminar
  private array $cuenta = ['pedidos' => 0, 'cancelados' => 0, 'facturas' => 0, 'lotes' => 0, 'encargos' => 0, 'compras' => 0, 'rectificativas' => 0, 'incidencias' => 0, 'sin_stock' => 0];
  private int $numeroLote = 0;
  private string $hoy;

  public function __construct(private PDO $pdo, private array $config, private array $esquema, private string $hasta) {
    foreach ($pdo->query('SELECT * FROM productos ORDER BY id')->fetchAll() as $p) $this->productos[(int)$p['id']] = $p;
    $colecciones = ['albufera', 'horta', 'salnitre', 'mediterrània'];
    foreach ($pdo->query('SELECT * FROM clientes ORDER BY id')->fetchAll() as $c) {
      if ($c['estado'] !== 'activo') continue;
      $c['favorita'] = $colecciones[mt_rand(0, 2)];   // mediterrània es para piezas sueltas
      // Desde cuándo compra: la mitad desde el principio, el resto se va incorporando
      $c['alta'] = mt_rand(0, 1) ? INICIO : date('Y-m-d', strtotime(INICIO . ' +' . mt_rand(10, 360) . ' days'));
      $c['proxima'] = $c['canal'] = null;
      $this->clientes[(int)$c['id']] = $c;
    }
    foreach ($pdo->query('SELECT id, nombre FROM proveedores')->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $nombre) {
      if (str_contains($nombre, 'Teixits')) $this->proveedorDe['Textil'] = (int)$id;
      if (str_contains($nombre, 'Olivera')) $this->proveedorDe['Madera'] = (int)$id;
      if (str_contains($nombre, 'Cartonatges')) $this->proveedorDe['Embalaje'] = (int)$id;
    }
    foreach ($this->clientes as $id => $c) $this->clientes[$id]['proxima'] = $this->siguienteCompra($c, $c['alta']);
  }

  // ---------- Bucle de días ----------

  public function ejecutar(): void {
    for ($dia = INICIO; $dia <= $this->hasta; $dia = date('Y-m-d', strtotime("$dia +1 day"))) {
      $this->hoy = $GLOBALS['fecha_simulada'] = $dia;
      // Lo de hoy, en el orden en que se programó (también lo que se programa para hoy mientras tanto)
      while (!empty($this->agenda[$dia])) {
        [$tipo, $datos] = array_shift($this->agenda[$dia]);
        $this->{$tipo}(...$datos);
      }
      unset($this->agenda[$dia]);
      $laborable = (int)date('N', strtotime($dia)) <= 5;
      if ($laborable) {
        $this->pedidosDelDia();
        $this->producir();
        $this->reponerComplementos();
        if (mt_rand(1, 100) <= 13) $this->nuevoEncargo();
      }
      if (mt_rand(1, 100) <= ($laborable ? 45 : 60)) $this->pedidoOnline();   // la tienda online vende todos los días
      $this->incidenciasDelDia();
    }
    unset($GLOBALS['fecha_simulada']);
  }

  private function programar(int $dias, string $tipo, array $datos): void {
    $fecha = date('Y-m-d', strtotime("{$this->hoy} +$dias days"));
    while ((int)date('N', strtotime($fecha)) > 5) $fecha = date('Y-m-d', strtotime("$fecha +1 day"));   // el taller no abre en fin de semana
    if ($fecha <= $this->hasta) $this->agenda[$fecha][] = [$tipo, $datos];
  }

  // Guarda con las reglas del ERP y pone la fecha de creación del día simulado
  private function guardar(string $tabla, array $entrada, ?int $id = null): array {
    $fila = guardarRegistro($this->pdo, $this->config, $this->esquema, $tabla, $entrada, $id);
    if ($id === null) $this->pdo->prepare("UPDATE $tabla SET creado = ? WHERE id = ?")->execute([$this->hoy . sprintf(' %02d:%02d:00', mt_rand(8, 18), mt_rand(0, 59)), $fila['id']]);
    return $fila;
  }

  // Un registro completo listo para editarlo (la API pide el registro entero)
  private function cuerpo(string $tabla, array $fila, array $cambios = []): array {
    $modulo = $this->esquema[$tabla];
    $cuerpo = [];
    foreach ($modulo['campos'] as $c => $d) if (empty($d['auto']) && $d['tipo'] !== 'clave') $cuerpo[$c] = $fila[$c] ?? null;
    if (!empty($modulo['lineas'])) $cuerpo['lineas'] = array_map(fn($l) => ['producto_id' => $l['producto_id'], 'cantidad' => $l['cantidad']], $fila['lineas']);
    return $cambios + $cuerpo;
  }

  private function stock(int $producto): int {
    return (int)$this->pdo->query("SELECT stock FROM productos WHERE id = $producto")->fetchColumn();
  }

  // ---------- Pedidos ----------

  // Estacionalidad: primavera (terrazas) y Navidad venden más; agosto, poco
  private function temporada(): float {
    return [1 => .8, 2 => .9, 3 => 1.15, 4 => 1.3, 5 => 1.35, 6 => 1.1, 7 => .8, 8 => .45, 9 => 1.0, 10 => 1.05, 11 => 1.3, 12 => 1.45][(int)substr($this->hoy, 5, 2)];
  }

  private function siguienteCompra(array $c, string $desde): string {
    [$min, $max] = ['restaurante' => [16, 36], 'hotel' => [28, 55], 'tienda' => [20, 42], 'distribuidor' => [14, 28], 'particular' => [60, 260]][$c['x_canal']];
    return date('Y-m-d', strtotime("$desde +" . (int)round(mt_rand($min, $max) / $this->temporadaDe($desde)) . ' days'));
  }

  private function temporadaDe(string $fecha): float {
    $guardado = $this->hoy ?? $fecha;
    $this->hoy = $fecha;
    $t = $this->temporada();
    $this->hoy = $guardado;
    return $t;
  }

  private function pedidosDelDia(): void {
    foreach ($this->clientes as $id => $c) {
      if ($c['x_canal'] === 'particular' || $c['proxima'] > $this->hoy) continue;
      $this->nuevoPedido($c);
      $this->clientes[$id]['proxima'] = $this->siguienteCompra($c, $this->hoy);
    }
  }

  private function pedidoOnline(): void {
    $particulares = array_values(array_filter($this->clientes, fn($c) => $c['x_canal'] === 'particular' && $c['alta'] <= $this->hoy));
    if ($particulares && mt_rand(1, 100) <= 100 * min(1, .55 * $this->temporada())) $this->nuevoPedido($particulares[array_rand($particulares)]);
  }

  private function nuevoPedido(array $c): void {
    $canal = $c['x_canal'];
    [$nLineas, $min, $max] = ['restaurante' => [[2, 4], 12, 36], 'hotel' => [[3, 5], 24, 72], 'tienda' => [[3, 6], 4, 12], 'distribuidor' => [[4, 7], 24, 60], 'particular' => [[1, 3], 1, 6]][$canal];
    $candidatos = array_filter($this->productos, fn($p) => $canal === 'particular' || $canal === 'tienda'
      ? true : ($p['x_coleccion'] === $c['favorita'] || ($p['x_coleccion'] !== 'complementos' && mt_rand(1, 100) <= 15)));
    $candidatos = array_filter($candidatos, fn($p) => $p['x_coleccion'] !== 'complementos' || in_array($canal, ['tienda', 'particular'], true));
    $ids = array_keys($candidatos);
    shuffle($ids);
    $lineas = [];
    foreach (array_slice($ids, 0, mt_rand(...$nLineas)) as $p) {
      $cantidad = mt_rand($min, $max);
      if (in_array($this->productos[$p]['categoria'], ['Jarra', 'Fuente', 'Mesa', 'Textil', 'Madera'], true)) $cantidad = max(1, intdiv($cantidad, 4));
      $cantidad = min($cantidad, $this->stock($p));
      if ($cantidad > 0) $lineas[] = ['producto_id' => $p, 'cantidad' => $cantidad];
      else $this->cuenta['sin_stock']++;
    }
    if ($canal === 'particular' && mt_rand(1, 100) <= 40 && ($caja = $this->idPorNombre('Caja de regalo')) && $this->stock($caja) > 0) $lineas[] = ['producto_id' => $caja, 'cantidad' => 1];
    if (!$lineas) return;
    $venta = $canal === 'particular' ? 'tienda online' : ([0, 'comercial', 'comercial', 'comercial', 'teléfono', 'teléfono', 'feria'][mt_rand(1, 6)]);
    if ($venta === 'feria' && !in_array(substr($this->hoy, 5, 2), ['09', '03'], true)) $venta = 'comercial';   // ferias de septiembre y marzo
    $pedido = $this->guardar('pedidos', ['cliente_id' => $c['id'], 'fecha' => $this->hoy, 'estado' => 'pendiente', 'x_canal_venta' => $venta,
      'x_entrega_prevista' => date('Y-m-d', strtotime("{$this->hoy} +" . ($canal === 'particular' ? mt_rand(3, 6) : mt_rand(7, 14)) . ' days')), 'lineas' => $lineas]);
    $this->cuenta['pedidos']++;
    if (mt_rand(1, 100) <= 3) $this->programar(mt_rand(1, 3), 'cancelarPedido', [$pedido['id']]);
    else $this->programar(mt_rand(1, 3), 'enviarPedido', [$pedido['id']]);
  }

  private function idPorNombre(string $nombre): ?int {
    foreach ($this->productos as $id => $p) if ($p['nombre'] === $nombre) return $id;
    return null;
  }

  private function cambiarEstado(string $tabla, int $id, string $campo, string $estado, array $mas = []): array {
    $fila = obtener($this->pdo, $this->esquema, $tabla, $id);
    return guardarRegistro($this->pdo, $this->config, $this->esquema, $tabla, $this->cuerpo($tabla, $fila, [$campo => $estado] + $mas), $id);
  }

  public function enviarPedido(int $id): void {
    $this->cambiarEstado('pedidos', $id, 'estado', 'enviado');
    $this->programar(mt_rand(1, 4), 'entregarPedido', [$id]);
  }

  public function cancelarPedido(int $id): void {
    $this->cambiarEstado('pedidos', $id, 'estado', 'cancelado');
    $this->cuenta['cancelados']++;
  }

  public function entregarPedido(int $id): void {
    $this->cambiarEstado('pedidos', $id, 'estado', 'entregado');
    // Se factura el mismo día de la entrega (o el siguiente laborable, si el pedido llegó tarde)
    $this->programar(mt_rand(0, 1), 'facturarPedido', [$id]);
  }

  public function facturarPedido(int $id): void {
    $factura = facturar($this->pdo, $this->config, $id, $this->hoy, false);
    $this->pdo->prepare('UPDATE facturas SET creado = ? WHERE id = ?')->execute([$this->hoy . ' 17:30:00', $factura['id']]);
    $this->cuenta['facturas']++;
    // Una vez: la factura salió con el CIF antiguo del cliente. Se rectifica y se emite otra con el correcto.
    if ($this->cuenta['facturas'] === 87) $this->programar(6, 'rectificarFactura', [$factura['id'], $id, 'El cliente cambió de razón social y la factura salió con el CIF antiguo']);
    if ($this->cuenta['facturas'] === 191) $this->programar(4, 'rectificarFactura', [$factura['id'], $id, 'Dirección de facturación equivocada: el cliente factura desde su sede central']);
  }

  public function rectificarFactura(int $facturaId, int $pedidoId, string $motivo): void {
    rectificar($this->pdo, $this->config, $facturaId, $motivo, $this->hoy, false);
    $nueva = facturar($this->pdo, $this->config, $pedidoId, $this->hoy, false);
    $this->pdo->prepare('UPDATE facturas SET creado = ? WHERE id IN (?, ?)')->execute([$this->hoy . ' 12:00:00', $nueva['id'], $nueva['id'] - 1]);
    $this->cuenta['rectificativas']++;
  }

  // ---------- Producción ----------

  private function producir(): void {
    $abiertos = array_sum(array_map(fn($n) => $n > 0 ? 1 : 0, $this->enTaller));
    foreach ($this->productos as $id => $p) {
      if ($p['x_coleccion'] === 'complementos' || $abiertos >= 7) continue;
      $minimo = $p['x_coleccion'] === 'mediterrània' ? 10 : 35;
      if ($this->stock($id) + ($this->enTaller[$id] ?? 0) >= $minimo) continue;
      $piezas = $p['x_coleccion'] === 'mediterrània' ? mt_rand(18, 36) : mt_rand(70, 150);
      if (in_array($p['categoria'], ['Jarra', 'Fuente', 'Mesa'], true)) $piezas = intdiv($piezas, 3);
      $this->nuevoLote($id, $piezas);
      $abiertos++;
    }
  }

  private function nuevoLote(int $producto, int $piezas, ?int $encargo = null): void {
    $this->numeroLote++;
    $codigo = sprintf('L-%s-%03d', substr($this->hoy, 0, 4), $this->numeroLote);
    $lote = $this->guardar('x_lotes_de_produccion', ['codigo' => $codigo, 'producto_id' => $producto, 'piezas' => $piezas, 'fase' => 'torneado',
      'encargo_id' => $encargo, 'fecha_inicio' => $this->hoy]);
    $this->enTaller[$producto] = ($this->enTaller[$producto] ?? 0) + $piezas;
    $this->cuenta['lotes']++;
    $this->programar(2, 'faseLote', [$lote['id'], 'secado']);
  }

  public function faseLote(int $id, string $fase): void {
    $lote = obtener($this->pdo, $this->esquema, 'x_lotes_de_produccion', $id);
    $mediterrania = $this->productos[$lote['producto_id']]['x_coleccion'] === 'mediterrània';
    // Un lote de cada cincuenta se agrieta en el bizcocho y se descarta entero
    if ($fase === 'esmaltado' && mt_rand(1, 50) === 1 && !$lote['encargo_id']) {
      $this->cambiarEstado('x_lotes_de_produccion', $id, 'fase', 'descartado', ['mermas' => $lote['piezas'], 'piezas_buenas' => 0]);
      $this->enTaller[$lote['producto_id']] -= $lote['piezas'];
      return;
    }
    $mas = [];
    if ($fase === 'cocción') {
      $grande = $lote['piezas'] > 60 || mt_rand(0, 1);
      $mas = ['horno' => $grande ? 'horno grande' : 'horno pequeño', 'temperatura' => $mediterrania ? mt_rand(74, 78) * 10 : ($grande ? 1260 : 1240)];
    }
    if ($fase === 'en almacén') {
      // Mermas normales del 3 al 9 % (el reflejo metálico pierde más). En marzo de 2026 el termopar del horno grande falló.
      $porcentaje = $mediterrania ? mt_rand(10, 18) : mt_rand(3, 9);
      if ($lote['horno'] === 'horno grande' && $this->hoy >= '2026-03-09' && $this->hoy <= '2026-03-20') $porcentaje = mt_rand(16, 24);
      $mermas = (int)round($lote['piezas'] * $porcentaje / 100);
      $mas = ['mermas' => $mermas, 'piezas_buenas' => $lote['piezas'] - $mermas, 'fecha_fin' => $this->hoy];
    }
    $this->cambiarEstado('x_lotes_de_produccion', $id, 'fase', $fase, $mas);
    $siguiente = ['secado' => ['bizcocho', 2], 'bizcocho' => ['esmaltado', 1], 'esmaltado' => ['cocción', 2], 'cocción' => ['en almacén', $mediterrania ? 3 : 2]][$fase] ?? null;
    if ($siguiente) $this->programar($siguiente[1], 'faseLote', [$id, $siguiente[0]]);
    if ($fase === 'en almacén') {
      $this->enTaller[$lote['producto_id']] -= $lote['piezas'];
      if ($lote['encargo_id']) $this->programar(1, 'faseEncargo', [$lote['encargo_id'], 'listo']);
    }
  }

  // ---------- Compras de complementos ----------

  private function reponerComplementos(): void {
    foreach ($this->productos as $id => $p) {
      if ($p['x_coleccion'] !== 'complementos' || ($p['pedido_a_proveedor'] ?? false)) continue;
      if ($this->stock($id) >= ($p['categoria'] === 'Embalaje' ? 25 : 8)) continue;
      $cantidad = $p['categoria'] === 'Embalaje' ? 200 : mt_rand(20, 40);
      $compra = $this->guardar('compras', ['proveedor_id' => $this->proveedorDe[$p['categoria']], 'fecha' => $this->hoy, 'estado' => 'pedida',
        'lineas' => [['producto_id' => $id, 'cantidad' => $cantidad, 'coste' => $p['x_coste']]]]);
      $this->productos[$id]['pedido_a_proveedor'] = true;
      $this->cuenta['compras']++;
      $this->programar(mt_rand(5, 9), 'recibirCompra', [$compra['id'], $id]);
    }
  }

  public function recibirCompra(int $id, int $producto): void {
    $compra = obtener($this->pdo, $this->esquema, 'compras', $id);
    $cuerpo = $this->cuerpo('compras', $compra, ['estado' => 'recibida']);
    $cuerpo['lineas'] = array_map(fn($l) => ['producto_id' => $l['producto_id'], 'cantidad' => $l['cantidad'], 'coste' => $l['coste']], $compra['lineas']);
    guardarRegistro($this->pdo, $this->config, $this->esquema, 'compras', $cuerpo, $id);
    $this->productos[$producto]['pedido_a_proveedor'] = false;
  }

  // ---------- Encargos a medida ----------

  private const PERSONALIZACIONES = [
    'Logotipo del restaurante en el ala, en óxido de hierro.', 'Esmalte exclusivo: el azul de la casa, con muestra aprobada por el cliente.',
    'Borde sin esmaltar, acabado mate, con el nombre del local grabado en el pie.', 'Iniciales del hotel en el centro, bajo cubierta.',
    'Diámetro especial de 29 cm para el emplatado del menú degustación.',
  ];

  private function nuevoEncargo(): void {
    $candidatos = array_values(array_filter($this->clientes, fn($c) => in_array($c['x_canal'], ['restaurante', 'hotel'], true) && $c['alta'] <= $this->hoy));
    if (!$candidatos) return;
    $c = $candidatos[array_rand($candidatos)];
    $piezas = array_keys(array_filter($this->productos, fn($p) => $p['x_coleccion'] === $c['favorita'] && in_array($p['categoria'], ['Plato', 'Cuenco', 'Taza'], true)));
    $producto = $piezas[array_rand($piezas)];
    $cantidad = mt_rand(4, 20) * 6;
    $tipo = $this->productos[$producto]['categoria'] === 'Taza' ? 'Tazas' : ($this->productos[$producto]['categoria'] === 'Cuenco' ? 'Cuencos' : 'Platos');
    $encargo = $this->guardar('x_encargos', [
      'titulo' => "$tipo con logo · {$c['nombre']}", 'cliente_id' => $c['id'], 'producto_id' => $producto, 'cantidad' => $cantidad,
      'precio_unitario' => round($this->productos[$producto]['precio'] * 1.3, 1), 'personalizacion' => self::PERSONALIZACIONES[array_rand(self::PERSONALIZACIONES)],
      'fase' => 'presupuesto', 'fecha_compromiso' => date('Y-m-d', strtotime("{$this->hoy} +" . mt_rand(30, 45) . ' days')), 'urgente' => mt_rand(1, 100) <= 15,
    ]);
    $this->cuenta['encargos']++;
    if (mt_rand(1, 100) <= 75) $this->programar(mt_rand(3, 10), 'faseEncargo', [$encargo['id'], 'aprobado']);
    else $this->programar(mt_rand(6, 15), 'faseEncargo', [$encargo['id'], 'cancelado']);
  }

  public function faseEncargo(int $id, string $fase): void {
    $encargo = obtener($this->pdo, $this->esquema, 'x_encargos', $id);
    $mas = $fase === 'entregado' ? ['fecha_entrega' => $this->hoy] : [];
    // Un punto de guardado: si el paso falla, se deshace solo él (el resto de la carga sigue en su transacción)
    $this->pdo->exec('SAVEPOINT encargo');
    try {
      $guardado = $this->cambiarEstado('x_encargos', $id, 'fase', $fase, $mas);
      $this->pdo->exec('RELEASE encargo');
    } catch (ErrorApi $e) {
      $this->pdo->exec('ROLLBACK TO encargo');
      $this->pdo->exec('RELEASE encargo');
      // Al entregar, el pedido necesita stock: si otro pedido se ha llevado las piezas, se espera a otro lote
      if ($fase === 'entregado' && $e->getCode() === 422) {
        $this->nuevoLote((int)$encargo['producto_id'], (int)ceil($encargo['cantidad'] * .5), $id);
        return;
      }
      throw $e;
    }
    match ($fase) {
      'aprobado' => $this->programar(mt_rand(1, 3), 'faseEncargo', [$id, 'en producción']),
      'en producción' => $this->nuevoLote((int)$encargo['producto_id'], (int)ceil($encargo['cantidad'] * 1.12), $id),
      'listo' => $this->programar(mt_rand(1, 4), 'faseEncargo', [$id, 'entregado']),
      'entregado' => $this->pedidoDeEncargo($guardado),
      default => null,
    };
  }

  // El proceso ha creado el pedido al entregar: se marca como venta de encargo y sigue su camino hasta la factura
  private function pedidoDeEncargo(array $encargo): void {
    if (empty($encargo['pedido_id'])) return;
    $pedido = obtener($this->pdo, $this->esquema, 'pedidos', (int)$encargo['pedido_id']);
    guardarRegistro($this->pdo, $this->config, $this->esquema, 'pedidos', $this->cuerpo('pedidos', $pedido, ['x_canal_venta' => 'encargo', 'x_entrega_prevista' => $this->hoy]), $pedido['id']);
    $this->pdo->prepare('UPDATE pedidos SET creado = ? WHERE id = ?')->execute([$this->hoy . ' 11:00:00', $pedido['id']]);
    $this->cuenta['pedidos']++;
    $this->programar(0, 'enviarPedido', [$pedido['id']]);
  }

  // ---------- Incidencias ----------

  private function incidenciasDelDia(): void {
    $incidencias = [
      '2025-09-04' => ['Las hojas de clientes tenían tres CIF con el dígito de control mal', 'datos', 'media', 'resuelta', 'Administración',
        'Al importar clientes.csv, el ERP marcó tres CIF como no válidos.', 'Se pidieron los CIF correctos a los clientes y se corrigieron en la hoja antes de importarla otra vez.'],
      '2025-11-18' => ['Un encargo pasó de presupuesto a cocción sin estar aprobado', 'datos', 'alta', 'resuelta', 'Taller',
        'En la hoja de encargos se podía escribir cualquier fase. Se tornearon 60 platos de un presupuesto que el cliente no había aceptado.',
        'El proceso «Encargo a medida» del ERP ya no deja saltarse pasos y pide producto, unidades, precio y fecha antes de aprobar.'],
      '2026-03-17' => ['Mermas del 20 % en el horno grande', 'otro', 'alta', 'resuelta', 'Taller',
        'Los lotes cocidos entre el 9 y el 20 de marzo en el horno grande salieron con muchas piezas deformadas. Se vio en el panel «Taller» y en el procedimiento mermas_por_horno de SBD.',
        'El termopar del horno grande medía 30 °C de menos. Se cambió el 20 de marzo; las mermas volvieron al 5 %.'],
      '2026-06-02' => ['La reposición del ERP pedía tornear piezas que ya estaban en el horno', 'datos', 'media', 'resuelta', 'Administración',
        'El procedimiento reposicion de SBD solo miraba el stock y no tenía en cuenta los lotes en marcha ni el plazo de fabricación.',
        'Se adaptó el procedimiento: ahora suma el plazo de fabricación de cada pieza y resta lo que ya hay en el taller (ver Integraciones → versiones).'],
      '2026-10-27' => ['Caja de regalo agotada en plena campaña', 'datos', 'baja', 'en curso', 'Tienda online',
        'Tres pedidos de la tienda online salieron sin caja de regalo.', 'Se ha subido el mínimo de cajas a 25 y se piden de 200 en 200.'],
    ];
    if (!isset($incidencias[$this->hoy])) return;
    [$titulo, $tipo, $gravedad, $estado, $responsable, $descripcion, $solucion] = $incidencias[$this->hoy];
    $this->guardar('incidencias', compact('titulo', 'tipo', 'gravedad', 'estado', 'responsable', 'descripcion', 'solucion') + ['fecha' => $this->hoy]);
    $this->cuenta['incidencias']++;
  }

  public function resumen(): array {
    $c = $this->cuenta;
    return [
      "Actividad desde " . INICIO . ": {$c['pedidos']} pedidos ({$c['cancelados']} cancelados), {$c['facturas']} facturas y {$c['rectificativas']} rectificativas",
      "Taller: {$c['lotes']} lotes de producción y {$c['encargos']} encargos a medida; {$c['compras']} compras a proveedores; {$c['incidencias']} incidencias",
    ];
  }
}
