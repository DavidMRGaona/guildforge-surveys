# GuildForge - Módulo de encuestas

Encuestas para la plataforma GuildForge: formularios al estilo de un formulario web, sondeos rápidos de una pregunta y encuestas al terminar una mesa, una campaña, un torneo o un evento.

Requiere el core de GuildForge `^3.131.0`.

## Qué hace

- **Plantillas y encuestas** desde el panel, con secciones y diez tipos de pregunta: texto corto, párrafo, opción única, casillas, desplegable, escala, estrellas, fecha, hora y cuadrícula. Las preguntas de opciones admiten «Otra».
- **Saltos entre secciones**, como en Google Forms:
  - cada sección dice adónde ir después: la siguiente, una sección posterior o enviar;
  - una pregunta de opción única o desplegable puede mandar cada opción, «Otra» incluida, a otra sección.

  Solo se salta hacia delante, así que no hay ciclos. Quien responde ve una sección por página, con «Atrás» y «Siguiente». Las preguntas de las secciones saltadas no se piden, y el servidor rechaza las respuestas a ellas. En los resultados, una pregunta que no vio todo el mundo dice «La vieron M de T»; en las anónimas, solo si M llega al mínimo. M deja ver cuántos eligieron cada camino, así que solo aparece donde se ven las preguntas que deciden los saltos: no si están ocultas en esa vista ni si no llegan al mínimo. En la exportación, la celda de quien no llegó dice «No llegó», salvo si alguna pregunta que decide un salto está retenida por el mínimo. Los sondeos no tienen saltos.
