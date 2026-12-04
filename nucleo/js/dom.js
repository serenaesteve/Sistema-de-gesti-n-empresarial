// Utilidades de interfaz compartidas por todos los módulos.

// Crea un elemento. Los textos se insertan siempre como texto (nunca como HTML),
// así un nombre como "<script>" que venga de la base de datos no se ejecuta.
export function h(etiqueta, atributos = {}, ...hijos) {
  const elemento = document.createElement(etiqueta);

  for (const [clave, valor] of Object.entries(atributos ?? {})) {
    if (valor == null || valor === false) continue;
    if (clave.startsWith("on") && typeof valor === "function") {
      elemento.addEventListener(clave.slice(2), valor);
    } else if (clave === "class") {
      elemento.className = valor;
    } else if (clave === "style") {
      for (const [propiedad, v] of Object.entries(valor)) elemento.style.setProperty(propiedad, v);
    } else {
      elemento.setAttribute(clave, valor === true ? "" : valor);
    }
  }

  elemento.append(...hijos.flat(Infinity)
    .filter((hijo) => hijo != null && hijo !== false)
    .map((hijo) => (hijo instanceof Node ? hijo : document.createTextNode(String(hijo)))));

  return elemento;
}

// Iconos SVG (contenido fijo, no proviene de datos)
const ICONOS = {
  editar: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
  borrar: '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/>',
  descargar: '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/>',
  recargar: '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
  luna: '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
  sol: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
  factura: '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6"/><path d="M9 13h6M9 17h4"/>',
  ver: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
  tabla: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/>',
  salir: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
  anterior: '<path d="m15 18-6-6 6-6"/>',
  siguiente: '<path d="m9 18 6-6-6-6"/>',
  volver: '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
  // Menú
  panel: '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
  clientes: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>',
  productos: '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
  pedidos: '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6M9 16h4"/>',
  facturas: '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6"/><path d="M9 13h6M9 17h4"/>',
  usuarios: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
  registro: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  sistema: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
  // Estados y acciones
  ok: '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
  alerta: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
  fallo: '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>',
  candado: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
  buscar: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
  crear: '<path d="M12 5v14M5 12h14"/>',
  entrar: '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/>',
  instalar: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9 7 7M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
  euro: '<path d="M18 7a6 6 0 1 0 0 10"/><path d="M4 10h9M4 14h9"/>',
  proveedores: '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.7a1 1 0 0 0-.2-.6l-3.5-4.3A1 1 0 0 0 17.5 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
  compras: '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2 2h3l2.7 12.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>',
  rectificar: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
  llave: '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/>',
  subir: '<path d="M12 21V9"/><path d="m7 14 5-5 5 5"/><path d="M5 3h14"/>',
  copia: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/>',
  quitar: '<path d="M18 6 6 18M6 6l12 12"/>',
  modulos: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><path d="M17.5 14v7M14 17.5h7"/>',
  ajustes: '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
  brujula: '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5z"/>',
  // RA3: organización y consulta de la información
  informes: '<path d="M3 3v18h18"/><path d="M7 15v2M11 11v6M15 7v10M19 12v5"/>',
  analisis: '<path d="M21 12A9 9 0 1 1 12 3"/><path d="M21 12h-9V3a9 9 0 0 1 9 9z"/>',
  consultas: '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3"/><circle cx="18" cy="18" r="3"/><path d="m22 22-1.8-1.8"/>',
  rendimiento: '<path d="M12 14l4-4"/><path d="M3.3 19a10 10 0 1 1 17.4 0"/>',
  intercambio: '<path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/>',
  formularios: '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h4"/>',
  tareas: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2"/><path d="M5 3 2 6M22 6l-3-3"/>',
  enlace: '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
  imprimir: '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
  ejecutar: '<path d="M6 4l14 8-14 8z"/>',
  guardar: '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/>',
  // v6.0 (RA4): adaptación a la empresa
  paneles: '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/><path d="M13 17l2-3 2 2 2-4"/>',
  diseno: '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6"/><path d="M9 18v-3M12 18v-5M15 18v-2"/>',
  vistas: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><path d="M8 12h8M12 8v8"/>',
  integraciones: '<rect x="2" y="3" width="8" height="7" rx="1.5"/><rect x="14" y="14" width="8" height="7" rx="1.5"/><path d="M6 10v3a3 3 0 0 0 3 3h5"/><path d="M18 14v-3a3 3 0 0 0-3-3h-5"/>',
  personalizar: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/><path d="m15 5 3 3"/>',
  encargo: '<path d="M9 3h6l1 3H8z"/><path d="M5 6h14v14a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1z"/><path d="m9 13 2 2 4-4"/>',
  horno: '<path d="M12 2c2 3 4 4.5 4 8a4 4 0 0 1-8 0c0-2 1-3 1-3 0 1.5 1 2 1 2 0-3 1-5 2-7z"/><path d="M4 21h16M6 17h12"/>',
  pincel: '<path d="M18.4 2.6a2 2 0 0 1 2.9 2.9L11 15.8 8.2 13z"/><path d="M8 13c-2 0-4 1.5-4 4 0 1.5-1 2.5-2 3 3 1 7 0 8.5-2.5.6-1 .5-2-.3-2.8"/>',
  caja: '<path d="M3 7l9-4 9 4v10l-9 4-9-4z"/><path d="M3 7l9 4 9-4M12 11v10"/><path d="m7.5 5 9 4"/>',
  calendario: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
  etiqueta: '<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="8" cy="8" r="1.5"/>',
  herramienta: '<path d="M14.7 6.3a4 4 0 0 0 5 5L21 13l-8 8-3-3 1.4-1.4a4 4 0 0 0-5-5L3 8l5-5 1.3 1.3a4 4 0 0 0 5.4 2z"/>',
  camion: '<path d="M1 3h15v13H1z"/><path d="M16 8h4l3 3v5h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
  arriba: '<path d="m18 15-6-6-6 6"/>',
  abajo: '<path d="m6 9 6 6 6-6"/>',
  avanzar: '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
  sincronizar: '<path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5M3 21v-5h5"/>',
  codigo: '<path d="m16 18 6-6-6-6M8 6l-6 6 6 6"/>',
  historial: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l4 2"/>',
  ancho: '<path d="M21 12H3"/><path d="m7 8-4 4 4 4M17 8l4 4-4 4"/>',
};

