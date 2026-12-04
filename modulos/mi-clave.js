// Ventana «Mi cuenta»: cambiar la contraseña, descargar los datos propios y, en una cuenta de empresa,
// borrarla con todo lo que tiene (ver privacidad.html).

import { api, urlApi } from "../nucleo/js/api.js";
import { h, aviso } from "../nucleo/js/dom.js";

export function miCuenta(usuario) {
  const campoClave = (id, nombre, etiqueta, autocompletar, error) => h("div", { class: "campo campo--ancho" },
    h("label", { for: id }, etiqueta),
    h("input", { id, name: nombre, type: "password", autocomplete: autocompletar, required: true, "aria-describedby": error.id }),
    error);

  // ---- Contraseña ----
  const errores = { actual: h("span", { class: "error", id: "error-actual" }), nueva: h("span", { class: "error", id: "error-nueva" }) };
  const guardar = h("button", { class: "boton boton--principal", type: "submit" }, "Cambiar contraseña");
  const formClave = h("form", { id: "form-clave", class: "formulario formulario--una", novalidate: true },
    campoClave("clave-actual", "actual", "Contraseña actual", "current-password", errores.actual),
    campoClave("clave-nueva", "nueva", "Contraseña nueva (mínimo 8 caracteres)", "new-password", errores.nueva),
    h("div", { class: "mi-cuenta-acciones" }, guardar));

  formClave.addEventListener("submit", async (evento) => {
    evento.preventDefault();
    Object.values(errores).forEach((e) => (e.textContent = ""));
    guardar.disabled = true;
    try {
      await api("mi-clave", { metodo: "POST", cuerpo: Object.fromEntries(new FormData(formClave)) });
      dialogo.close();
      aviso("Contraseña actualizada");
    } catch (error) {
      const campos = Object.keys(error.errores ?? {});
      campos.forEach((c) => { if (errores[c]) errores[c].textContent = error.errores[c]; });
      if (!campos.length) aviso(error.message, "error");
    } finally {
      guardar.disabled = false;
    }
  });

  // ---- Borrar la cuenta (solo las cuentas de empresa: las demás las gestiona administración) ----
  let zonaBorrar = null;
  if (usuario.rol === "equipo") {
    const erroresBorrar = { clave: h("span", { class: "error", id: "error-borrar-clave" }), confirmacion: h("span", { class: "error", id: "error-borrar-confirmacion" }) };
    const borrar = h("button", { class: "boton boton--peligro", type: "submit" }, "Borrar mi cuenta y mis datos");
    const formBorrar = h("form", { id: "form-borrar", class: "formulario formulario--una", novalidate: true },
      campoClave("borrar-clave", "clave", "Tu contraseña", "current-password", erroresBorrar.clave),
      h("div", { class: "campo campo--ancho" },
        h("label", { for: "borrar-confirmacion" }, "Escribe BORRAR para confirmarlo"),
        h("input", { id: "borrar-confirmacion", name: "confirmacion", autocomplete: "off", required: true, "aria-describedby": "error-borrar-confirmacion" }),
        erroresBorrar.confirmacion),
      h("div", { class: "mi-cuenta-acciones" }, borrar));

    formBorrar.addEventListener("submit", async (evento) => {
      evento.preventDefault();
      Object.values(erroresBorrar).forEach((e) => (e.textContent = ""));
      borrar.disabled = true;
      try {
        await api("mi-cuenta", { metodo: "POST", parametros: { accion: "borrar" }, cuerpo: Object.fromEntries(new FormData(formBorrar)) });
        location.reload();
      } catch (error) {
        const campos = Object.keys(error.errores ?? {});
        campos.forEach((c) => { if (erroresBorrar[c]) erroresBorrar[c].textContent = error.errores[c]; });
        if (!campos.length) aviso(error.message, "error");
        borrar.disabled = false;
      }
    });

    const abrir = h("button", { class: "boton", type: "button", onclick: () => { abrir.replaceWith(formBorrar); formBorrar.elements.clave.focus(); } }, "Borrar mi cuenta…");
    zonaBorrar = h("section", { class: "mi-cuenta-seccion mi-cuenta-seccion--peligro" },
      h("h3", {}, "Borrar mi cuenta"),
      h("p", { class: "nota" }, "Se borran al momento tu cuenta y todo tu ERP. No se puede deshacer: descarga antes tus datos si los quieres conservar."),
      abrir);
  }

  const dialogo = h("dialog", { class: "modal mi-cuenta", "aria-labelledby": "mi-cuenta-titulo" },
    h("h2", { id: "mi-cuenta-titulo" }, "Mi cuenta"),
    h("p", { class: "nota" }, `${usuario.nombre} · ${usuario.email}`),
    h("section", { class: "mi-cuenta-seccion" }, h("h3", {}, "Contraseña"), formClave),
    h("section", { class: "mi-cuenta-seccion" },
      h("h3", {}, "Mis datos"),
      h("p", { class: "nota" }, usuario.rol === "equipo"
        ? "Un archivo JSON con tu cuenta y todo lo que hay en tu ERP."
        : "Un archivo JSON con los datos de tu cuenta."),
      h("a", { class: "boton", href: urlApi("mi-cuenta").href, download: "" }, "Descargar mis datos")),
    zonaBorrar,
    h("div", { class: "modal-pie" },
      h("a", { class: "acceso-enlace", href: "privacidad.html", target: "_blank", rel: "noopener" }, "Cómo tratamos tus datos"),
      h("button", { class: "boton", type: "button", onclick: () => dialogo.close() }, "Cerrar")));

  dialogo.addEventListener("close", () => dialogo.remove());
  document.body.append(dialogo);
  dialogo.showModal();
}
