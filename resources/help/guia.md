# Guía del sistema (la lee WeddingBot, el asistente del panel)

Cómo editarla:
- Cada tema empieza con: ## Título | pantalla | roles
- pantalla: a dónde lleva el botón «Ir a…» de la respuesta (los códigos están en app/Services/HelpAssistant.php). Un guion (-) = ninguna.
- roles: quién puede preguntar por ese tema (admin, planner, hostess).
- Una línea que empieza con [admin] (o [admin,planner]) solo se usa para esos roles.
- WeddingBot solo responde lo que está escrito acá: si una pantalla cambia, hay que actualizar su tema.
- No escribir claves, teléfonos ni datos de invitados.

## Cómo está organizado el panel | - | admin, planner
- El menú de la izquierda tiene todas las pantallas. La flecha de arriba lo achica o lo agranda.
- «Evento Activo», arriba del menú, elige con qué evento trabajás. Lista de invitados, mensajes, mesas, timing e invitación muestran siempre los datos de ese evento.
- Abajo del menú se cambia entre Modo Claro y Modo Oscuro, y se cierra la sesión.
- El panel se actualiza solo cada pocos segundos: no hace falta recargar la página.
- Un evento finalizado, inactivo o con la fecha ya pasada queda en modo solo lectura: se puede consultar y exportar, pero no enviar WhatsApp, cargar invitados ni modificar.
[admin] - Roles: el administrador ve todo; la wedding planner ve solo sus eventos; la anfitriona ve solo la lista y las pulseras de los eventos que le asignaron.
[planner] - Solo el administrador puede: crear eventos, configurarlos (fecha, plazo, plantillas, qué pregunta el bot), cambiar la ubicación y aprobar planes. Si necesitás uno de esos cambios, pedíselo.

## Cómo está organizado el panel para la anfitriona | - | hostess
- Tenés tres pantallas: Lista de Invitados, Pulseras y Acceso, y Aplicación.
- «Evento Activo», arriba del menú, elige el evento. Solo ves los eventos que te asignaron.
- En la web, la Lista de Invitados es de solo lectura: podés buscar, filtrar y descargar el Excel.
- El ingreso se registra desde la app Wedding Check (escaneando el QR) o, si el evento usa pulseras, desde Pulseras y Acceso.
- Para confirmar, editar o eliminar invitados, o para enviar mensajes, hay que pedírselo a la wedding planner.

## Panel de Confirmaciones | dashboard | admin, planner
- Es el resumen del evento: total de invitaciones, asistencia confirmada, pendientes, los que no asistirán, invitaciones enviadas e ingresos el día del evento. También muestra cuánto falta para la fecha límite.
- Debajo están el progreso de los envíos de WhatsApp en curso y la misma tabla de Lista de Invitados.

## Lista de Invitados: buscar, filtrar y descargar | guests | admin, planner, hostess
- Buscador: por nombre, cédula, teléfono, mesa o notas. No importan los acentos, espacios ni puntos.
- Filtro «Asistencia»: Todos, Confirmados (incluye a los que ya entraron), Ingresaron (aparece cuando entró alguien), Pendientes, Rechazados.
- Filtro «Invitación»: Todas, Sin enviar, Enviadas. «Sin enviar» muestra a quienes todavía no recibieron la invitación.
- También se filtra por categoría (con adultos, con jóvenes, con niños), por mesa y por datos (con restricción alimentaria, sin cédula, sin teléfono, falta avisar cantidad, con notas). Los filtros se combinan y «Limpiar filtros» los quita.
- El botón «Excel» descarga la lista tal como se ve, con los filtros aplicados.
- Al tocar el título de una columna se ordena por ese dato.