export function icono(nombre) {
  if (!ICONOS[nombre]) nombre = "panel";
  const plantilla = document.createElement("template");
  plantilla.innerHTML = `<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONOS[nombre]}</svg>`;
  return plantilla.content.firstChild;
}

// ---------- Formatos ----------

const euros = new Intl.NumberFormat("es-ES", { style: "currency", currency: "EUR" });
const numeros = new Intl.NumberFormat("es-ES");
const fechas = new Intl.DateTimeFormat("es-ES", { day: "2-digit", month: "short", year: "numeric" });
const fechasHoras = new Intl.DateTimeFormat("es-ES", { dateStyle: "medium", timeStyle: "short" });
const relativo = new Intl.RelativeTimeFormat("es", { numeric: "auto" });

export const formato = {
  moneda: (v) => (v == null ? "—" : euros.format(v)),
  numero: (v) => (v == null ? "—" : numeros.format(v)),
  fecha: (v) => (v ? fechas.format(new Date(`${v}T00:00:00`)) : "—"),
  // SQLite guarda CURRENT_TIMESTAMP en UTC ("2026-10-05 10:33:13")
  instante: (v) => new Date(`${v.replace(" ", "T")}Z`),
  fechaHora: (v) => fechasHoras.format(formato.instante(v)),
  haceCuanto(v) {
    const segundos = (formato.instante(v) - Date.now()) / 1000;
    const pasos = [[60, "second"], [60, "minute"], [24, "hour"], [7, "day"], [4.35, "week"], [12, "month"], [Infinity, "year"]];
    let valor = segundos;
    for (const [tope, unidad] of pasos) {
      if (Math.abs(valor) < tope) return relativo.format(Math.round(valor), unidad);
      valor /= tope;
    }
  },
  capital: (texto) => (texto ? texto[0].toUpperCase() + texto.slice(1) : texto),
};

