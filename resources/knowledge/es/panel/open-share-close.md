---
id: surveys.panel.open-share-close
title: Abrir, compartir y cerrar una encuesta
summary: Elige a quién va una encuesta y cuánto dura, ábrela, comparte su enlace público o su código QR, ciérrala, repítela o bórrala.
category: content
audience: panel
order: 66
keywords: [abrir encuesta, enviar encuesta, lanzar, publicar encuesta, audiencia, a quién va, socios, roles, participantes, enlace público, compartir, copiar enlace, código qr, qr, cartel, imprimir qr, a4, a6, cambiar enlace, sin cuenta, recordatorio, cierre, días abierta, duración, cerrar encuesta, descartar, no enviar, recuperar, duplicar, copiar a otra actividad, repetir, borrar encuesta, anunciar, canales, telegram, discord]
related: [surveys.panel.create-survey, surveys.panel.notifications, surveys.panel.anonymity, surveys.panel.results]
conditions:
  permissions:
    all: ['surveys:surveys.manage']
---
Una encuesta en borrador no la recibe nadie. Al abrirla empieza a admitir respuestas, su audiencia queda fijada y se le avisa por correo. Todo se prepara en la ficha de la encuesta, en estos bloques.

## A quién va dirigida

En **Audiencia** eliges quién la recibe y puede responderla con su cuenta:

- **Todas las personas con cuenta**.
- **Solo socios**: quienes tienen el rol de {{association_role}}.
- **Algunos roles**: eliges los **Roles** en la lista. Recibe la encuesta quien tenga cualquiera de ellos.
- **Participantes**, con el tipo entre paréntesis (por ejemplo, "Participantes (Evento)"): en las encuestas de una mesa, un torneo o un evento, quienes participaron. Lo decide el módulo de la actividad (por ejemplo, las personas inscritas y confirmadas). Si entre ellas hay invitados sin cuenta, les llega un enlace personal por correo. Esta audiencia es la única posible en esas encuestas, así que se muestra bloqueada, y las encuestas generales no pueden elegirla.

La audiencia se fija al abrir: quien entre después en un rol no la recibe. Si necesitas llegar a más gente, usa el enlace público.

## Plazo

- **Cierre**: cuándo deja de admitir respuestas. Por defecto, los días que marquen los ajustes. Conviene ponerlo siempre: los datos de quien responde sin cuenta se borran al pasar un plazo desde el cierre (mira la guía de anonimato).
- **Días abierta**: sale en lugar de **Cierre** en las encuestas de una mesa, un torneo o un evento, hasta que se envían. Cuentan desde que se envía la encuesta o, si necesita revisión, desde que la aprueban. Al enviarse, la ficha pasa a mostrar el **Cierre** que ha salido de esos días, y ahí puedes cambiarlo. Si prefieres una fecha fija desde el principio, deja los días en blanco, guarda y elige el **Cierre**.
- **Recordatorio**: cuántas horas antes del cierre se recuerda a quien aún no ha respondido. Vacío, no hay recordatorio.

## Resultados

- **Resultados en directo**: los resultados se ven mientras está abierta. En una encuesta anónima, sin esto los resultados esperan al cierre.
- **Quien responde ve los resultados**: además de quien la gestiona, los ve quien la ha respondido. En una encuesta con nombre, ahí sale el nombre público de cada persona, no el de su cuenta. Lo mismo ve en la web quien organiza la actividad.
- **Resumen por correo al cerrar**: al cerrarse, quienes la organizan y quien la creó reciben un resumen (mira la guía de avisos y correos).

## Enlace público

Con **Enlace público** activado, se puede responder sin cuenta desde un enlace que compartes donde quieras (un grupo de mensajería, un cartel con código QR…). En **Quién responde con el enlace** eliges:

- **Una respuesta por correo** (recomendado): pide un correo y envía a esa dirección un enlace de un solo uso, así cada dirección responde una vez. Las direcciones se guardan cifradas y se borran al cerrar la encuesta.
- **Abierto**: cualquiera con el enlace responde, sin dar nada y tantas veces como quiera. Cómodo, pero no impide votar varias veces.

Mientras la encuesta admite respuestas, su ficha muestra el **Enlace para compartir** con **Copiar enlace**. Si el enlace ha llegado donde no debía, pulsa **Cambiar el enlace**, marca la casilla y confirma: el anterior deja de funcionar al momento, y las respuestas y los enlaces personales ya enviados se conservan.

## Código QR

Mientras la encuesta admite respuestas, el menú **⋯** de su ficha tiene **Código QR**: muestra el código y la dirección que lleva, y lo descarga en el **Formato** que elijas (SVG para imprimir a cualquier tamaño, o PNG de 512, 1024 o 2048 píxeles). Sirve para un cartel, una diapositiva o la pantalla de un evento.