## Lista de Invitados: agregar, editar y eliminar | guests | admin, planner
- «Agregar Uno»: carga una invitación a mano. Es una invitación por teléfono: se indica cuántos adultos, jóvenes y niños son, contando al titular.
- Acompañantes: se cargan con nombre y, si se quiere, cédula. Así cada uno se puede sentar por separado en Mesas.
- «Otros teléfonos»: números de la misma invitación (por ejemplo la pareja). Si escriben desde ahí el sistema los reconoce, pero los mensajes van solo al celular principal.
- El lápiz edita la invitación. El campo «Confirmaron» es la cantidad que respondió el invitado: el pase QR vale para esa cantidad.
- La columna «Asistencia» cambia el estado a mano. Al pasar de Pendiente o Rechazado a Confirmado, el sistema le manda el pase QR por WhatsApp. En quien ya entró, elegir otro estado deshace su ingreso.
- «Subir Excel» lleva a la Planilla de invitados.
- El tacho de cada fila elimina ese invitado. El tacho de arriba borra TODA la lista y no se puede deshacer.
- Marcando varios con la casilla aparecen: «Unir en una invitación» (personas cargadas por separado que son la misma invitación), «Cantidad correcta» (solo confirmados) y «Eliminar».
- El ícono de copiar copia el link personal de confirmación del invitado.
- Si dice que se alcanzó el límite de invitados, el evento llegó al cupo de su plan: ver «Planes y cupo de invitados».

## Enviar las invitaciones por WhatsApp | guests | admin, planner
- En Lista de Invitados tocá «Enviar WhatsApp» y después «Enviar en segundo plano a los N invitados pendientes». Salen a todos los que todavía no la recibieron, sin importar el filtro de la lista.
- También se puede enviar de a uno desde esa misma ventana, copiar el mensaje o abrirlo en WhatsApp Web.
- El envío sigue en el servidor aunque cierres la ventana o el navegador. El porcentaje se ve arriba de la lista.
- Los mensajes salen de a uno, con pausas y con un límite diario, para que WhatsApp no bloquee el número. Por eso una lista grande puede tardar horas o seguir al día siguiente.
- «Detener envíos», al lado del porcentaje, cancela lo que todavía no salió. La X del cuadro flotante solo lo oculta: el envío sigue.
- 100% significa que no queda nada por salir. Los que dieron error se cuentan aparte: casi siempre es un teléfono mal cargado.
- Si el progreso avisa que el procesador de envíos no está funcionando, no sale ningún mensaje.
[planner] - En ese caso hay que avisarle al administrador.
[admin] - En ese caso hay que iniciar en el servidor el procesador de colas (php artisan queue:work, idealmente con Supervisor).

## Recordatorios | guests | admin, planner
- Botón «Recordar (N)» de Lista de Invitados: a todos los que recibieron la invitación y no respondieron. Antes de enviar se puede leer y editar el texto, y destildar personas. No se repite a quien ya tuvo un recordatorio en las últimas 12 horas.
- La campana de cada fila le manda el recordatorio solo a ese invitado.
- Si el botón no aparece, es porque no hay a quién recordarle.
- Además hay recordatorios automáticos antes de la fecha límite.
[admin] - La frecuencia de los automáticos (uno el día antes, cada N días o ninguno) se elige en Configurar Evento.
[planner] - La frecuencia de los automáticos la configura el administrador.
- En los eventos con invitación digital externa, o donde el bot solo recibe la cédula, no hay recordatorios automáticos.

## Corregir la ubicación y avisar | guests | admin, planner
- Botón «Corregir ubicación» de Lista de Invitados. Tiene dos avisos separados: a los confirmados y a los pendientes que ya recibieron la invitación. El texto se puede editar y tiene vista previa.
[admin] - Primero se guarda la ubicación nueva y después se envía cada aviso.
[planner] - La ubicación la cambia el administrador. Una vez corregida, podés enviar los avisos desde ahí.
- No se avisa a los que rechazaron ni a los que todavía no recibieron la invitación: a ellos les llega ya con la ubicación nueva.
- Si la imagen de la invitación o el texto de la plantilla tienen la dirección vieja escrita, hay que cambiarlos aparte.

