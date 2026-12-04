// Informes a medida (RA4 de 0491, criterio e): la empresa diseña sus informes sin programar.
//
// Lista de informes de la empresa y editor en tres pasos (datos, contenido y aspecto) con vista previa de la hoja.
// Cada informe se abre en informe.html para imprimirlo o guardarlo en PDF, o se exporta a Excel o CSV.

import { api, urlApi } from "../nucleo/js/api.js";
import { h, icono, formato, cabeceraPagina, estadoVacio, aviso, confirmar, campoForm, mostrarErrores } from "../nucleo/js/dom.js";

const OPERADORES = {
  igual: "es igual a", distinto: "es distinto de", mayor: "es mayor que", menor: "es menor que",
  mayor_igual: "es mayor o igual que", menor_igual: "es menor o igual que", contiene: "contiene", empieza: "empieza por",
  vacio: "está vacío", no_vacio: "no está vacío",
};
const NUMERICOS = ["moneda", "entero", "decimal"];

export async function vista({ id, consulta }) {
  const datos = await api("disenos");
  if (id || consulta?.has("nuevo")) return editor(datos, datos.disenos.find((d) => d.id === id) ?? null);

  const raiz = h("section", { class: "vista" },
    cabeceraPagina({ antetitulo: "Análisis", titulo: "Informes a medida",
      descripcion: "Los informes de tu empresa, con tus columnas, tus filtros, tu logotipo y tus colores. Se imprimen o se guardan en PDF y Excel.",
      acciones: [datos.editar && h("a", { class: "boton boton--principal", href: "#/disenos?nuevo" }, icono("crear"), "Nuevo informe")] }),
    h("div", { class: "tarjeta vidrio" }, datos.disenos.length
      ? h("ul", { class: "lista lista-disenos" }, datos.disenos.map((d) => {
          const def = d.definicion;
          const origen = def.origen.tipo === "recurso" ? datos.tablas.find((t) => t.id === def.origen.id)?.titulo
            : def.origen.tipo === "consulta" ? `Consulta «${datos.consultas.find((c) => c.id === Number(def.origen.id))?.nombre ?? "?"}»`
            : `Vista «${datos.vistas.find((v) => v.id === def.origen.id)?.nombre ?? "?"}»`;
          const pregunta = d.preguntas.periodo || d.preguntas.filtros.length;
          return h("li", {},
            h("div", { class: "principal" }, h("strong", {}, d.nombre),
              h("small", {}, [origen, `${def.columnas.length} columnas`, def.agrupar && "con subtotales", def.grafico && "con gráfico", pregunta && "pregunta datos al abrirse"].filter(Boolean).join(" · "))),
            h("a", { class: "boton boton--pequeno", href: `informe.html?id=${d.id}`, target: "_blank", rel: "noopener" }, icono("imprimir"), "Abrir"),
            !pregunta && h("a", { class: "boton boton--pequeno", download: "", href: urlApi("disenos", { id: d.id, datos: 1, formato: "xlsx" }) }, icono("descargar"), "Excel"),
            datos.editar && h("a", { class: "boton-icono", href: `#/disenos/${d.id}`, "aria-label": `Cambiar el informe ${d.nombre}`, title: "Cambiar" }, icono("editar")),
            datos.editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Borrar el informe ${d.nombre}`, title: "Borrar", onclick: async () => {
              if (!(await confirmar({ titulo: `Borrar «${d.nombre}»`, mensaje: "Se borra el diseño del informe. Los datos no cambian." }))) return;
              await api("disenos", { metodo: "DELETE", id: d.id });
              aviso("Informe borrado");
              raiz.replaceWith(await vista({}));
            } }, icono("borrar")));
        }))
      : estadoVacio("diseno", "Todavía no hay informes a medida", "Diseña el primero: por ejemplo, las ventas de cada cliente con subtotales, o los encargos de la semana para el taller.",
          datos.editar && h("a", { class: "boton boton--principal", href: "#/disenos?nuevo" }, icono("crear"), "Nuevo informe"))));
  return raiz;
}

// ---------- Editor ----------

async function editor(datos, existente) {
  const d = structuredClone(existente ? { nombre: existente.nombre, ...existente.definicion } : {
    nombre: "", titulo: "", origen: { tipo: "recurso", id: datos.tablas[0]?.id }, columnas: [], filtros: [], periodo: "", agrupar: "", orden: "", dir: "asc",
    grafico: null, aspecto: { logo: true, color: null, orientacion: "vertical", numerar: true, cabecera: "", pie: "", firma: false },
  });
  let disponibles = [];
  const formulario = h("form", { class: "formulario editor-informe", novalidate: true });
  const previa = h("div", { class: "previa-informe", "aria-live": "polite" });
  const general = h("p", { class: "error campo--ancho", role: "alert" });

  async function cargarColumnas() {
    try {
      disponibles = await api("disenos", { parametros: { columnas: JSON.stringify(d.origen) } });
    } catch (error) {
      disponibles = [];
      aviso(error.message, "error");
    }
    const claves = disponibles.map((c) => c.clave);
    d.columnas = d.columnas.filter((c) => claves.includes(c.clave));
    if (!d.columnas.length) d.columnas = disponibles.slice(0, 5).map((c) => ({ clave: c.clave, etiqueta: "", total: false }));
    pintar();
  }

  function pintar() {
    const opciones = (lista, valor, vacio) => [vacio != null && h("option", { value: "" }, vacio), ...lista.map((c) => h("option", { value: c.clave, selected: c.clave === valor }, c.etiqueta))];
    const tipoOrigen = h("select", { "aria-label": "Tipo de origen", onchange: (e) => { d.origen = { tipo: e.target.value, id: primero(e.target.value) }; d.columnas = []; d.filtros = []; cargarColumnas(); } },
      Object.entries(datos.origenes).map(([v, t]) => h("option", { value: v, selected: v === d.origen.tipo }, t)));
    const listaOrigen = { recurso: datos.tablas.map((t) => [t.id, t.titulo]), consulta: datos.consultas.map((c) => [c.id, c.nombre]), vista: datos.vistas.map((v) => [v.id, v.nombre]) }[d.origen.tipo];
    const origen = h("select", { "aria-label": "Origen de los datos", "data-campo": "origen", onchange: (e) => { d.origen.id = e.target.value; d.columnas = []; cargarColumnas(); } },
      listaOrigen.map(([v, t]) => h("option", { value: v, selected: String(v) === String(d.origen.id) }, t)));

    // Columnas: casilla para incluirla, nombre en el informe, total y orden con flechas
    const filasColumnas = disponibles.map((c) => {
      const elegida = d.columnas.find((x) => x.clave === c.clave);
      const i = d.columnas.indexOf(elegida);
      return h("tr", { class: elegida ? "" : "apagada" },
        h("td", {}, h("input", { type: "checkbox", "aria-label": `Incluir ${c.etiqueta}`, checked: !!elegida, onchange: (e) => {
          if (e.target.checked) d.columnas.push({ clave: c.clave, etiqueta: "", total: false }); else d.columnas.splice(i, 1);
          pintar();
        } })),
        h("th", { scope: "row" }, c.etiqueta),
        h("td", {}, elegida && h("input", { "aria-label": `Nombre en el informe de ${c.etiqueta}`, value: elegida.etiqueta ?? "", placeholder: c.etiqueta, maxlength: "40", oninput: (e) => { elegida.etiqueta = e.target.value; } })),
        h("td", { class: "centro" }, elegida && NUMERICOS.includes(c.tipo) && h("input", { type: "checkbox", "aria-label": `Sumar ${c.etiqueta}`, checked: !!elegida.total, onchange: (e) => { elegida.total = e.target.checked; } })),
        h("td", { class: "mover" }, elegida && [
          h("button", { class: "boton-icono", type: "button", "aria-label": `Mover ${c.etiqueta} a la izquierda`, disabled: i === 0, onclick: () => { [d.columnas[i - 1], d.columnas[i]] = [d.columnas[i], d.columnas[i - 1]]; pintar(); } }, icono("arriba")),
          h("button", { class: "boton-icono", type: "button", "aria-label": `Mover ${c.etiqueta} a la derecha`, disabled: i === d.columnas.length - 1, onclick: () => { [d.columnas[i + 1], d.columnas[i]] = [d.columnas[i], d.columnas[i + 1]]; pintar(); } }, icono("abajo")),
          h("span", { class: "nota" }, ` ${i + 1}.ª`)]));
    });

    const filtros = d.origen.tipo === "recurso" && h("fieldset", { class: "campo campo--ancho" }, h("legend", {}, "Filtros ", h("small", {}, "(se cumplen todos)")),
      d.filtros.map((f, i) => h("div", { class: "consulta-filtro filtro-informe" },
        h("select", { "aria-label": "Campo", onchange: (e) => { f.campo = e.target.value; } }, opciones(disponibles, f.campo)),
        h("select", { "aria-label": "Condición", onchange: (e) => { f.operador = e.target.value; pintar(); } }, Object.entries(OPERADORES).map(([v, t]) => h("option", { value: v, selected: v === f.operador }, t))),
        !["vacio", "no_vacio"].includes(f.operador) && (f.preguntar
          ? h("input", { "aria-label": "Pregunta", value: f.pregunta ?? "", placeholder: "Qué se pregunta al abrirlo", oninput: (e) => { f.pregunta = e.target.value; } })
          : h("input", { "aria-label": "Valor", value: f.valor ?? "", placeholder: "Valor", oninput: (e) => { f.valor = e.target.value; } })),
        !["vacio", "no_vacio"].includes(f.operador) && h("label", { class: "check" }, h("input", { type: "checkbox", checked: !!f.preguntar, onchange: (e) => { f.preguntar = e.target.checked; pintar(); } }), h("span", {}, "Preguntar al abrir")),
        h("button", { class: "boton-icono", type: "button", "aria-label": "Quitar filtro", onclick: () => { d.filtros.splice(i, 1); pintar(); } }, icono("quitar")),
        h("span", { class: "error", "data-error": `filtros.${i}` }))),
      d.filtros.length < 8 && h("button", { class: "boton boton--pequeno", type: "button", onclick: () => { d.filtros.push({ campo: disponibles[1]?.clave, operador: "igual", valor: "" }); pintar(); } }, icono("crear"), "Añadir filtro"));

    const control = (etiqueta, el, ayuda, ancho = false) => campoForm({ etiqueta, control: el, ayuda, ancho });
    const fechas = disponibles.filter((c) => c.tipo === "fecha");
    const numericas = disponibles.filter((c) => NUMERICOS.includes(c.tipo));
    const a = d.aspecto;

    formulario.replaceChildren(
      h("fieldset", { class: "paso-informe campo--ancho" }, h("legend", {}, "1. Los datos"),
        h("div", { class: "formulario" },
          control("Nombre del informe", h("input", { name: "nombre", value: d.nombre, maxlength: "80", oninput: (e) => { d.nombre = e.target.value; } })),
          h("div", { class: "campo" }, h("span", { class: "etiqueta-campo" }, "Los datos salen de"), h("div", { class: "consulta-agregacion" }, tipoOrigen, origen), h("span", { class: "error", "data-error": "origen" })),
          d.origen.tipo === "recurso" && fechas.length > 0 && control("Periodo por", h("select", { onchange: (e) => { d.periodo = e.target.value; } }, opciones(fechas, d.periodo, "Sin periodo (todo)")), "Al abrir el informe se pregunta desde y hasta."),
          filtros)),
      h("fieldset", { class: "paso-informe campo--ancho" }, h("legend", {}, "2. El contenido"),
        h("div", { class: "tabla-contenedor" }, h("table", { class: "tabla-resultado tabla-diseno" },
          h("caption", { class: "oculto" }, "Columnas del informe"),
          h("thead", {}, h("tr", {}, ["Incluir", "Columna", "Nombre en el informe", "Sumar", "Orden"].map((t) => h("th", { scope: "col" }, t)))),
          h("tbody", {}, filasColumnas))),
        h("span", { class: "error", "data-error": "columnas" }),
        h("div", { class: "formulario" },
          control("Agrupar por", h("select", { onchange: (e) => { d.agrupar = e.target.value; if (!d.agrupar) d.grafico = null; pintar(); } }, opciones(disponibles, d.agrupar, "Sin grupos")), "Cada grupo con su subtotal: por cliente, por mes, por fase…"),
          d.agrupar && h("div", { class: "campo" }, h("label", { class: "check" }, h("input", { type: "checkbox", checked: !!d.solo_totales, onchange: (e) => { d.solo_totales = e.target.checked; } }), h("span", {}, "Solo los subtotales (un resumen)"))),
          control("Ordenar por", h("select", { onchange: (e) => { d.orden = e.target.value; } }, opciones(disponibles, d.orden, "Como vengan"))),
          control("Sentido", h("select", { onchange: (e) => { d.dir = e.target.value; } }, h("option", { value: "asc", selected: d.dir !== "desc" }, "De menor a mayor (A → Z)"), h("option", { value: "desc", selected: d.dir === "desc" }, "De mayor a menor (Z → A)"))),
          d.agrupar && control("Gráfico", h("select", { "data-campo": "grafico", onchange: (e) => { d.grafico = e.target.value ? { tipo: e.target.value.split(":")[0], valor: e.target.value.split(":")[1] } : null; } },
            h("option", { value: "" }, "Sin gráfico"),
            numericas.flatMap((c) => [["barras", "Barras"], ["columnas", "Columnas"]].map(([t, n]) => h("option", { value: `${t}:${c.clave}`, selected: d.grafico?.tipo === t && d.grafico?.valor === c.clave }, `${n} con ${c.etiqueta.toLowerCase()} de cada grupo`)))),
            null),
          d.agrupar && h("span", { class: "error", "data-error": "grafico" }))),
      h("fieldset", { class: "paso-informe campo--ancho" }, h("legend", {}, "3. El aspecto"),
        h("div", { class: "formulario" },
          control("Título en la hoja", h("input", { value: d.titulo ?? "", maxlength: "80", placeholder: d.nombre || "Igual que el nombre", oninput: (e) => { d.titulo = e.target.value; } })),
          control("Subtítulo", h("input", { value: d.subtitulo ?? "", maxlength: "160", oninput: (e) => { d.subtitulo = e.target.value; } })),
          control("Texto de cabecera", h("textarea", { rows: "2", maxlength: "300", oninput: (e) => { a.cabecera = e.target.value; } }, a.cabecera ?? ""), "Opcional: para quién es, qué explica…", true),
          control("Pie de página", h("input", { value: a.pie ?? "", maxlength: "200", oninput: (e) => { a.pie = e.target.value; } }), "Opcional. La fecha y el número de página se ponen solos.", true),
          control("Color", h("input", { type: "color", value: a.color ?? datos.marca?.color ?? "#a3154a", oninput: (e) => { a.color = e.target.value; } }), "Por defecto, el de la empresa (Ajustes)."),
          control("Orientación", h("select", { onchange: (e) => { a.orientacion = e.target.value; } }, h("option", { value: "vertical", selected: a.orientacion !== "horizontal" }, "Vertical"), h("option", { value: "horizontal", selected: a.orientacion === "horizontal" }, "Horizontal (muchas columnas)"))),
          h("div", { class: "campo campo--ancho rejilla-casillas" },
            h("label", { class: "check" }, h("input", { type: "checkbox", checked: !!a.logo, onchange: (e) => { a.logo = e.target.checked; } }), h("span", {}, datos.marca?.logo ? "Con el logotipo de la empresa" : "Con el logotipo (súbelo en Ajustes)")),
            h("label", { class: "check" }, h("input", { type: "checkbox", checked: !!a.numerar, onchange: (e) => { a.numerar = e.target.checked; } }), h("span", {}, "Numerar las líneas")),
            h("label", { class: "check" }, h("input", { type: "checkbox", checked: !!a.firma, onchange: (e) => { a.firma = e.target.checked; } }), h("span", {}, "Hueco para la firma"))))),
      general,
      h("div", { class: "acciones-formulario campo--ancho" },
        h("a", { class: "boton", href: "#/disenos" }, "Volver"),
        h("button", { class: "boton", type: "button", onclick: previsualizar }, icono("ver"), "Vista previa"),
        h("button", { class: "boton boton--principal", type: "submit" }, icono("guardar"), existente ? "Guardar cambios" : "Guardar informe")));
  }

  const primero = (tipo) => ({ recurso: datos.tablas[0]?.id, consulta: datos.consultas[0]?.id, vista: datos.vistas[0]?.id })[tipo] ?? "";
  const cuerpo = () => ({ ...d, columnas: d.columnas.map((c) => ({ ...c, etiqueta: c.etiqueta || "" })) });

  function limpiar() {
    general.textContent = "";
    formulario.querySelectorAll("[data-error]").forEach((x) => (x.textContent = ""));
    formulario.querySelectorAll("[aria-invalid]").forEach((x) => x.removeAttribute("aria-invalid"));
  }

  async function previsualizar() {
    limpiar();
    previa.setAttribute("aria-busy", "true");
    try {
      const r = await api("disenos", { metodo: "POST", parametros: { accion: "previsualizar" }, cuerpo: cuerpo() });
      previa.replaceChildren(h("div", { class: "tarjeta vidrio" }, h("h2", {}, "Vista previa", h("small", {}, `${formato.numero(r.filas_total)} filas · ${formato.numero(r.ms)} ms`)),
        r.filtros_preguntados.filtros.length || r.filtros_preguntados.periodo ? h("p", { class: "nota" }, "Este informe pregunta datos al abrirse; la vista previa los deja sin poner.") : null,
        hojaInforme(r)));
      previa.scrollIntoView({ block: "start", behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
    } catch (error) {
      if (error.estado === 422 && Object.keys(error.errores ?? {}).every((k) => k.startsWith("f") || k === "desde" || k === "hasta")) {
        previa.replaceChildren(h("p", { class: "nota" }, "La vista previa necesita los datos que el informe pregunta al abrirse. Guárdalo y ábrelo para verlo entero."));
      } else {
        mostrarErrores(formulario, error, general);
      }
    } finally {
      previa.removeAttribute("aria-busy");
    }
  }

  formulario.addEventListener("submit", async (e) => {
    e.preventDefault();
    limpiar();
    try {
      const guardado = await api("disenos", { metodo: existente ? "PUT" : "POST", id: existente?.id, cuerpo: cuerpo() });
      aviso(existente ? "Informe guardado" : "Informe creado");
      location.hash = `#/disenos`;
      if (!existente) window.open(`informe.html?id=${guardado.id}`, "_blank", "noopener");
    } catch (error) {
      mostrarErrores(formulario, error, general);
    }
  });

  await cargarColumnas();
  return h("section", { class: "vista" },
    cabeceraPagina({ antetitulo: "Informes a medida", titulo: existente ? `Cambiar «${existente.nombre}»` : "Nuevo informe" }),
    h("div", { class: "tarjeta vidrio" }, formulario),
    previa);
}

// La hoja del informe (también la usa informe.html): cabecera de la empresa, tabla con grupos y totales, gráfico y pie
export function hojaInforme(r) {
  const columnas = r.columnas;
  const numerica = (c) => NUMERICOS.includes(c.tipo);
  const celda = (c, v) => h("td", { class: numerica(c) ? "numero" : "" }, valor(c.tipo, v));
  let n = 0;
  const cuerpos = r.grupos.map((g) => h("tbody", {},
    r.agrupar && h("tr", { class: "grupo" }, h("th", { colspan: columnas.length + (r.aspecto.numerar ? 1 : 0), scope: "colgroup" }, `${r.agrupar.etiqueta}: ${formato.capital(valor("texto", g.valor))}`, h("small", {}, ` · ${g.cuenta} ${g.cuenta === 1 ? "fila" : "filas"}`))),
    g.filas.map((f) => h("tr", {}, r.aspecto.numerar && h("td", { class: "numero linea" }, ++n), columnas.map((c) => celda(c, f[c.clave])))),
    r.agrupar && Object.keys(g.subtotales).length > 0 && h("tr", { class: "subtotal" }, r.aspecto.numerar && h("td"),
      columnas.map((c, i) => i === 0 && !(c.clave in g.subtotales) ? h("th", { scope: "row" }, r.solo_totales ? valor("texto", g.valor) : "Subtotal") : c.clave in g.subtotales ? celda(c, g.subtotales[c.clave]) : h("td")))));
  const totales = Object.keys(r.totales).length > 0 && h("tfoot", {}, h("tr", {}, r.aspecto.numerar && h("td"),
    columnas.map((c, i) => i === 0 && !(c.clave in r.totales) ? h("th", { scope: "row" }, "Total") : c.clave in r.totales ? celda(c, r.totales[c.clave]) : h("td"))));
  return h("article", { class: `hoja-informe ${r.aspecto.orientacion}`, style: { "--color-informe": r.marca.color ?? "#A3154A" } },
    h("header", { class: "hoja-cabecera" },
      r.marca.logo ? h("img", { class: "hoja-logo", src: r.marca.logo, alt: r.empresa.nombre }) : h("p", { class: "hoja-empresa" }, r.empresa.nombre),
      h("div", {}, h("h1", {}, r.titulo), r.subtitulo && h("p", { class: "subtitulo" }, r.subtitulo),
        h("p", { class: "nota" }, [r.empresa.nombre, r.empresa.nif && `NIF ${r.empresa.nif}`].filter(Boolean).join(" · ")))),
    (r.parametros.length > 0 || r.aspecto.cabecera) && h("div", { class: "hoja-intro" },
      r.parametros.length > 0 && h("dl", {}, r.parametros.flatMap((p) => [h("dt", {}, p.etiqueta), h("dd", {}, p.valor)])),
      r.aspecto.cabecera && h("p", {}, r.aspecto.cabecera)),
    r.grafico && h("div", { class: "hoja-grafico", role: "img", "aria-label": `Gráfico: ${r.grafico.filas.map((f) => `${f.etiqueta} ${valor(r.grafico.formato, f.valor)}`).join(", ")}` },
      barrasInforme(r.grafico)),
    r.filas_total || r.solo_totales
      ? h("table", { class: "tabla-informe" },
          h("caption", { class: "oculto" }, r.titulo),
          h("thead", {}, h("tr", {}, r.aspecto.numerar && h("th", { scope: "col", class: "numero" }, "N.º"), columnas.map((c) => h("th", { scope: "col", class: numerica(c) ? "numero" : "" }, c.etiqueta)))),
          cuerpos, totales)
      : h("p", { class: "hoja-vacia" }, "No hay datos para estos filtros."),
    r.limite && h("p", { class: "nota" }, "El informe se ha recortado: hay más filas de las que caben. Añade un filtro."),
    r.aspecto.firma && h("div", { class: "hoja-firma" }, h("span", {}, "Firma y sello"), h("span", {}, "Fecha")),
    h("footer", { class: "hoja-pie" }, h("span", {}, r.aspecto.pie ?? ""), h("span", {}, `Generado el ${new Date(r.generado).toLocaleString("es-ES", { dateStyle: "long", timeStyle: "short" })} por ${r.usuario}`)));
}

function barrasInforme(g) {
  const maximo = Math.max(...g.filas.map((f) => f.valor), 1);
  return h("ul", { class: `barras-informe ${g.tipo}`, "aria-hidden": "true" }, g.filas.slice(0, 20).map((f) => h("li", {},
    h("span", { class: "nombre" }, f.etiqueta || "—"), h("span", { class: "pista" }, h("span", { class: "relleno", style: { "--ancho": `${(f.valor / maximo) * 100}%` } })),
    h("span", { class: "importe" }, valor(g.formato, f.valor)))));
}

function valor(tipo, v) {
  if (v == null || v === "") return "—";
  if (tipo === "moneda") return formato.moneda(Number(v));
  if (tipo === "entero") return formato.numero(Number(v));
  if (tipo === "decimal") return new Intl.NumberFormat("es-ES", { maximumFractionDigits: 2 }).format(Number(v));
  if (tipo === "fecha" && /^\d{4}-\d{2}-\d{2}$/.test(v)) return formato.fecha(v);
  if (tipo === "casilla" || typeof v === "boolean") return v ? "Sí" : "No";
  return String(v);
}