// Concordancia de género para los textos: «creado» / «creada», «Nuevo» / «Nueva»
export function genero(modulo, masculino, femenino) {
  return modulo.femenino ? femenino : masculino;
}

export function hoyIso() {
  return new Date().toLocaleDateString("sv-SE"); // aaaa-mm-dd en hora local
}

// ---------- Piezas de interfaz ----------

export function insignia(texto, color) {
  const t = String(texto ?? "");
  return h("span", { class: `insignia ${color ?? ""}` }, t.charAt(0).toUpperCase() + t.slice(1));
}

// Cabecera de página: antetítulo (sección), título, descripción y acciones.
export function cabeceraPagina({ antetitulo, titulo, descripcion, acciones = [] }) {
  return h("div", { class: "pagina-cabecera" },
    h("div", {},
      antetitulo && h("p", { class: "antetitulo" }, antetitulo),
      h("h1", {}, titulo),
      descripcion && h("p", { class: "descripcion" }, descripcion),
    ),
    h("div", { class: "pagina-acciones" }, acciones),
  );
}

export function estadoVacio(nombreIcono, titulo, texto, accion) {
  return h("div", { class: "vacio-estado" },
    h("span", { class: "vacio-icono", "aria-hidden": "true" }, icono(nombreIcono)),
    h("h3", {}, titulo),
    texto && h("p", {}, texto),
    accion,
  );
}

export function vistaError(error) {
  return h("section", { class: "vista" },
    h("div", { class: "tarjeta vidrio" },
      estadoVacio("fallo", "No se ha podido cargar esta página", error.message,
        h("a", { class: "boton", href: "#/sistema" }, "Revisar el sistema")),
    ),
  );
}

// Aviso flotante que desaparece solo.
export function aviso(mensaje, tipo = "ok") {
  const contenedor = document.getElementById("avisos");
  const elemento = h("div", { class: `aviso ${tipo}`, role: tipo === "error" ? "alert" : "status" },
    icono(tipo === "error" ? "alerta" : "ok"), mensaje);
  contenedor.append(elemento);
  setTimeout(() => {
    elemento.classList.add("saliendo");
    setTimeout(() => elemento.remove(), 300);
  }, tipo === "error" ? 5000 : 3000);
}

// Ventana de confirmación. Devuelve una promesa con true / false.
export function confirmar({ titulo, mensaje, boton = "Borrar", peligro = true }) {
  return new Promise((resolver) => {
    const dialogo = h("dialog", { class: "modal vidrio", "aria-labelledby": "confirmar-titulo" },
      h("h2", { id: "confirmar-titulo" }, titulo),
      h("p", {}, mensaje),
      h("form", { method: "dialog", class: "modal-pie" },
        h("button", { class: "boton", value: "no" }, "Cancelar"),
        h("button", { class: `boton ${peligro ? "boton--peligro" : "boton--principal"}`, value: "si" }, boton),
      ),
    );
    dialogo.addEventListener("close", () => {
      resolver(dialogo.returnValue === "si");
      dialogo.remove();
    });
    document.body.append(dialogo);
    dialogo.showModal();
  });
}

// Descarga un texto como archivo (exportar informes a Markdown).
export function descargar(nombre, contenido, tipo = "text/markdown") {
  const url = URL.createObjectURL(new Blob([contenido], { type: `${tipo};charset=utf-8` }));
  const enlace = h("a", { href: url, download: nombre });
  document.body.append(enlace);
  enlace.click();
  enlace.remove();
  URL.revokeObjectURL(url);
}

// Escapa el texto para meterlo en una celda de tabla Markdown.
export function celdaMd(valor) {
  return String(valor ?? "").replaceAll("|", "\\|").replaceAll("\n", " ");
}

// ---------- Formularios en ventana (v6.0) ----------