## Cambió la cantidad de personas de una invitación | guests | admin, planner
- Se edita con el lápiz. Si ya había recibido la invitación o confirmado, la fila muestra «falta avisar».
- «Correcciones (N)» les avisa a todos esos: los pendientes reciben un recordatorio con los lugares corregidos y los confirmados una disculpa con la cantidad correcta. Su QR sigue siendo el mismo.
- Para uno solo confirmado está el ícono «Enviar disculpa con la cantidad correcta».

## Pase QR | guests | admin, planner
- Se envía solo por WhatsApp cuando el invitado confirma. Sirve para entrar y vale para la cantidad de personas confirmadas.
- El ícono QR de la fila lo reenvía. Aparece solo en confirmados con teléfono.

## Qué hace el bot de WhatsApp | messages | admin, planner
- Responde solo a los invitados: toma el 1 (va) o el 2 (no va), pregunta cuántos van si la invitación es de varias personas, y envía el pase QR.
- Si está activado para el evento, también pregunta por restricciones alimentarias y por la cédula. Lo que contestan se guarda en la lista.
- Entiende mensajes escritos con palabras propias, y audios, usando inteligencia artificial, y contesta dudas con los datos del evento.
- Lo que no puede resolver (por ejemplo, pedidos de más lugares) queda en Mensajes, en «Responder».
- Si una persona del equipo escribe en el chat, el bot sigue anotando confirmaciones, pero no habla por encima.
- En eventos con nuestra Invitación Digital el bot no interviene: el invitado confirma en la página web.
[admin] - Lo que pregunta el bot se elige en Configurar Evento, en «Qué pregunta el chatbot de WhatsApp».
[planner] - Lo que pregunta el bot lo configura el administrador.

## Mensajes | messages | admin, planner
- Es la bandeja de conversaciones de WhatsApp del evento. El número verde del menú son los mensajes sin leer.
- «Responder» muestra solo a quienes esperan la respuesta de una persona. Lo que escribís sale por el número del sistema.
- «Resuelto» quita la marca de pendiente sin enviar nada.
[admin] - Solo el administrador puede eliminar una conversación, borrar los mensajes del evento o usar «Limpieza» para borrar los antiguos. No se puede deshacer.

## WhatsApp | whatsapp | admin, planner
- Muestra los chats como en WhatsApp y permite escribirle primero a cualquier invitado del evento que tenga teléfono.
- Un mensaje enviado se puede editar durante 15 minutos.
- Diferencia con Mensajes: Mensajes sirve para ver quién espera respuesta; WhatsApp, para chatear y empezar conversaciones.

## Planilla de invitados (subir un Excel) | ai-list | admin, planner
- Se suben archivos .xlsx, .xls o .csv, o se pegan filas copiadas de Excel. Se corrige todo ahí mismo antes de importar.
- «Total Personas» incluye al titular: un 2 es el invitado más 1 acompañante.
- Las filas en rojo tienen un error: pasando el mouse por encima dice cuál es. Hasta corregirlas no deja importar.
- «Unir acompañantes y duplicados» junta filas de la misma invitación. «Completar acompañantes vacíos» pone nombres genéricos donde faltan.
- «Enviar a confirmar» descarga el Excel revisado y prepara un mensaje para que los anfitriones den el OK.
- Para terminar se toca «Importar N invitaciones». Un teléfono que ya estaba cargado se actualiza y no se duplica. Importar no envía las invitaciones.

