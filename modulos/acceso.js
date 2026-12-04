// Pantalla de acceso: iniciar sesión, crear una cuenta (que entra al momento), recuperar la contraseña
// y el enlace para elegir otra, que llega por correo.

import { api } from "../nucleo/js/api.js";
import { h, icono } from "../nucleo/js/dom.js";

const ENLACE = /^#\/restablecer\?t=([0-9a-f]+)$/;

// ¿Se ha abierto la página desde el enlace de un correo?
export function hayEnlace() {
  return ENLACE.test(location.hash);
}

export function vista({ correo = false } = {}) {
  const tarjeta = h("div", { class: "tarjeta vidrio acceso-tarjeta" });

  const mostrar = (...contenido) => {
    tarjeta.replaceChildren(
      h("p", { class: "logo" }, "serena", h("span", {}, "|"), h("em", {}, "blush")),
      h("div", { class: "acceso-paso" }, ...contenido),
      h("p", { class: "acceso-legal" }, h("a", { href: "privacidad.html" }, "Cómo tratamos tus datos")),
    );
    // El foco acompaña al cambio de pantalla (teclado y lectores de pantalla)
    setTimeout(() => tarjeta.querySelector("input:not([tabindex='-1']), .acceso-paso .boton")?.focus());
  };

  const cambio = (pregunta, accion, destino) => h("p", { class: "acceso-cambio" }, pregunta, " ",
    h("button", { class: "acceso-enlace", type: "button", onclick: destino }, accion));

  // Formulario con un error por campo y otro general. campos: [nombre, etiqueta, atributos del input]
  function formulario({ prefijo, campos, textoBoton, conTrampa = true, enviar }) {
    const errores = {};
    const general = h("span", { class: "error", id: `${prefijo}-error`, role: "alert" });
    const boton = h("button", { class: "boton boton--principal", type: "submit" }, textoBoton);
    const filas = campos.map(([nombre, etiqueta, atributos]) => {
      errores[nombre] = h("span", { class: "error", id: `${prefijo}-error-${nombre}` });
      return h("div", { class: "campo" },
        h("label", { for: `${prefijo}-${nombre}` }, etiqueta),
        h("input", { id: `${prefijo}-${nombre}`, name: nombre, required: true, "aria-describedby": `${prefijo}-error-${nombre}`, ...atributos }),
        errores[nombre]);
    });
    // Campo trampa para robots: oculto a las personas (y a los lectores de pantalla)
    const trampa = conTrampa && h("div", { class: "trampa", "aria-hidden": "true" },
      h("label", { for: `${prefijo}-web` }, "Web"), h("input", { id: `${prefijo}-web`, name: "web", tabindex: "-1", autocomplete: "off" }));
    const form = h("form", { class: "acceso-formulario", novalidate: true }, ...filas, trampa, general, boton);

    form.addEventListener("submit", async (evento) => {
      evento.preventDefault();
      general.textContent = "";
      Object.values(errores).forEach((e) => (e.textContent = ""));
      boton.disabled = true;
      try {
        await enviar(Object.fromEntries(new FormData(form)));
      } catch (e) {
        const marcados = Object.keys(e.errores ?? {}).filter((c) => errores[c]);
        marcados.forEach((c) => (errores[c].textContent = e.errores[c]));
        if (marcados.length) form.elements[marcados[0]].focus();
        else if (e.estado === 410) enlaceCaducado();
        else general.textContent = e.message;
        boton.disabled = false;
      }
    });
    return form;
  }

  const resultado = (nombreIcono, titulo, texto, boton) => mostrar(
    h("span", { class: nombreIcono === "ok" ? "vacio-icono icono-ok" : "vacio-icono", "aria-hidden": "true" }, icono(nombreIcono)),
    h("h1", {}, titulo),
    h("p", { class: "acceso-texto" }, ...texto),
    boton,
  );

  function iniciarSesion(emailInicial = "") {
    const error = h("span", { class: "error", id: "acceso-error", role: "alert" });
    const email = h("input", { id: "acceso-email", name: "email", type: "email", autocomplete: "username", required: true, value: emailInicial, "aria-describedby": "acceso-error" });
    const clave = h("input", { id: "acceso-clave", name: "clave", type: "password", autocomplete: "current-password", required: true, "aria-describedby": "acceso-error" });
    const entrar = h("button", { class: "boton boton--principal", type: "submit" }, "Entrar");

    const form = h("form", { class: "acceso-formulario", novalidate: true },
      h("div", { class: "campo" }, h("label", { for: "acceso-email" }, "Email"), email),
      h("div", { class: "campo" }, h("label", { for: "acceso-clave" }, "Contraseña"), clave),
      correo && h("button", { class: "acceso-enlace acceso-enlace--pequeno", type: "button", onclick: () => recuperar(email.value) }, "¿Has olvidado tu contraseña?"),
      error,
      entrar,
    );

    form.addEventListener("submit", async (evento) => {
      evento.preventDefault();
      error.textContent = "";
      entrar.disabled = true;
      try {
        await api("entrar", { metodo: "POST", cuerpo: { email: email.value, clave: clave.value } });
        location.reload();
      } catch (e) {
        error.textContent = e.message;
        clave.value = "";
        clave.focus();
        entrar.disabled = false;
      }
    });

    mostrar(
      h("h1", {}, "Iniciar sesión"),
      h("p", { class: "acceso-texto" }, "Entra con tu email y tu contraseña."),
      form,
      cambio("¿Aún no tienes cuenta?", "Crear cuenta", () => crearCuenta()),
    );
  }

  function crearCuenta() {
    mostrar(
      h("h1", {}, "Crear cuenta"),
      h("p", { class: "acceso-texto" }, "Tendrás tu propio ERP, vacío y privado: lo que guardes solo lo verás tú."),
      formulario({
        prefijo: "alta",
        textoBoton: "Crear cuenta",
        campos: [
          ["nombre", "Nombre y apellidos", { type: "text", autocomplete: "name", maxlength: 80 }],
          ["email", "Email", { type: "email", autocomplete: "username", maxlength: 190 }],
          ["clave", "Contraseña (mínimo 8 caracteres)", { type: "password", autocomplete: "new-password", maxlength: 200 }],
        ],
        enviar: async (datos) => {
          await api("crear-cuenta", { metodo: "POST", cuerpo: datos });
          location.reload();
        },
      }),
      cambio("¿Ya tienes cuenta?", "Iniciar sesión", () => iniciarSesion()),
    );
  }

  function recuperar(emailInicial = "") {
    mostrar(
      h("h1", {}, "Recuperar contraseña"),
      h("p", { class: "acceso-texto" }, "Te enviaremos un enlace para elegir otra."),
      formulario({
        prefijo: "recuperar",
        textoBoton: "Enviar enlace",
        campos: [["email", "Email de tu cuenta", { type: "email", autocomplete: "username", value: emailInicial, maxlength: 190 }]],
        // El mensaje no dice si el email tiene cuenta: nadie puede averiguarlo desde aquí
        enviar: async (datos) => {
          await api("recuperar-clave", { metodo: "POST", cuerpo: datos });
          const email = datos.email.trim();
          resultado("ok", "Revisa tu correo",
            ["Si ", h("strong", {}, email), " tiene una cuenta, le llegará un enlace que caduca en una hora. Si no lo ves, mira en el spam."],
            h("button", { class: "boton", type: "button", onclick: () => iniciarSesion(email) }, "Volver a iniciar sesión"));
        },
      }),
      cambio("¿Ya la recuerdas?", "Iniciar sesión", () => iniciarSesion(emailInicial)),
    );
  }

  function restablecer(token) {
    mostrar(
      h("h1", {}, "Elige otra contraseña"),
      h("p", { class: "acceso-texto" }, "Al guardarla se cerrarán las sesiones abiertas en otros dispositivos."),
      formulario({
        prefijo: "restablecer",
        textoBoton: "Guardar contraseña",
        conTrampa: false,
        campos: [["clave", "Contraseña nueva (mínimo 8 caracteres)", { type: "password", autocomplete: "new-password", maxlength: 200 }]],
        enviar: async (datos) => {
          await api("restablecer-clave", { metodo: "POST", cuerpo: { token, clave: datos.clave } });
          resultado("ok", "Contraseña cambiada", ["Ya puedes entrar con tu contraseña nueva."],
            h("button", { class: "boton", type: "button", onclick: () => location.reload() }, "Iniciar sesión"));
        },
      }),
    );
  }

  function enlaceCaducado() {
    resultado("alerta", "Enlace caducado",
      ["Este enlace ya se ha usado o ha caducado. Pide otro desde «¿Has olvidado tu contraseña?»."],
      h("button", { class: "boton", type: "button", onclick: () => location.reload() }, "Ir a iniciar sesión"));
  }

  const enlace = location.hash.match(ENLACE);
  if (enlace) {
    // El enlace no se queda en la barra de direcciones ni en el historial
    history.replaceState(null, "", location.pathname);
    restablecer(enlace[1]);
  } else {
    iniciarSesion();
  }
  return h("section", { class: "acceso" }, tarjeta);
}