- **Sondeo rápido**: una pregunta de opción única o múltiple. Por defecto quien vota ve los resultados en directo.
- **Audiencia**: todas las cuentas, las personas socias, unos roles o las personas de un sujeto (una mesa, un torneo…) que ofrezca otro módulo. Se fija al abrir la encuesta. Enlace público opcional, en uno de dos modos: «Una respuesta por correo» (por defecto: pide un correo y envía a esa dirección un enlace de un solo uso, así cada dirección responde una vez) o «Abierto» (cualquiera con el enlace responde, tantas veces como quiera). Mientras la encuesta acepta respuestas, su ficha en el panel muestra el enlace con un botón para copiarlo y el modo, a quien puede ver la encuesta; con `surveys.manage` se puede cambiar el enlace si ha llegado donde no debía: el anterior deja de funcionar al momento (modal y casilla de confirmación), y las respuestas y los enlaces personales ya enviados se conservan.
- **Respuesta** con la cuenta, con el enlace de invitado o con el enlace público. Cada cuenta, invitado o dirección verificada responde una vez. Quien pide el enlace con un correo de la audiencia recibe su propio enlace, no uno nuevo. La dirección se compara en minúsculas y sin «+etiqueta», se guarda cifrada y se borra al cerrar la encuesta; cada dirección recibe como mucho 3 enlaces al día, y la página nunca dice si una dirección ya respondió.
- **Avisos**: correo al abrir, recordatorio opcional antes del cierre a quien no ha respondido y pestaña «Encuestas» de Ajustes de la cuenta con las pendientes. Los mismos avisos salen también en la campana de la web (centro de avisos del core, requiere core ≥ 3.58), solo para cuentas y con un enlace relativo sin token: el aviso de una invitación se comprueba al entregarlo (la encuesta sigue abierta, la persona sigue en su público y no ha respondido) y, si ya no se cumple, no sale. Cada persona los activa o desactiva por categoría en Ajustes de la cuenta, y puede silenciar una encuesta concreta (`surveys.survey`); al borrar la encuesta se olvidan sus avisos y silencios. El enlace personal de quien responde sin cuenta (`SurveyAccessLink` y las invitaciones a direcciones sueltas) sigue solo por correo. La invitación y el recordatorio se pueden adaptar desde «Contenido de los correos» del core (requiere core ≥ 3.110): son dos correos editables, `surveys.invitation` y `surveys.reminder`, con asunto, texto de la asociación (vacío por defecto: el correo no tiene líneas generales), despedida y hasta dos botones extra; el botón de responder (lleva el enlace personal del invitado) y las líneas con datos (título, cierre, anonimato) no se cambian. Marcadores: `name` (vacío en encuestas anónimas y sin cuenta), `site`, `title` y `closes_at` (vacío sin fecha de cierre).
- **Título de una encuesta silenciada** (core#1229): `SurveyMailSubjectTitleSource` dice el que tiene ahora a quien la recibió, a quien la creó o la mandó a revisar, a quien gestiona su actividad y a quien ve las encuestas en el panel.
- **Encuestas de un sujeto en el panel** (surveys#214): la lista y la ficha dicen el mismo estado que la web (preparada, programada, pendiente de enviar, rechazada o descartada), y la ficha dice de qué sujeto es. Mientras espera al final del sujeto, «Al terminar» elige si sale sola y a las cuántas horas. Abrirla antes del final pide marcar una casilla. Descartar y recuperar están en el menú «⋯»; la de un sujeto cancelado no se recupera.
- **Resultados** en el panel, con un gráfico por pregunta (tipo de gráfico y preguntas ocultas configurables), la tasa de respuesta y la exportación a CSV y Excel. Si la encuesta lo permite, quien responde también ve los resultados.
- **Cierre** por fecha o a mano. Las encuestas solo se borran a mano, con doble confirmación.
- **Tablas del panel**: cada plantilla dice para qué sirve en «Para» (encuestas generales o uno o varios tipos de sujeto de los módulos activos; sin marcar, sirve para cualquiera) y se filtra por uso y por origen, recomendada o propia. Un tipo cuyo módulo ya no está se conserva, marcado «(sin módulo)». Los selectores de plantilla del panel (*Ajustes de encuestas*, por tipo y por sistema de juego; «Encuesta al terminar» del formulario de cada sujeto; «Partir de una plantilla» al crear una encuesta) ofrecen primero las que son para ese tipo, o para encuestas generales, y el resto debajo, en «Otras»; en la web salen en el mismo orden. Las encuestas se agrupan en pestañas por estado con su recuento, y la columna «De» muestra de qué mesa, torneo o evento es cada una (de la instantánea; «General» si no tiene sujeto), con búsqueda y filtro por tipo de sujeto.

## Plantillas recomendadas

El módulo trae 12 plantillas pensadas para una asociación de rol y wargames, todas con una sola pregunta obligatoria y con claves estables para las tendencias:

- **Rol**: «Partida de rol» (mesas sueltas), «Sesión de campaña» (corta) y «Campaña completa».
- **Torneos**: «Torneo de wargames» y sus variantes de Warhammer 40.000, Age of Sigmar, Kill Team y Blood Bowl, que repiten la sección general con las mismas claves y añaden una sección del juego.
- **Eventos**: «Evento de la asociación» (jornadas, puertas abiertas).
- **Junta**: «Satisfacción de los socios», «Interés por actividades y sistemas» y «Disponibilidad de días y franjas». Para elegir entre fechas concretas está el sondeo rápido.

Llegan al instalar el módulo, o con la primera actualización que las trae, también en producción, y solo se crean las que falten (cada una se reconoce por su clave de catálogo): una plantilla que la asociación haya renombrado o cambiado no se toca nunca, y una que haya borrado no vuelve. Las plantillas creadas en esa ejecución pasan a ser las predeterminadas de su tipo de sujeto (mesa, sesión de campaña, campaña, torneo y evento; en torneos, la general) solo donde no había ninguna elegida, con el envío a un clic. Las variantes de cada juego se asignan a mano en «Ajustes de encuestas», en «Plantilla por sistema de juego». Cada recomendada trae relleno «Para»: su tipo de sujeto, torneos en las variantes de cada juego y encuestas generales en las de la junta. Ninguna plantilla guarda el anonimato: lo decide el ajuste de cada tipo de sujeto o la propia encuesta.

Los nombres de los juegos solo sirven para identificarlos; las plantillas no incluyen logos ni textos de sus reglamentos.

## Encuestas de lo que organizas

Cuando termina algo que otro módulo ofrece como sujeto (una mesa, una campaña, un torneo, un evento), se prepara su encuesta con la plantilla configurada para su sistema de juego o, si no la hay, para ese tipo, y se avisa por correo a quien lo organiza. Una sola encuesta por final: si el aviso de que ha terminado llega dos veces, no se duplica.

Desde la web, en la ficha del sujeto o en la pestaña «Encuestas» de Ajustes de la cuenta, quien organiza puede:

- **Enviarla** tal cual, **no enviarla** (el panel la sigue viendo) o **editarla** antes: textos, preguntas, opciones, fechas y ajustes. Las preguntas que vienen de la plantilla no cambian de tipo, para que se puedan comparar. Con la primera respuesta solo se pueden cambiar los textos de ayuda, la fecha de cierre y los ajustes.
- **Programarla**: si el tipo de sujeto tiene el envío automático, sale sola pasado el retraso configurado (12 horas por defecto, 0 para enviarla al terminar, sin máximo). El comando `surveys:send-scheduled` corre cada cinco minutos.
- **Prepararla antes de que termine**: si el sujeto tiene plantilla (la de su sistema de juego o la de su tipo), la página de encuestas del sujeto ofrece «Preparar encuesta» en cualquier momento. Se parte de la plantilla, se edita igual y se elige cómo sale al terminar: sola, con su propio retraso en horas (por defecto, el del tipo), o con el aviso de un clic. Antes del final no se puede enviar a mano. Al terminar se usa esa encuesta, con los datos del sujeto de ese momento, en lugar de crear otra. Si el sujeto se cancela antes de terminar, las encuestas que aún no han salido se descartan y se avisa a quien lo organiza.
- **Preguntar a su gente cuando quiera**: la página de encuestas del sujeto ofrece «Nuevo sondeo» (una pregunta de opción única o de casillas, como en una aplicación de mensajería) y «Nueva encuesta» (un formulario completo, desde cero), mientras el sujeto no se haya cancelado. Puede haber tantas como quiera por sujeto. Se guardan como borrador y van a la audiencia del sujeto en el momento de enviarlas, con los datos del sujeto de ese momento. El anonimato y los días abierta parten del ajuste del tipo de sujeto; sin días, la encuesta queda abierta hasta que se cierra a mano.
- **Cerrarla a mano** mientras está abierta: deja de admitir respuestas y lo ya respondido se conserva.
- **Repetirla**: «Duplicar» en cada encuesta crea un borrador para el mismo sujeto (en el panel, también para otro de su tipo), y «Partir de una encuesta anterior», en la página del sujeto, copia ahí cualquiera de las suyas (por ejemplo, la del torneo del año pasado al de este). Ver «Duplicar y guardar como plantilla».
- **Ver sus resultados** cuando ya ha salido, con la misma regla que el panel (una anónima espera a cerrar y al mínimo de respuestas): participación, una gráfica por pregunta con su tabla de datos, y el texto libre. Elige la gráfica de cada pregunta y cuáles se ocultan.

Cada acción comprueba en el momento que la persona sigue organizando el sujeto: si deja de hacerlo, o el módulo del sujeto se desactiva, pierde el acceso.

## Encuesta al terminar, elegida para cada sujeto

Por defecto sale la plantilla de su sistema de juego o, si no la hay, la del tipo de sujeto, pero cada evento, torneo, mesa o campaña puede elegir otra cosa. Se elige en el formulario del panel de cada sujeto (el campo «Encuesta al terminar», que el core pone con el contrato `SubjectEndSurveyChoiceInterface` y que este módulo implementa) y en la página de encuestas del sujeto en la web. Las opciones son:

- **La plantilla por defecto**: la de su sistema de juego o, si no la hay, la del tipo. No se guarda nada, así que sigue a los ajustes y al sistema de juego del sujeto si cambian. Al crear el sujeto todavía no se sabe su sistema, así que la opción lo dice.
- **Otra plantilla**: cualquiera de las plantillas de formulario, incluida la del tipo cuando el sistema de juego tiene otra. Si después se borra, se usa la plantilla por defecto. Sus preguntas conservan las claves, así que alimenta las tendencias de esa plantilla.
- **Una encuesta propia**: se prepara al guardar a partir de la plantilla que se elija en «Partir de» y se edita con el enlace «Editar la encuesta». Al editar el sujeto también se pueden elegir sus borradores propios, que pasan a ser la encuesta al terminar.
- **Ninguna**: no sale ninguna encuesta.

Mientras el módulo del sujeto aún no lo ofrece como encuestable (por ejemplo, un evento sin publicar o sin inscripciones), solo se puede elegir la plantilla del tipo, otra plantilla o ninguna, y lo elige quien tiene `surveys.manage`. Si se pide una encuesta propia, se guarda su plantilla de partida y se avisa. Elige quien organiza el sujeto o quien tiene `surveys.manage`. Al crear el sujeto todavía no se puede comprobar si quien lo crea lo organiza: se comprueba al guardar, y si no puede elegir, se avisa y se usa la del tipo. La elección se puede cambiar hasta que la encuesta al terminar sale (abierta, o enviada a revisión), también después del final. Una encuesta ya preparada que se sustituye se borra si estaba tal cual la plantilla, y si se había editado se queda como borrador del sujeto (sin su envío programado), así que no se pierde nada. Después del final nada espera ya al final, así que la elección se aplica al momento: una plantilla (o la del tipo) prepara la encuesta, un borrador pasa a serlo y «Ninguna» la quita; la nueva hereda cuándo sale la que sustituye (su hora programada, o lista para enviar con un clic), sin avisar otra vez a quien organiza, y sin encuesta previa queda lista para enviar. El final cuenta desde que este módulo procesa el aviso de final, que llega por la cola: lo que se prepara o se elige en ese rato (normalmente, unos segundos) espera al aviso como una encuesta preparada antes del final, y sale como diga el tipo, con el retraso contado desde el final. Si el aviso no se procesa en un día, el sujeto se da por terminado. «Una encuesta propia» no se ofrece después del final, porque sería lo mismo que elegir su plantilla. Sirve para corregir la plantilla con la que salió una encuesta, que decide con qué la compara Tendencias: las claves solo vienen de la plantilla. Cuando el sujeto se ha cancelado o su encuesta ya ha salido, el campo se muestra bloqueado con el motivo. En la web, «Preparar encuesta» después del final deja elegir la plantilla (con la del tipo marcada) y pasa por la misma elección.

La ficha del sujeto, en su propio módulo, enlaza con sus encuestas a través del contrato del core `SurveySubjectLinksInterface`, que este módulo implementa: a quien lo organiza, con la página de encuestas del sujeto; a cada participante, con su encuesta mientras puede responderla y con sus resultados cuando la encuesta los comparte con quien responde (con las mismas reglas que la página de respuesta). Sin este módulo, la ficha no muestra nada.

## Código QR

Una encuesta que admite respuestas tiene su código QR, dibujado con el generador del core (negro sobre blanco, corrección Quartile). Lleva la dirección que ya se comparte, así que no abre ninguna puerta: quién responde lo sigue decidiendo la ruta que abre.

- **Panel**: «Código QR» en el menú «⋯» de la edición y de la vista, para quien puede ver la encuesta. Muestra el código y su dirección, y lo descarga en SVG o en PNG de 512, 1024 o 2048 píxeles. Lleva el enlace público si la encuesta lo tiene, y si no la dirección con cuenta. Al descargar se dibuja otra vez con la dirección de ese momento. Se puede usar en una impersonación de solo lectura.
- **Web**: «Mostrar QR» junto a «Copiar enlace» en cada encuesta abierta de quien organiza. Lleva la misma dirección con cuenta que copia ese botón, nunca el enlace público, que reparte el panel. La imagen se pide a `GET /encuestas/{id}/qr` (`surveys.manage.qr`, `?formato=png` para descargar un PNG de 1024 píxeles) solo al abrir el diálogo. La ruta comprueba en cada petición que la persona gestiona el sujeto, responde 404 si la encuesta no admite respuestas, no se guarda en caché (`no-store, private`), no se indexa y tiene un límite de 30 por minuto. No lleva extensión porque el servidor web sirve como estáticos las rutas `.svg` y `.png`.
- **Hoja para imprimir** (surveys#178): «Imprimir» en la ventana del panel y en el diálogo de la web abre una página con el nombre del sitio, el título, el código, la fecha de cierre y la dirección corta, sin `https://`. Se imprime en **A4** (código de 14 cm) o en **4 × A6**, cuatro copias de 105 × 148,5 mm en una hoja A4 con líneas de corte. El papel A6 suelto no se ofrece porque casi ninguna impresora doméstica lo tiene. Hay dos rutas, cada una con la dirección y la comprobación de su sitio: `GET /encuestas/{id}/codigo-qr/{a4|a6}` (`surveys.qr.print`, política `view`) y `GET /encuestas/{id}/qr/imprimir/{a4|a6}` (`surveys.manage.qr.print`, quien gestiona el sujeto). Las dos sin caché, sin indexar y con el mismo límite que el código.
- Renovar el enlace público deja sin servicio los códigos ya impresos con el anterior, y al cerrar la encuesta el código ya no sirve para responder.

## Duplicar y guardar como plantilla

Para repetir una encuesta sin montarla a mano:

- **Duplicar** (panel: lista, edición y vista; web: cada encuesta de quien organiza) crea un borrador con la misma definición y los mismos ajustes: anonimato, resultados, audiencia (el tipo, no las personas), enlace público (activado y modo), recordatorio, duración y anuncio en canales. No copia las respuestas, la audiencia fijada al abrir, el enlace público (se genera uno nuevo al abrirla), la revisión ni el envío programado, y nunca es la encuesta al terminar del sujeto. Se titula «Copia de …» y se abre en el editor. Una encuesta que cerraba en una fecha fija recibe la fecha por defecto contada desde hoy; la que dura unos días, los conserva.
- **La definición se copia tal cual**: las preguntas que venían de una plantilla mantienen su clave estable y la copia sigue ligada a esa plantilla, así que las tendencias la agrupan con las demás; las preguntas sin clave siguen sin ella.
- **Otro sujeto**: en la web, la página de encuestas de un sujeto ofrece «Partir de una encuesta anterior» con las encuestas de todo lo que la persona organiza; la copia va a ese sujeto y conserva el título. Hay que gestionar los dos sujetos, y el de destino no puede estar cancelado. En el panel, el diálogo de «Duplicar» de una encuesta de sujeto tiene un campo «Para»: el mismo sujeto (por defecto, con sus datos de ese momento) u otro de su tipo, buscado por título entre los registros enlazables del core (cada tipo de sujeto se busca con el tipo enlazable del mismo nombre; los tipos sin registros enlazables, como las sesiones de campaña, solo se copian al mismo sujeto). Copiada a otro sujeto conserva el título, la plantilla y las claves, lleva el cierre por defecto del tipo y no pasa por revisión, porque se hace en el panel. Al guardar se comprueba otra vez que el sujeto sigue apareciendo en la búsqueda, existe y no está cancelado. Una general sigue siendo general.
- **Revisión**: un duplicado hecho en la web cuenta como contenido sin revisar, así que con la revisión activada espera a un moderador al enviarlo. El del panel no.
- **Guardar como plantilla** crea una plantilla con las preguntas de la encuesta (las claves, solo donde ya las había), con «Para» puesto al tipo de sujeto de la encuesta, o a encuestas generales. En el panel se elige el nombre y la descripción; en la web toma el título de la encuesta y solo lo ve quien tiene `surveys.manage`, porque las plantillas son de toda la asociación.

## Anuncio en los canales

Una encuesta general (no la de un sujeto) puede anunciarse al abrirse en los canales del módulo de notificaciones a canales (Telegram, Discord, Slack y WhatsApp), con la casilla «Anunciar en los canales» del panel, que se elige mientras es un borrador. El anuncio lleva el título, la descripción, la fecha de cierre y el enlace: el público si la encuesta lo tiene; si no, el de responder, que pide iniciar sesión y solo deja responder a la audiencia. Solo se anuncia la primera apertura, ni el recordatorio ni el cierre.

Si la encuesta se cierra, vuelve a revisión, se borra o cambia de enlace público antes de que salga el mensaje, no se anuncia. Quien envía lo pregunta justo antes con el contrato `AnnouncedContentSourceInterface` del core (`surveys.survey`, core ≥ 3.121).

Los módulos no dependen entre sí: este despacha el evento del core `GeneralSurveyOpened` (core ≥ 3.30) y el de notificaciones a canales lo escucha si está instalado, siempre que cada canal tenga activo el tipo «Encuestas».

## Resumen al cerrar

Cuando una encuesta se cierra (por fecha, desde el panel o con «Cerrar ahora»), puede enviar por correo un resumen de sus resultados. Se elige en cada encuesta con la casilla «Resumen por correo al cerrar» (en el panel y en el editor de la web), que parte del ajuste y se puede cambiar hasta que la encuesta se cierra.

- **Quién lo recibe**: quienes organizan el sujeto y siguen pudiendo gestionarlo, con el enlace a los resultados en la web; quien creó la encuesta, solo si todavía puede ver los resultados (en la web si gestiona el sujeto, o en el panel si tiene acceso y `surveys.view_results`); y, si el ajuste lo pide, quien tiene acceso al panel y `surveys.view_results`, con el enlace del panel. Nadie lo recibe dos veces, y las cuentas anonimizadas no lo reciben.
- **Qué dice**: la tasa de respuesta (o las respuestas recibidas si no hay audiencia fija), la opción más votada de cada pregunta de opción (todas si empatan; «Otra» por su nombre, nunca con su texto), la media de cada escala y valoración con estrellas, y cuántas preguntas más hay en los resultados completos. Nunca lleva texto libre. Usa lo mismo que ve quien organiza: sin las preguntas ocultas y con el mínimo de respuestas aplicado a la encuesta y a cada pregunta.
- **Anónimas bajo el mínimo**: el correo lo dice y no da ningún dato, ni siquiera cuántas respuestas hubo.
- Las cuadrículas, las fechas, las horas y los tipos de pregunta que el resumen no conoce no se resumen: cuentan entre las preguntas que hay en los resultados completos.

## Revisión

Con el ajuste «Las encuestas cambiadas fuera del panel requieren revisión», una encuesta cuyo contenido se ha cambiado o escrito desde la web (los sondeos y encuestas propios de quien organiza, siempre) queda «En revisión» al enviarla y no sale hasta que alguien con `surveys.moderate` la apruebe en el panel (o la rechace con un motivo, que vuelve a quien la organiza). Una encuesta ya abierta que se cambia vuelve a revisión y deja de aceptar respuestas mientras tanto; mientras espera, su contenido no se puede tocar. Las fechas y los ajustes no son contenido y nunca pasan por revisión. Apagar el ajuste no aprueba las que ya esperan.

## Anonimato

Una encuesta anónima guarda sus respuestas sin ningún vínculo con la persona: la participación («ya ha respondido») va en otra tabla, y ninguna columna, orden ni hora permite unirlas. La respuesta solo guarda el día.

Sus resultados se muestran al cerrarla (o antes, si tiene los resultados en directo, que debilitan el anonimato) y solo con un mínimo de respuestas, que se aplica también a cada pregunta, al texto libre y a la exportación. El mínimo solo cuenta las respuestas con participación (cuentas, invitados y direcciones verificadas): las del enlace público abierto salen en los resultados, pero no ayudan a alcanzarlo, porque alguien podría enviar respuestas de relleno y deducir otra restándolas. La exportación de una encuesta anónima no lleva ni persona ni fecha. Nunca se muestra quién ha respondido.

**Nombres en los resultados.** En una encuesta con nombre, en la web solo sale el nombre público, tanto para quien responde como para quien organiza la actividad, también en la clasificación de los cuestionarios (`VoterNames::PublicName`, surveys#207 y surveys#210). Una cuenta sin nombre público sale como "Participante sin nombre público", y el recuento no cambia. Quien se apuntó sin cuenta sale con el nombre que dio. El nombre de la cuenta (`VoterNames::AccountName`), que suele ser el nombre y los apellidos reales, es solo para el equipo: los resultados del panel y su exportación. `AccountNameNeverShownTest` recorre todas las salidas y falla si vuelve a salir en otro sitio.

La garantía es frente a quien usa la aplicación, panel incluido; quien tenga acceso directo a la base de datos queda fuera.

## Datos personales

El módulo ofrece sus datos con el contrato del core (`registerPersonalDataSources()`, requiere core ≥ 3.117):

| Fuente | Qué cubre | Al borrar |
|---|---|---|
| `surveys.participation` | Encuestas recibidas, participación, respuestas con nombre y archivos | Invitado: "Invitado/a" donde había un nombre, sin email, referencia ni enlaces. Cuenta: se queda su id. En los dos casos se vacían los textos y se borran los archivos. Los recuentos no cambian |
| `surveys.organization` | Encuestas que organiza, crea, cambia, envía a revisión o revisa, plantillas y encuesta elegida para el final de una actividad | Se quedan los ids. El motivo de un rechazo pasa a "Motivo retirado" |

- **Anónimas**: nunca se leen ni se tocan sus respuestas. La copia no dice si la persona respondió, ni da la fecha del recordatorio, que lo delataría.
- **Invitados por email**: mientras la encuesta admite respuestas se compara la dirección cifrada. Al cerrarla queda `email_fingerprint`, un HMAC por encuesta con la clave de la aplicación, si hay algo que encontrar después. Si cambia la clave, esos datos esperan al plazo.
- **`surveys_responses.recipient_id`** une una respuesta con su invitado solo en las encuestas con nombre.
- **Una respuesta por persona**: si se borra a quien ya respondió en una encuesta abierta con enlace verificado, queda el HMAC de su dirección en `guest_reference`, y no recibe otro enlace. No se crea si la fecha de cierre ya pasó o si la dirección no se puede descifrar. Se borra al cerrar. En una encuesta que nadie cierra (en revisión o rechazada), la borra la tarea diaria con la misma regla que a los invitados, o en cuanto termina si el plazo está desactivado. Sin fecha de cierre se queda mientras siga abierta.
- **Nombres que son un email**: hay actividades que dan el email cuando no tienen nombre. `GuestName` no lo guarda como nombre, y `AddressNames` limpia los anteriores al cerrar y en la tarea diaria.
- **Archivos**: se borran del disco privado después del commit. Si falla, los recoge `surveys:prune-files`.
- **Bloqueo**: el borrado retiene de una vez y por orden de id las encuestas de la persona, para las dos fuentes (`SurveyLocks`). Todo lo que guarda una encuesta o sus destinatarios retiene su fila (`findForUpdate()`) y lee después. Nunca guardes una encuesta leída con `find()` o `findOrFail()`: devolvería lo que se borró entre medias. `ErasureRacesTest` cubre cada caso.
- **`surveys:anonymize-guests`** (04:50) anonimiza a los invitados al pasar el plazo de **Privacidad** del core, leído en cada pasada. Desactivado, no toca a ningún invitado. Ilegible, no toca nada. Cuenta desde el cierre, o desde la fecha de cierre si la encuesta se quedó en revisión. Sin fecha de cierre, cada invitado tiene un año desde el último correo o su respuesta, y después el plazo. Una respuesta ya anonimizada que conserve algún dato se vuelve a limpiar.

### Política de privacidad

Lo que la política de privacidad del sitio dice de las encuestas está en `src/Infrastructure/Legal/SurveysPolicyPieces.php` (contrato del core `docs/modules/privacy-policy-pieces.md`), solo en castellano y sin `lang/`. **Si cambia qué datos se guardan, cuánto tiempo o quién los ve, hay que repasar ese texto en el mismo cambio.** `tests/Feature/Legal/PrivacyPolicyPiecesTest.php` compara sus frases con lo que hace el código.

## Actividad para otros módulos

El módulo ofrece al contrato de actividad del core (core#774) la fuente `surveys.response` («Encuestas respondidas», tipo `survey_response`, papel `respondent`), con la que, por ejemplo, el módulo de logros premia a quien da su opinión. Cada respuesta es un sujeto con un único hecho: la persona que respondió, fechado al inicio del día en que respondió (la respuesta solo guarda ese día, nunca la hora).

**Qué cuenta.** Solo lo que cualquier cuenta puede saber que existe y no dice nada restringido de quien responde. Una respuesta cuenta cuando se cumplen las cuatro condiciones:

- La encuesta **no es anónima**. Una encuesta anónima no informa de nada nunca: sus respuestas no guardan persona y las participaciones («ya ha respondido») jamás se leen. Una anónima no puede pasar a nombrada (el dominio lo prohíbe), y aunque alguien cambiase la columna a mano, sus respuestas siguen sin persona y no cuentan. Una nombrada que se vuelve anónima (solo posible mientras no tiene respuestas) deja de contar lo que tuviera.
- Su público es **todas las cuentas**. Las dirigidas a socios, a unos roles o a las personas de un sujeto (una mesa, un torneo, un evento) no cuentan: responder a una diría que la persona es socia, tiene un rol o participó en algo, y una cuenta ajena a ese público ni siquiera puede saber que la encuesta existe.
- Está **abierta o cerrada**. Un borrador nunca salió, y una encuesta en revisión está en pausa hasta que alguien la apruebe (cuenta otra vez al aprobarla).
- Es de una **cuenta** que existe (desactivada incluida; el core descarta las anonimizadas). Las respuestas de invitados y del enlace público nunca cuentan.

Los tres tipos de encuesta (formulario, sondeo y disponibilidad) cuentan igual. **Solo totales:** `respondent` entra en la excepción aceptada de «solo totales», como `player`, `attendee` y `booker`: quien consuma esta fuente solo enseña a los demás cuántas encuestas ha respondido una persona («5 encuestas»), nunca una encuesta concreta, y cada persona puede ocultar sus logros.

**Quién ve el título.** `describe()` relaciona a una persona con una encuesta, así que solo responde a **quien dio la respuesta** (título y enlace a la encuesta) y a quien puede **leer los resultados** (`surveys.view_results`, solo el título). Nadie más: ni quien recibió la encuesta, ni quien solo gestiona encuestas sin ver sus resultados, ni un invitado. Una respuesta que no cuenta no se describe a nadie, tampoco a su propia persona.

**El público no cambia con respuestas.** Una encuesta que ya tiene respuestas no puede cambiar de público (`Survey::changeAudience()` lo rechaza), ni siquiera si volvió a borrador tras rechazarla en revisión. Así las respuestas dadas a un público nunca pasan a leerse como las de otro.

**Cuándo se publica** (`ActivityRecorded`, siempre con el id de la respuesta, sin datos): al responder, al retirar una respuesta, cuando la encuesta empieza o deja de contar (pasa a revisión o se aprueba, se vuelve anónima, cambia de público, vuelve a borrador), al borrarla (sus respuestas se van con ella por la clave foránea, sin eventos de modelo: se piden antes y se publican cuando ya no están) y al eliminar o anonimizar una cuenta. Las encuestas muy grandes se publican en lotes de 500 por trabajo en cola, que se encola al confirmarse el cambio; si la cola no responde, se registra y el guardado no falla. Mover una respuesta de encuesta o de cuenta solo se publica si contaba antes o cuenta ahora. Desactivar una cuenta no publica nada: sus respuestas siguen contando. Un fallo al publicar nunca cuesta la respuesta: se registra por su clase y el consumidor lo corrige al recalcular con `history()`, que recorre todas las respuestas que cuentan en páginas de hasta 500, con cursor opaco. Los cambios hechos con el constructor de consultas no lanzan eventos; el módulo no hace ninguno sobre estas tablas.

## Totales para informes

El módulo ofrece al contrato de totales de un periodo del core (core#1333, `docs/modules/period-totals.md`) la fuente `surveys.activity`, con la que, por ejemplo, la memoria de actividades cuenta la vida interna del ejercicio. Da dos cifras y nada más: ningún id, nombre, fecha ni título.

| Clave | Nombre | Qué cuenta |
|---|---|---|
| `answered_surveys` | Encuestas con respuestas | Las encuestas que recibieron alguna respuesta en el periodo, una vez cada una. Una encuesta respondida en dos años cuenta en los dos |
| `responses` | Respuestas recibidas | Las respuestas que llegaron en el periodo |

**Qué cuenta.** Todo lo que de verdad se envió y se respondió, a diferencia de la actividad para otros módulos, porque una cifra no dice nada de nadie: encuestas anónimas y con nombre, de los tres tipos, dirigidas a cualquier público, y respuestas de cuentas, de invitados, del enlace público (en el modo "Abierto", todas las que envíe una misma persona) y de cuentas anonimizadas o eliminadas.

**Qué no cuenta.** Lo que nunca salió: los borradores y las encuestas que esperan su primera aprobación. Las vistas previas no guardan nada, y no hay respuestas de prueba ni respuestas que esperen revisión.

**Se mira si la encuesta llegó a enviarse (`opens_at`), no su estado.** Una encuesta abierta que se cambia vuelve a revisión, y a borrador si se rechaza, con las respuestas que ya tenía. Siguen contando: se dieron de verdad.

**Los días.** Una respuesta solo guarda el día en que se envió, en la zona horaria que ve la gente. Ese día se compara con los días del periodo, nunca con sus instantes.

**Las cifras de un periodo antiguo solo bajan si alguien borra una encuesta.** Sus respuestas se van con ella. El módulo no borra encuestas ni respuestas pasado un tiempo, y anonimizar a una cuenta o a un invitado conserva sus respuestas.

## Analítica de uso

El módulo cuenta tres cosas en la analítica de uso del core (core#943, eventos del servidor, enviados tras confirmarse el cambio y nunca con texto de la persona). Solo viajan valores cerrados, tramos y números enteros agrupados: nunca una respuesta, un título, un nombre ni el id de una encuesta, un sujeto o una cuenta. El core añade `module`, `audience`, `origin` (persona, equipo o sistema) y `page`. Las encuestas no tienen listado público, así que no hay filtros.

| Evento | Cuándo | Propiedades |
|---|---|---|
| `surveys.response.submitted` | Se guarda una respuesta (cuenta, invitado o enlace público). Una respuesta rechazada no cuenta. | `subject_type`, `questions_bucket` (tramo del número de preguntas de la encuesta) |
| `surveys.results.viewed` | Una página de la web muestra los resultados: a quien organiza el sujeto, o a quien respondió cuando la encuesta los comparte. Solo cuenta si de verdad se muestran (no mientras esperan, por ejemplo por no llegar al mínimo de respuestas). Cada apertura cuenta, repetidas incluidas. No cuentan el resumen al cerrar, los enlaces a la encuesta ni el panel, que cubren sus propios eventos. | `viewer` (`organizer` o `respondent`), `subject_type` |
| `surveys.survey.opened` | Solo la **primera** vez que se publica una encuesta; volver a abrirla no cuenta. Desde la web, la revisión o el panel se registra a nombre de quien actúa; el envío automático al terminar el sujeto y el programado se registran como sistema. | `subject_type`, `kind` (`form`, `poll` o `availability`) |

**Cola.** Los envíos automáticos (al terminar el sujeto y los programados) se registran como sistema cuando corren en un trabajador de cola o en la consola. Con la cola `sync` dentro de una petición web se atribuyen a quien la provocó.

`subject_type` es una elección cerrada: `general` (encuesta sin sujeto), `game-table`, `campaign`, `campaign-session`, `event` u `other` (cualquier otro tipo de sujeto).

## Tendencias

Cómo evoluciona cada pregunta de una plantilla en las encuestas hechas con ella. Las preguntas se siguen por su clave estable, aunque cambie su texto. Las opciones, las filas y las columnas de la cuadrícula se siguen por su identificador, que se conserva al copiar la plantilla: las opciones y columnas que una encuesta añade o vuelve a crear cuentan en «Opciones anteriores», y sus filas nuevas no cuentan. Las preguntas añadidas a mano, sin clave, y las encuestas propias del organizador, sin plantilla, no entran.

- **Qué se dibuja**: la media por periodo en escalas y estrellas; el reparto por opción en opción única, desplegable y casillas (en casillas, el porcentaje de quienes respondieron); un gráfico por fila en la cuadrícula. El texto libre, la fecha y la hora no tienen tendencia.
- **Filtros**: tipo de sujeto, organizador, sistema de juego (el atributo `game_system` de la instantánea) y fechas. Se agrupa por mes, trimestre o año, según la fecha del sujeto (su inicio; en las encuestas generales, la apertura), en la zona horaria del sitio. Se puede comparar por organizador, sistema de juego o tipo de sujeto, con 8 series como mucho: el resto se junta en «Resto».
- **Anonimato**: solo cuentan las encuestas cuyos resultados ya se pueden ver por separado (cerradas o con resultados en directo y, en las anónimas, con el mínimo; cada pregunta, con el suyo). Así, combinar filtros nunca revela una encuesta que sola no se ve. Además, cada punto necesita el mínimo de respuestas verificadas.
- **Quién lo ve**: la organización, en el panel (*Encuestas → Tendencias*, o desde la tabla de plantillas), con `surveys.view_results`. Cada organizador, en la web (`/encuestas/tendencias`, enlazada desde la pestaña *Encuestas* de Ajustes de la cuenta), solo las encuestas en las que figura como organizador en la instantánea, sin filtrar ni comparar por organizador y sin las preguntas que cada encuesta oculta en sus resultados.

## Permisos

Ninguno se concede solo; se dan en el editor de roles.

| Permiso | Para qué |
|---|---|
| `surveys.manage` | Crear y editar plantillas y encuestas, abrirlas, cerrarlas y borrarlas |
| `surveys.view_results` | Ver los resultados, exportarlos y ver las tendencias |
| `surveys.moderate` | Revisar las encuestas creadas fuera del panel (llega con la creación desde la web) |

## Ajustes

En «Ajustes de encuestas», en el panel (con `surveys.manage`): mínimo de respuestas de las encuestas anónimas (3 por defecto; 0 lo quita), días hasta el cierre por defecto (7), si las encuestas nuevas son anónimas, si las encuestas generales nuevas marcan «Anunciar en los canales» (no por defecto), si las encuestas nuevas marcan «Resumen por correo al cerrar» (sí por defecto), si ese resumen va también a quien puede ver resultados en el panel (no por defecto) y si los cambios hechos fuera del panel se revisan.

Por cada tipo de sujeto que ofrezcan los módulos activos: la plantilla de su encuesta (sin plantilla no se prepara ninguna), si se envía sola y con cuántas horas de retraso, los días que queda abierta y si es anónima.

Si el módulo del sujeto lista sus sistemas de juego (game-tables y tournaments lo hacen), el tipo tiene además «Plantilla por sistema de juego»: una lista de sistemas, cada uno con su plantilla. Un sujeto de un sistema de la lista sale con esa plantilla; los demás, con la del tipo. El sistema se reconoce por su identificador en su módulo, no por su nombre, así que cambiarle el nombre no rompe la regla. Si se borra un sistema, su fila se sigue viendo como «Un sistema de juego que ya no existe» para poder quitarla, y si se borra la plantilla de una fila, se usa la del tipo. Lo que se elija en el formulario de cada sujeto sigue mandando.

## Ayuda

El módulo trae sus guías para el centro de ayuda del core (`resources/knowledge/es/`), escritas para quien no conoce el módulo y cada una visible solo para quien puede hacer lo que explica.

- **Panel** (categoría «Contenido», en orden): «Encuestas: cómo funcionan» (la de entrada), crear una encuesta, tipos de pregunta, secciones y saltos, cuestionarios con nota, sondeos rápidos y de disponibilidad, abrir, compartir y cerrar, anonimato y privacidad, avisos y correos, resultados, tendencias, plantillas, la encuesta al terminar de mesas, torneos y eventos, ajustes y revisión. Cada una pide el permiso de lo que explica; la de la encuesta al terminar la ve cualquiera del panel, porque el campo sale en los formularios de las actividades.
- **Sitio** (categoría «Comunidad»): responder una encuesta y «Encuestas anónimas: qué se guarda de ti», para cualquier cuenta, y cuatro para quien organiza (la encuesta al terminar, sondeos y encuestas propios, preguntas, secciones y saltos, y resultados y tendencias). Estas cuatro piden la capacidad `surveys.organizes_surveys`, la misma regla que la parte «De lo que organizas» de la pestaña *Encuestas* de Ajustes de la cuenta. El botón de las tendencias pide `surveys.has_trends`.

El «?» de cada página abre la guía más concreta: las del panel con `HasKnowledgeGuideAction` y las de la web con `HelpLink`. En las páginas de otros módulos llega por los contratos del core (core ≥ 3.35): el campo «Encuesta al terminar» abre la guía que da `EndSurveyChoiceDTO::$guideId`, y el bloque «Encuestas» de cada ficha, la de `SurveySubjectLinksDTO::$guideId` (la de organizador para quien gestiona la actividad, la de responder para el resto). `KnowledgeGuidesTest` pasa el lint de la base de conocimiento en el CI.

## Datos de desarrollo

`DevelopmentSeeder` deja un entorno completo para revisar el módulo. Solo actúa en el entorno `local`: el core ejecuta todos los seeders de un módulo al instalarlo y al actualizarlo, también en producción, y en los tests no hace nada salvo en los suyos. Para cargarlo a mano en una instalación local donde aún no se ha ejecutado, desde `src/`:

```bash
php artisan module:seed surveys
```

`module:seed` ejecuta cada seeder una sola vez por instalación. Las clases de `database/seeders` no están en el autoload, así que `db:seed --class` no las encuentra. Para volver a cargar los datos:

```bash
php artisan tinker --execute="require_once 'modules/surveys/database/seeders/RecommendedTemplatesSeeder.php'; require_once 'modules/surveys/database/seeders/DevelopmentSeeder.php'; app(Modules\Surveys\Database\Seeders\DevelopmentSeeder::class)->run();"
```

Se puede repetir: cada encuesta tiene un id fijo y se sustituye, con sus respuestas, en lugar de duplicarse. No envía ningún aviso.

- **Cuentas**: las de ejemplo que comparten los módulos (`john.doe`, `jane.doe`, `richard.roe` y `mary.major@example.local`) y «Participante 01» a «Participante 16» (`participante01@example.local`…), todas con la contraseña `password`; la mitad, con el rol de socio si existe. El admin del core (`admin@example.local`) organiza varias encuestas y tiene encuestas pendientes en Ajustes de la cuenta.
- **Plantillas**: las recomendadas y una propia con los diez tipos de pregunta.
- **Encuestas generales y sondeos**: en borrador, abiertas y cerradas; anónimas y nominales; para todas las cuentas, para los socios y para un rol; con enlace público en sus dos modos; una cerrada por debajo del mínimo, para ver el aviso; y «Prueba de lógica condicional», nominal y abierta, con saltos entre sus cuatro secciones y respuestas por cada camino.
- **Encuestas de sujeto** de mesas, sesiones de campaña, campañas, torneos y eventos, solo como instantáneas: abiertas, preparadas antes del fin, a un clic, descartadas, programadas, pendientes de revisión y rechazadas con su motivo.
- **Un año de histórico** para las tendencias: mesas de varios organizadores y sistemas, sesiones de campaña, torneos de cada juego y la satisfacción de los socios, con valores que mejoran con los meses. Las mesas de Mary Major son nominales y con dos respuestas, así que sus cortes quedan por debajo del mínimo.