## Distribución de Mesas | tables | admin, planner
- «Crear Nueva Mesa» pide nombre o número y capacidad. «Auto-Detectar Mesas» crea las que ya están escritas en los invitados.
- Se arrastra al invitado a su mesa, o se usa «Asignar Mesa». Los acompañantes con nombre se pueden sentar en otra mesa.
- «Mapa 3D» muestra el plano del salón.
- «Mesas por Excel»: se descarga la lista, se completa la columna Mesa y se sube ese mismo archivo. No se deben cambiar los títulos de las columnas.
- «Exportar / Imprimir»: plano del salón, lista de ubicación para la entrada, reporte de catering, lista de recepción y Excel completo. Para tener un PDF, en la ventana de impresión se elige «Guardar como PDF».
- Al eliminar una mesa, sus invitados vuelven a «sin mesa».
[admin] - «Carteles de Mesa (3D)» imprime carteles triangulares para los centros de mesa.

## Timing del Evento | timing | admin, planner
- Es el cronograma del día. Se carga subiendo un Word, PDF o texto («Subir Word / PDF»), pegando el texto («Pegar Texto») o de a uno («Agregar Hito»).
- Después de cambiar algo hay que tocar «Guardar Cambios».
- Se puede imprimir o guardar como PDF. También se ve en la app.

## Invitación & Fiesta (Invitación Digital) | invitation | admin, planner
- La Invitación Digital es un servicio adicional: ningún plan la incluye.
[admin] - Se habilita por evento con «Habilitar para este evento» o en Configurar Evento. Se puede diseñar antes de habilitarla: los invitados no la ven hasta entonces.
[planner] - Si el evento no la tiene, ves una demostración y el botón «Solicitar Invitación Digital». Cuando el administrador la habilita, la configurás vos.
- «Configurar Invitación»: diseño y colores, música de entrada, Spotify, regalos y datos bancarios, código de vestimenta, foto de portada, trivia y qué secciones se muestran.
- Cada invitado recibe por WhatsApp su link único para confirmar. El link general es solo para mirar: no permite confirmar.
- Para la fiesta: canciones pedidas para el DJ, dedicatorias con fotos, pantalla para proyector («Abrir Proyector F11»), podio de la trivia y cámara en vivo desde el celular con un código QR.

## Pulseras y Acceso | bracelets | admin, planner, hostess
- Las pulseras son opcionales y se activan por evento. El pase QR sigue funcionando igual.
[admin,planner] - Se activan con «Activar pulseras de acceso». «Generar e imprimir» tiene dos tipos: lote en blanco (se asignan en la puerta) y nominales (con nombre y mesa, para los confirmados).
[admin,planner] - Si después se suman confirmados, se vuelve a generar y crea solo las que faltan. Se imprimen en A4 horizontal, o se descarga un CSV para la imprenta.
[hostess] - Si dice que el evento no usa pulseras, la organizadora todavía no las activó: registrá los ingresos con el pase QR desde la app.
- «Escáner de puerta»: se escanea el pase del invitado, aparece su grupo, y después se escanea la pulsera que se le entrega a cada persona. Escanear una pulsera ya entregada valida la entrada o el reingreso.
- Si el invitado no tiene el pase, se lo busca por nombre.
- En «Todas las pulseras»: «Anular» si se perdió o se dañó (no vuelve a servir) y «Desvincular» si se entregó a otra persona. El ingreso ya registrado no se deshace.

## Anfitrionas | hostesses | admin, planner
- Son las personas de la puerta. Con «Nueva anfitriona» se crea su usuario y contraseña, y con «Asignar eventos» se le dan sus eventos. Sin eventos asignados no ve nada.
- Entran a la web y a la app con ese usuario. Solo ven la lista y los ingresos de sus eventos.
- «Desactivar» les quita el acceso y conserva su nombre en el historial. Eliminar la borra.
- Al cambiarle la contraseña se cierra su sesión en la app.
[admin] - Al crearla, el administrador elige para qué planner trabaja.