Para un cartel, pulsa **Imprimir** en esa misma ventana. Se abre en otra pestaña una hoja con el nombre de la asociación, el título de la encuesta, el código, la fecha de cierre y la dirección corta, para quien no pueda escanear. Arriba eliges el papel:

- **A4**: una hoja con el código grande.
- **4 × A6**: cuatro copias en una hoja A4, para cortar por las líneas y dejar una en cada mesa. Imprímela a tamaño real, sin ajustar a la página.

Pulsa **Imprimir** en la barra y elige la impresora o **Guardar como PDF**. La barra no sale en el papel.

- Con **Enlace público**, lleva al enlace público: responde quien lo escanee, según lo elegido en **Quién responde con el enlace**.
- Sin él, lleva a la encuesta con cuenta: quien lo escanee inicia sesión y responde si la encuesta va dirigida a esa persona.

> [!WARNING]
> Al pulsar **Cambiar el enlace**, los códigos QR ya impresos con el enlace anterior dejan de funcionar: descarga el nuevo. Cuando la encuesta se cierra, el código ya no sirve para responder.

## Vista previa

Antes de abrirla, pulsa **Vista previa** en la cabecera de su ficha. Se abre en otra pestaña tal como la verá quien responde, con lo último guardado: puedes recorrer sus secciones y saltos y pulsar **Enviar** para comprobar las respuestas (en un cuestionario ves también la nota). No se guarda nada, no cuenta como respuesta, no cambia su estado ni avisa a nadie. Funciona en cualquier estado, también abierta o cerrada.

## Abrir

1. Revisa la encuesta y pulsa **Abrir**, en su ficha o en el menú **⋯** de la lista.
2. Confirma. La encuesta pasa a **Abiertas** y se envía el correo a su audiencia.

> [!WARNING]
> Si la encuesta está preparada para cuando termine una actividad y la abres antes, se envía en ese momento y al terminar no sale otra. Por eso hay que marcar una casilla. Para que salga a su hora no hace falta abrirla: elige en **Al terminar** si se envía sola.

Una encuesta general (sin mesa, torneo ni evento) también puede anunciarse en los canales de mensajería de la asociación con **Anunciar en los canales**, si tu web tiene instalado el módulo de notificaciones a canales. Se marca mientras es un borrador y solo se anuncia la primera apertura.

## Descartar y recuperar

Una encuesta de una actividad que aún no se ha enviado se puede descartar con **Descartar**, en el menú **⋯** de su ficha o de la lista. Nadie la recibe y deja de aparecer a quien la organiza, pero sigue en el panel con el estado "Descartada: no se enviará".

Con **Recuperar**, en el mismo menú, vuelve a su sitio:

- Si su actividad no ha terminado, queda preparada para el final, como estaba.
- Si ya ha terminado, queda pendiente de enviar y hay que enviarla a mano, también si antes estaba programada.
- Si la actividad se ha cancelado, no se puede recuperar.

Una encuesta descartada no se puede abrir sin recuperarla antes.

## Cerrar

La encuesta se cierra sola en su fecha de **Cierre**. Para cerrarla antes, pulsa **Cerrar** (en su ficha o en el menú **⋯** de la lista) y confirma. Una encuesta cerrada no se puede volver a abrir. Si hace falta, duplícala.

## Encontrar, repetir y borrar

- La lista se agrupa en **Abiertas**, **Pendientes de revisión**, **Borradores**, **Cerradas** y **Todas**. La columna **De** dice de qué mesa, torneo o evento es cada una, o **General**. En una pantalla estrecha ves solo el **Título** y el **Estado**: el resto de columnas aparecen según el ancho. Las acciones de cada encuesta están en su menú **⋯**, entre ellas las tres siguientes.
- **Duplicar** crea un borrador con las mismas preguntas y ajustes, sin respuestas, sin audiencia fijada y con un enlace público nuevo. Una encuesta de una actividad se copia para la misma actividad o, si eliges otra en **Para** (se busca por su título), para otra del mismo tipo: así, la quedada de este mes puede partir de la del mes pasado. Copiada a otra actividad conserva el título y la plantilla, de modo que **Tendencias** la compara con la original.
- **Guardar como plantilla** crea una plantilla con sus preguntas: escribe el nombre y pulsa **Crear plantilla**.
- **Borrar** elimina la encuesta, todas sus respuestas y sus archivos: marca la casilla para confirmarlo.

> [!WARNING]
> Borrar una encuesta no se puede deshacer. Si solo quieres que deje de admitir respuestas, ciérrala.

[[action:filament.admin.resources.surveys.index|Ver las encuestas]]