// Campo con su etiqueta, su ayuda y su hueco para el error, enlazados para los lectores de pantalla
export function campoForm({ id, etiqueta, control, ayuda, error, ancho = false, obligatorio = false }) {
  control.id ||= id;
  const clave = error ?? control.name ?? id;
  const idAyuda = ayuda && `${control.id}-ayuda`;
  const idError = `${control.id}-error`;
  control.setAttribute("aria-describedby", [idAyuda, idError].filter(Boolean).join(" "));
  if (control.name == null || control.name === "") control.dataset.campo = clave;
  return h("div", { class: `campo ${ancho ? "campo--ancho" : ""}` },
    h("label", { for: control.id }, etiqueta, obligatorio && h("span", { class: "obligatorio", "aria-hidden": "true" }, " *")),
    idAyuda && h("small", { class: "ayuda", id: idAyuda }, ayuda),
    control,
    h("span", { class: "error", id: idError, "data-error": clave }));
}

// Coloca cada error de la API junto a su campo (data-error) y pone el foco en el primero
export function mostrarErrores(contenedor, error, general) {
  const errores = error.errores ?? {};
  let primero = null;
  for (const [clave, mensaje] of Object.entries(errores)) {
    const hueco = contenedor.querySelector(`[data-error="${CSS.escape(clave)}"]`);
    const control = contenedor.querySelector(`[data-campo="${CSS.escape(clave)}"], [name="${CSS.escape(clave)}"]`);
    if (hueco) hueco.textContent = mensaje;
    else if (general) general.textContent = [general.textContent, mensaje].filter(Boolean).join(" ");
    control?.setAttribute("aria-invalid", "true");
    primero ??= control;
  }
  if (!Object.keys(errores).length && general) general.textContent = error.message;
  if (primero) primero.focus();
  else if (general) { general.tabIndex = -1; general.focus(); }
}

// Ventana con un formulario. enviar(formulario) guarda y devuelve el resultado; si lanza un error de la API, se
// marcan los campos y la ventana sigue abierta. Devuelve una promesa con el resultado (null si se cancela).
export function ventanaFormulario({ titulo, descripcion, cuerpo, boton = "Guardar", peligro = false, ancha = false, enviar }) {
  return new Promise((resolver) => {
    const id = `ventana-${Math.random().toString(36).slice(2, 8)}`;
    const general = h("p", { class: "error campo--ancho", role: "alert" });
    const aceptar = h("button", { class: `boton ${peligro ? "boton--peligro" : "boton--principal"}`, type: "submit" }, boton);
    const formulario = h("form", { class: "formulario", novalidate: true },
      descripcion && h("p", { class: "nota campo--ancho" }, descripcion),
      cuerpo, general,
      h("div", { class: "modal-pie" }, h("button", { class: "boton", type: "button", onclick: () => dialogo.close() }, "Cancelar"), aceptar));
    const dialogo = h("dialog", { class: `modal ${ancha ? "modal--ancha" : ""}`, "aria-labelledby": id }, h("h2", { id }, titulo), formulario);
    let resultado = null;
    formulario.addEventListener("submit", async (evento) => {
      evento.preventDefault();
      general.textContent = "";
      formulario.querySelectorAll("[data-error]").forEach((x) => (x.textContent = ""));
      formulario.querySelectorAll("[aria-invalid]").forEach((x) => x.removeAttribute("aria-invalid"));
      aceptar.disabled = true;
      try {
        resultado = (await enviar(formulario)) ?? true;
        dialogo.close();
      } catch (error) {
        mostrarErrores(formulario, error, general);
      } finally {
        aceptar.disabled = false;
      }
    });
    dialogo.addEventListener("close", () => { dialogo.remove(); resolver(resultado); });
    document.body.append(dialogo);
    dialogo.showModal();
  });
}

// Avisa a la aplicación de que el esquema ha cambiado (tabla o campo nuevo): se recargan menú, esquema y permisos
export function esquemaCambiado() {
  document.dispatchEvent(new CustomEvent("erp:esquema-cambiado"));
}