## Aplicación (app Wedding Check) | app | admin, planner, hostess
- Es la app para Android. Se descarga desde la pantalla Aplicación, abriéndola en el celular: «Descargar APK», abrir el archivo y permitir instalar apps de esa fuente. Se entra con el mismo usuario y contraseña.
- Para actualizar, se instala la versión nueva encima: no se pierden datos.
- Recepción: escanear el QR, registrar ingresos, cambiar de mesa y dar un alta express. Los ingresos se habilitan solo el día del evento; antes es de consulta.
- Si no hay señal, los cambios quedan guardados en el celular y se envían al volver la conexión.
- El canal interno del equipo comunica a la puerta con la planner. No sale por WhatsApp.
[admin,planner] - También tiene la lista de invitados, el cronograma, los chats de WhatsApp y un radar de todos los eventos. Avisa cuando un invitado espera respuesta; con la app cerrada puede demorar 15 minutos o más.
[hostess] - Si no podés registrar un ingreso, revisá que hoy sea el día del evento y que esté elegido el evento correcto en «Info Boda».
[admin] - Desde esta pantalla el administrador publica una versión nueva: elige el archivo APK, escribe la versión y las novedades.

## Qué se le puede preguntar a WeddingBot | - | admin, planner, hostess
- Cómo se usa cada pantalla, y datos del evento elegido en «Evento Activo»: cuántos confirmaron, cuántas personas son, restricciones alimentarias, ingresos en la puerta, pulseras, fecha, lugar y plazo para confirmar.
[admin,planner] - También: invitaciones sin enviar y avance del envío, mesas con lugar y personas sin mesa, mensajes que esperan respuesta, cupo del plan, y canciones y dedicatorias.
[admin] - Solo el administrador: pedidos de plan y contratos pendientes, y los números de Casita (facturado, cobrado, saldos y próximos eventos).
- Los datos son del momento en que se pregunta y salen de las mismas cuentas que las pantallas. WeddingBot solo consulta: no cambia ni envía nada.
- No busca a una persona en particular: para eso está el buscador de la lista de invitados.

## Planes y cupo de invitados | plan_request | admin, planner
- El cupo se cuenta por invitaciones registradas, no por personas. Plan Inicial: 100. Medio: 150. Pro: 180. Premium: 300. Personalizado: la cantidad que se defina.
- «Solicitar Cambio de Plan», abajo en el menú, le manda el pedido al administrador por WhatsApp.
[admin] - Los pedidos se aprueban o rechazan en Planners & Planes, en la bandeja de aprobaciones. A la planner le llega el aviso por WhatsApp. Ahí también está «Ajustar Plan», para cambiarlo sin que haya un pedido.
- WeddingBot no conoce los precios de los planes.

## Crear un evento | create_event | admin
- Botón «Crear Evento», abajo en el menú. Se elige la planner, el tipo, los nombres, la fecha, la ubicación, el plan y el plazo para confirmar.
- La planner tiene que existir antes: se crea en Planners & Planes.
- «Auto-marcar No Asistirá»: al vencer el plazo, los pendientes pasan a rechazados. No se aplica con invitación digital externa ni cuando el bot solo recibe la cédula.

## Configurar Evento | event_settings | admin
- Está abajo en el menú y configura el evento activo: datos, planner, fecha límite, recordatorios, ubicación, imagen de la invitación, canal de WhatsApp y plantillas de mensaje.
- «Qué pregunta el chatbot de WhatsApp»: restricciones alimentarias, cédula, o que el bot solo reciba la cédula. Si se desmarca una pregunta, el bot deja de hacerla también a los que ya estaban en ese paso.
- «Qué se pide en la página de confirmación»: cédula y nombres de los acompañantes.
- «Ya tiene una invitación digital externa»: para eventos con una invitación hecha en otro lado. Se carga el link, el bot lo recuerda y pide solo los datos marcados. Quien manda el dato o responde que va queda confirmado.
- Canal de WhatsApp: Automático (el bot hasta su cupo diario y el resto por el WhatsApp oficial), solo el bot, o solo el oficial (Meta cobra esos mensajes).
- Plantillas: una para 1 persona y otra para 2 o más. Las palabras entre llaves, como {nombre}, {pareja}, {lugar}, {lugares} y {link}, se reemplazan solas.
- Siempre hay que tocar «Guardar Cambios».

