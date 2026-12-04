// Informe a medida imprimible (RA4 de 0491, criterio e): informe.html?id=3[&desde=…&hasta=…&f0=…]
// Si el informe pregunta datos al abrirse, primero se piden; después se pinta la hoja con el aspecto de la empresa.
// El PDF se obtiene con la impresión del navegador («Guardar como PDF»).

import { api, urlApi } from "./api.js";
import { h, mostrarErrores, campoForm } from "./dom.js";
import { hojaInforme } from "../../modulos/disenos.js";

const contenedor = document.getElementById("informe");
const acciones = document.getElementById("acciones");
const parametros = new URLSearchParams(location.search);
const id = Number(parametros.get("id"));

try {
  if (!id) throw new Error("Falta el número del informe en la dirección (informe.html?id=…).");
  const diseno = await api("disenos", { id });
  document.title = `${diseno.nombre} · Blush ERP`;
  const { filtros, periodo } = diseno.preguntas;
  const respondido = (!periodo || parametros.has("desde")) && filtros.every((f) => parametros.has(f.clave));
  if ((filtros.length || periodo) && !respondido) preguntar(diseno);
  else await pintar(Object.fromEntries(parametros));
} catch (error) {
  contenedor.replaceChildren(h("div", { class: "error" }, h("h1", {}, "No se puede mostrar el informe"), h("p", {}, error.message),
    error.estado === 401 && h("a", { class: "boton boton--principal", href: "./" }, "Iniciar sesión")));
}

function preguntar(diseno) {
  const hoy = new Date();
  const iso = (d) => d.toLocaleDateString("sv-SE");
  const campos = [];
  if (diseno.preguntas.periodo) {
    campos.push(campoForm({ etiqueta: "Desde", control: h("input", { name: "desde", type: "date", value: parametros.get("desde") ?? iso(new Date(hoy.getFullYear(), hoy.getMonth(), 1)) }) }));
    campos.push(campoForm({ etiqueta: "Hasta", control: h("input", { name: "hasta", type: "date", value: parametros.get("hasta") ?? iso(hoy) }) }));
  }
  diseno.preguntas.filtros.forEach((f) => campos.push(campoForm({ etiqueta: f.etiqueta, control: h("input", { name: f.clave, required: true, value: parametros.get(f.clave) ?? "", autocomplete: "off" }) })));
  const general = h("p", { class: "error", role: "alert" });
  const formulario = h("form", { class: "formulario-informe", novalidate: true }, campos, general,
    h("button", { class: "boton boton--principal", type: "submit" }, "Ver el informe"));
  formulario.addEventListener("submit", async (e) => {
    e.preventDefault();
    const datos = Object.fromEntries(new FormData(formulario));
    formulario.querySelectorAll("[data-error]").forEach((x) => (x.textContent = ""));
    try {
      await pintar(datos);
      history.replaceState(null, "", `?${new URLSearchParams({ id, ...datos })}`);
    } catch (error) {
      if (!contenedor.contains(formulario)) contenedor.replaceChildren(h("h1", {}, diseno.nombre), formulario);
      mostrarErrores(formulario, error, general);
    }
  });
  contenedor.replaceChildren(h("h1", { class: "titulo-preguntas" }, diseno.nombre), h("p", { class: "nota" }, "Este informe necesita estos datos:"), formulario);
  formulario.querySelector("input")?.focus();
}

async function pintar(datos) {
  const r = await api("disenos", { id, parametros: { ...datos, id: null, datos: 1 } });
  contenedor.classList.toggle("papel--horizontal", r.aspecto.orientacion === "horizontal");
  contenedor.replaceChildren(hojaInforme(r));
  // Orientación de la hoja al imprimir
  document.head.append(h("style", {}, `@page{size:A4 ${r.aspecto.orientacion === "horizontal" ? "landscape" : "portrait"};margin:14mm 12mm}`));
  const exportar = (formato, texto) => h("a", { class: "boton", download: "", href: urlApi("disenos", { ...datos, id, datos: 1, formato }) }, texto);
  acciones.replaceChildren(
    h("a", { href: "./#/disenos", class: "boton" }, "Volver al ERP"),
    h("span", { class: "grupo-acciones" }, exportar("xlsx", "Excel"), exportar("csv", "CSV"),
      h("button", { class: "boton boton--principal", type: "button", onclick: () => print() }, "Imprimir / Guardar PDF")));
}