## Planners & Planes | planners | admin
- Muestra a las wedding planners con sus eventos y cupos. «Nueva Wedding Planner» crea el usuario y, si tiene teléfono, le manda sus datos de acceso por WhatsApp.
- El número rojo del menú son los pedidos de plan o de Invitación Digital sin responder.
- En «Directorio de Cuentas» se editan usuarios y contraseñas, y se crean otros administradores.

## Eventos & Asignaciones | events_admin | admin
- Lista todos los eventos: editar, cambiar la planner, habilitar o deshabilitar, eliminar, y gestionar el contrato.
- Deshabilitar un evento lo deja en solo lectura y corta los envíos de WhatsApp.
- Contrato: se sube el archivo firmado, o se marca «Enviado al cliente» o «No requiere». Mientras falte, el sistema se lo recuerda a los administradores por WhatsApp. El número rojo del menú son los eventos sin contrato firmado.

## Tipos de Eventos | event_types | admin
- Son las categorías que aparecen al crear un evento (boda, 15 años, etc.). Se pueden crear, editar y desactivar. Un tipo inactivo no aparece en el selector.

## Casita Quinta: Resumen | casita_dashboard | admin
- Casita es la administración del salón y es independiente de los eventos de confirmaciones. El resumen muestra facturado, cobrado, saldo pendiente, próximos eventos, cobros pendientes y los menús y servicios más vendidos.

## Casita: Registro de eventos y presupuestos | casita_events | admin
- «Nuevo registro» crea el evento con cliente, fecha, horario, menú y las líneas del presupuesto (detalle, precio, cantidad). Los precios se sugieren desde la Lista de precios.
- Primero se guarda. Después se pueden cargar pagos y descargar el presupuesto o el recibo en PDF.
- Se filtra por año, próximos o realizados, estado de pago, wedding planner y contrato.

## Casita: Clientes | casita_clients | admin
- Muestra los datos de contacto y todos los eventos de cada cliente, con lo facturado, cobrado y el saldo.
- «Posibles duplicados» muestra nombres parecidos. «Unir» junta dos fichas del mismo cliente.

## Casita: Pagos | casita_payments | admin
- Se elige el evento y se registra el cobro con fecha, motivo y monto. El historial se filtra por la fecha del pago.

## Casita: Garantías | casita_guarantees | admin
- Registra las garantías y señas cobradas, y las devoluciones, por evento.

## Casita: Pérdidas y bebidas | casita_losses | admin
- Es la liquidación después del evento. Se cargan pérdidas, agregados y bebidas sobrantes. El sistema los compara con la garantía y dice si el cliente debe o si hay que devolverle.
- Hay que guardar antes de imprimir.

## Casita: Lista de precios | casita_catalog | admin
- Son los precios que se proponen en los presupuestos nuevos. Cambiarlos no modifica los presupuestos ya guardados. También están los menús y las pérdidas habituales.

## Casita: Importar Excel | casita_import | admin
- Carga el historial desde la planilla de registros. Muestra una vista previa antes de importar. Los eventos que ya existen (misma fecha y cliente) no se cargan de nuevo.

## Problemas frecuentes | - | admin, planner
- «No sale ningún mensaje»: mirar el progreso arriba de la lista. Puede estar en pausa, haber llegado al límite del día o tener el procesador detenido. También revisar que el evento esté activo.
- «El invitado no recibió la invitación»: buscarlo en la lista y ver si figura «Sin enviar», y si su teléfono está bien escrito.
- «No me deja modificar nada»: el evento está finalizado, inactivo o su fecha ya pasó.
- «No veo un botón»: varios aparecen solo cuando hacen falta (por ejemplo «Recordar» y «Correcciones») o dependen del rol.
- «Un pendiente apareció como rechazado»: venció el plazo para confirmar y el evento tiene activada la cancelación automática. Se puede volver a cambiar en la columna Asistencia.
