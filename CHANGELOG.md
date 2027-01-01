## [2.16.56] — 2027-01-02

### Corregido

- **Correcciones del banco Convoca 2027 (#94–#126) y panel: pagos demo fuera de ingresos y recibos**

## [2.16.55] — 2026-12-22

### Corregido

- **H-021** — La pagina OK acepta el retorno firmado de otro pago y desbloquea el token de un pago pendiente ajeno
- **H-022** — Guardar la pestana Correos desactiva email_confirmation y la pestana General no puede activarlo
- **H-080** — El formulario manual pide 'Email para el recibo' pero nunca lo guarda como payer_email; no se envia recibo ni confirmacion
- **H-083** — Los formularios de enlace y donativo no muestran informacion de privacidad; solo el formulario manual la pinta
- **H-084** — El PDF suma como cobrado el importe completo de pagos parcialmente devueltos y no usa el email del pagador
- **H-085** — El plugin no tiene autoloader de reserva y .distignore excluye vendor/: un paquete sin vendor muere en plugins_loaded
- **H-087** — El diagnostico ignora las constantes de wp-config y da por no configurada una clave o FUC que si funcionan

## [2.16.54] — 2026-12-12

### Cambiado

- **Desinstalacion completa: huella del sitio y prueba**
- Se quedaban convoca_gateway_site_fingerprint y convoca_gateway_trial_start.

## [2.16.53] — 2026-12-12

### Cambiado

- **Medir el WordPress del lock en phpstan y dos borrados con id comprobado**
- PHPStan resolvia stubs con highest y medía otro WordPress que el del desarrollo.

## [2.16.52] — 2026-12-12

### Cambiado

- **El aviso de pagos pendientes responde fuera del panel de admin**
- El filtro se registraba dentro de is_admin() y no llegaba cuando el panel se pinta desde otra entrada.

## [2.16.51] — 2026-12-12

### Cambiado

- **Los pagos pendientes llegan al panel de control**
- core#150: el contador reutiliza la consulta del listado, incluida la exclusion de enlaces de pago.

## [2.16.50] — 2026-12-11

### Corregido

- **El diagnóstico ya no da por bueno un FUC que no puede cobrar** (gateway#93). En modo Prueba Redsys
  solo atiende a los comercios habilitados en su sandbox: con un FUC de producción devuelve «Pantalla de
  excepción» (importe 0,00, comercio y terminal vacíos) y el panel decía «FUC: … (válido)» mirando solo
  los nueve dígitos.
  - En **Prueba** con un FUC que no es el comercio público (`999008881`, terminal `1`) → advertencia con
    la salida: usar un comercio habilitado en el sandbox o pasar a Producción.
  - En **Prueba** con el comercio público pero clave que no es la de pruebas → advertencia de firma.
  - Con comercio y clave de pruebas → «configuración de pruebas completa».
  - En **Producción** con el comercio de pruebas → advertencia de que no se cobra.
- **Ayuda de los campos**: FUC y terminal explican qué corresponde a cada entorno y qué pasa si se
  mezclan (`Redsys_Client::FUC_PRUEBAS` / `CLAVE_PRUEBAS` / `TERMINAL_PRUEBAS` como fuente única).

### Pruebas

- `DiagnosticoFucPruebasTest`: FUC de producción en modo prueba avisa, comercio público con su clave es
  correcto, producción con FUC real sigue en verde y el comercio de pruebas en producción avisa.

## [2.16.49] — 2026-12-11

### Corregido

- **Las tarjetas de método de pago se leen en modo oscuro** (gateway#91): fijaban `background:#fafafa` y
  `color:#333 !important`, así que en `.dark-mode` eran dos recuadros blancos flotando y el
  `!important` impedía corregirlo desde el tema. Ahora los colores salen de variables con respaldo
  (`--conv-card-bg`, `--conv-card-text`, `--conv-card-border`) y hay bloque `.dark-mode` con fondo
  oscuro, borde visible y texto claro; el hover también cambia en oscuro. En claro, igual que antes.

### Pruebas

- `TarjetasModoOscuroTest`: sin `!important`, variables con respaldo y bloque oscuro completo.

## [2.16.48] — 2026-12-11

### Corregido

- **El widget «Pagos sin terminar» ya no pinta enlaces vacíos** (gateway#92): `pago` no es un CPT
  público, así que `get_edit_post_link()` devuelve vacío y cada fila salía con `<a href="">`, que
  recargaba el escritorio. Ahora, sin enlace de WordPress, se usa el detalle del producto
  (`admin.php?page=conv-gateway-payments-detail&id=N`); si tampoco hubiera id, el nombre va como texto.

### Pruebas

- `WidgetPendientesEnlacesTest`: respaldo al detalle y texto (no `<a>`) cuando no hay enlace.

## [2.16.47] — 2026-12-07

### Traducciones

- **Catálogo gettext al día.** El `.pot` se regenera con `wp i18n make-pot` contra la versión
  actual: las cadenas nuevas existen para quien traduce y las referencias apuntan a ficheros que
  están en el repositorio.

## [2.16.46] — 2026-12-06

### Corregido

- **El diagnóstico reconoce una clave de test aunque esté cifrada (#88).** Comparaba el valor
  **guardado** (`enc:…`) contra la lista de claves de test, así que nunca casaba: una clave de pruebas
  en producción pasaba como buena. Se compara la guardada descifrada y la efectiva —la constante del
  `wp-config` puede mandar sobre la opción—.
- **El panel de pendientes cuenta lo que hay (#89).** Pedía cincuenta pagos y contaba esos cincuenta:
  decía «hay 50» con doscientos esperando. Ahora cuenta aparte de la lista que pinta, y por encima de
  quinientos avisa con un «+» en vez de dar un total exacto que no es.
- **El puente con el núcleo comprueba el tipo de post (#87).** El lector y el recibo recibían un ID de
  fuera y le construían una ficha de cobro a lo que fuera: una entrada, una página. Ahora exigen
  `pago` y, si no lo es, respetan lo que ya hubiera leído el otro backend.
- **La respuesta REST del cobro por token se coteja con lo pedido (#90).** Una respuesta bien firmada
  puede ser de **otra** operación: la firma acredita que viene de Redsys, no que sea la nuestra. Se
  comprueba pedido e importe antes de creérsela.

### Pruebas

7 casos nuevos, incluidos los tres que necesitaban una respuesta HTTP simulada (el arnés ahora puede
inyectar una). 690 pruebas, 1773 aserciones.

### Calidad

La línea base de PHPMD sube de **90 a 93** con la justificación escrita en `.quality/baseline.json`:
las validaciones de importe, moneda, comercio y terminal, y el candado de licencia en todas las vías
de cobro, añaden ramas que antes no existían. El aviso mide tamaño, no corrección; lo que sube aquí es
el código que impide perder dinero. El refactor de `process_notification` y `handle_proof_upload`
queda apuntado para bajarlo.

## [2.16.45] — 2026-12-06

### Corregido

- **El «Total» del PDF es lo cobrado, no todo lo que hay en la tabla (#82).** Sumaba todos los
  estados y también las plantillas de enlace: un informe con dos pagos pendientes y una plantilla
  decía que había entrado dinero que nunca se cobró. Ahora suma solo lo cobrado (importe menos
  devuelto de los pagos `paid` y `partially_refunded`) y el rótulo lo dice: «registros · cobrados ·
  Cobrado».
- **El recuento de cobros del listado va en una sola consulta (#83).** Se pedía enlace por enlace:
  veinte filas, veinte consultas y veinte listas completas de posts que solo se contaban.
- **`token_de_socio` compara texto con texto (#84).** `meta_value` es texto y se comparaba con `%d`:
  MySQL convertía la columna y podía casar de más.
- **El widget no mezcla zonas ni filtra por fecha de creación (#85).** Los cortes se calculaban en UTC
  y se comparaban con fechas en hora del sitio, y se filtraba por `post_date` (cuándo se creó el pago)
  en vez de por `_convoca_paid_at` (cuándo se cobró): un pago creado el 30 y cobrado el 2 contaba en
  el mes anterior.
- **La caducidad de un enlace no se vuelve «nunca» por una fecha mal escrita (#86).** `strtotime()`
  devolvía `false`, que como entero es 0, y 0 significa «no caduca». Ahora una fecha ilegible se
  rechaza con aviso y la caducidad se calcula al final del día **en la zona del sitio**, no en UTC.

### Pruebas

11 casos nuevos: la caducidad con fecha buena, ilegible, «nunca» y vacía; el SQL del token; el lote
del recuento (sin consulta si no hay enlaces, y una sola si los hay); y el importe cobrado por estado.
683 pruebas, 1760 aserciones.

## [2.16.44] — 2026-12-06

### Corregido

- **La notificación y el retorno validan lo mismo (#78).** El retorno no miraba la moneda: el mismo
  aviso se aceptaba por una vía y se rechazaba por la otra. Ahora hay una sola puerta
  (`validar_cobro()`) para importe, moneda, comercio y terminal, y la usan los dos caminos. El terminal
  se comprueba cuando viene, porque no todas las versiones del TPV lo mandan en el retorno.
- **Sin clave configurada ya no se avisa de clave corrupta (#81).** Una instalación a medias se
  marcaba como avería y escribía un error que no existía. Solo se marca la reentrada cuando falla el
  descifrado de un valor `enc:` de verdad.
- **La clave se descifra una vez por petición (#80).** `secret_key()` se llama varias veces en cada
  render y cada llamada repetía el `openssl_decrypt` y el aviso de error. El resultado se cachea por
  valor guardado, así que cambiar la clave invalida la caché sola.
- **Un IBAN o una clave que no valen no se guardan (#79).** El aviso salía, pero el valor malo se
  publicaba igualmente en la página de transferencia. Ahora se conserva el anterior y el IBAN se
  valida con el dígito de control **mod-97**, no solo de forma: una cuenta inventada tiene la misma
  pinta que una buena.

### Pruebas

17 casos nuevos entre los cuatro: mod-97 con IBAN españoles y británicos, un IBAN malo conserva el
anterior, uno bueno se guarda, la clave corta conserva la anterior; sin clave no se marca nada, el
descifrado fallido avisa una sola vez y el bueno se reutiliza; y el retorno rechaza moneda, comercio,
terminal e importe distintos. 674 pruebas, 1740 aserciones.

## [2.16.43] — 2026-12-06

### Corregido

- **El aviso de privacidad del formulario se guarda (#77).** Los campos `privacidad_texto` y
  `privacidad_url` se registraban y se pintaban en Ajustes, pero `sanitize()` no los devolvía: la
  entidad rellenaba su texto RGPD, guardaba, y el formulario de pago seguía mostrando el genérico. El
  diagnóstico avisaba de un problema que **el panel no dejaba resolver**.
- Ahora se guardan con `sanitize_textarea_field` y `esc_url_raw`. Guardar otra pestaña los conserva,
  como el resto de ajustes.

### Pruebas

4 casos nuevos: el texto se guarda con acentos y saltos de línea, el enlace se guarda, un `javascript:`
se limpia, y guardar otra pestaña conserva el aviso. El doble de `esc_url_raw` ahora descarta los
protocolos peligrosos como el real. 657 pruebas, 1700 aserciones.

## [2.16.42] — 2026-12-06

### Corregido

- **El barrido de recordatorios ya no se atasca con las plantillas (#67).** Las plantillas
  `link_payment` y los pagos sin correo viven en `pending` para siempre. `is_stuck()` los descartaba,
  pero nunca se marcaban: ocupaban los **cincuenta huecos** de cada pasada de quince minutos y
  reescribían `_convoca_reminder_error` cincuenta veces cada vez, así que no salía ni un aviso.
- La consulta ahora excluye `link_payment`, exige que haya un correo al que escribir y descarta los
  pagos ya marcados como saltados. Con cincuenta plantillas o más, el barrido vuelve a llegar a los
  pagos de verdad.
- Los descartes **definitivos** (sin correo, enlace caducado, ya avisado, no pendiente) se marcan en
  `_convoca_reminder_skipped` y no vuelven. Los **transitorios** (fallo de envío) siguen apuntándose en
  `_convoca_reminder_error` y se reintentan en la pasada siguiente.

### Pruebas

5 casos nuevos: la consulta excluye plantillas, excluye los descartes y exige correo; sin correo se
marca como descartado y no como error; un fallo de envío no se descarta. 653 pruebas, 1695 aserciones.

## [2.16.41] — 2026-12-06

### Corregido

- **El límite de peticiones ya no puede tumbar las notificaciones buenas (#68).** Se contaban **todas**
  las peticiones por IP: 31 POST basura por minuto bastaban para que Redsys recibiera 429 en los avisos
  legítimos — un DoS trivial contra el cobro. Ahora el contador va **después** de verificar la firma y
  solo suma las firmas **inválidas**: una notificación bien firmada nunca se frena.
- **Proxies de confianza explícitos.** `X-Forwarded-For` solo se lee si `REMOTE_ADDR` está en
  `convoca_gateway_trusted_proxies`; se toma la última IP de la cabecera que no sea un proxy conocido.
  Sin declarar el proxy, la cabecera se ignora como antes: confiar en ella sin más deja que cualquiera
  falsee su origen.
- **El nombre del host ya no puede admitir a todo el mundo.** Si resuelve a una dirección de loopback o
  privada, no se añade a las direcciones propias: detrás de un proxy, eso convertía el filtro de IP en
  un colador.

### Pruebas

5 casos nuevos: sin proxy declarado no se cree la cabecera, con proxy sí, con varios saltos se coge la
del cliente, 40 firmas basura no frenan una notificación válida, y las inválidas sí se frenan. 648
pruebas, 1684 aserciones.

## [2.16.40] — 2026-12-06

### Corregido

- **Un reintento tras un KO va al TPV con un pedido nuevo (#71).** Redsys no admite repetir el número de
  pedido de un intento anterior (SIS0051): «Reintentar pago» reenviaba el mismo, el TPV lo rechazaba y
  quien pagaba se quedaba **sin forma de pagar**. Ahora, si el pago está `failed`, se genera un pedido
  nuevo, el anterior queda en `_convoca_order_id_history` y el pago vuelve a `pending` para que la
  notificación del intento nuevo se procese.
- Un pago que no ha fallado conserva su pedido: el que consta en el TPV no se toca.

### Pruebas

6 casos nuevos: un pendiente conserva el pedido, tras un KO cambia y el anterior queda en el histórico,
el pago vuelve a pendiente, dos reintentos acumulan el histórico, y un cobrado no se toca. El doble de
`wp_generate_password` ahora varía en cada llamada, como el real. 643 pruebas, 1677 aserciones.

## [2.16.39] — 2026-12-06

### Corregido

- **La edición de enlaces solo toca plantillas sin cobrar (#70).** El formulario comprobaba únicamente
  que el ID fuera un pago, así que un gestor podía cambiar el importe de un pago **ya cobrado** —y con
  él los informes y la devolución pendiente— o de uno pendiente **ya enviado a Redsys**, que después se
  rechaza por `amount_mismatch` y se queda colgado.
- Ahora se exige origen `link_payment` y estado `pending`. El resto responde con un 403 que explica por
  qué: el importe tiene que coincidir con el que Redsys tiene registrado.

### Pruebas

4 casos nuevos: una plantilla sin cobrar pasa el guardia; un pago cobrado, uno devuelto y el pago de
una cuota no se editan. 637 pruebas, 1665 aserciones.

## [2.16.38] — 2026-12-06

### Corregido

- **La edición de un enlace de pago ya se guarda (#69).** El manejador estaba enganchado en el
  constructor de `Admin_Links`, y ese objeto solo se construía al pintar la pantalla (`admin_menu`).
  `admin-post.php` **no ejecuta `admin_menu`**, así que `admin_post_convoca_gateway_save_link` no tenía
  manejador: «Guardar cambios» acababa en una página en blanco sin aplicar nada, sin error.
- El enganche pasa a `Admin_Generador`, que sí se construye en `plugins_loaded`, y crea el listado en
  el momento del POST — `WP_List_Table` necesita `wp-admin` cargado y no conviene instanciarlo en todas
  las peticiones.

### Pruebas

3 casos nuevos: el generador engancha el guardado y apunta a `handle_save_link`, el listado ya no lo
engancha por su cuenta (si no, iría dos veces), y el manejador sigue existiendo. 633 pruebas, 1658
aserciones.

## [2.16.37] — 2026-12-06

### Corregido

- **La licencia se comprueba donde pasan todos los cobros (#66).** `puede_cobrar()` solo la miraba el
  formulario manual: el generador de enlaces, `Pago_Cobros` de los plugins de negocio y los donativos
  cobraban sin licencia, así que la prueba de 14 días no empezaba ni caducaba nunca. Ahora el control
  vive en `CPT_Pago::create()` y `create_link_payment()`, por donde pasan todas las vías.
- **La prueba empieza al instalar, no al abrir una página.** `registrar_uso()` se llamaba al pintar el
  formulario manual: un rastreador que visitara `/pago/` gastaba la prueba sin que nadie hubiera
  cobrado. Ahora se registra en la activación del plugin y, como red de seguridad, al crear el primer
  cobro.
- Nuevo filtro `convoca_gateway_puede_cobrar` para forzar el veredicto (instalaciones con licencia
  gestionada fuera del núcleo, pruebas).

La notificación y el retorno de Redsys **no** pasan por el candado, como estaba documentado: si la
licencia caduca a mitad de un cobro, el dinero se cobra igual y hay que registrarlo.

### Pruebas

7 casos nuevos: sin licencia y sin prueba no se crea ni pago ni enlace, borrar la fecha no reinicia la
prueba, con licencia sí, el filtro manda en ambos sentidos, el primer cobro arranca la prueba y abrir
el formulario no. 630 pruebas, 1653 aserciones.

## [2.16.36] — 2026-12-06

### Corregido

- **Los hooks de negocio se disparan después del COMMIT (#72).** Iban dentro de la transacción que
  confirma el cobro: si un hook de prioridad posterior lanzaba una excepción, se deshacía el cambio de
  estado **con Redsys ya habiendo cobrado**, y el correo que el hook ya había enviado se repetía en
  cada reintento. En el retorno síncrono, la excepción dejaba un **fatal en la página OK**.
- Ahora se confirma primero y se avisa después, tanto en la notificación como en el retorno. Un
  reintento de Redsys cae en la rama de «ya pagado» y no repite los avisos.
- Si un hook falla, se registra en `Gateway/Hooks` y se sigue: el dinero está cobrado y el fallo tiene
  que poder verse, en vez de deshacer una operación que ya ocurrió. El compromiso es no cobrar dos
  veces, no «que el hook salga siempre».

### Pruebas

4 casos nuevos: un hook que revienta no deshace el cobro y deja el error en el log, el orden real es
`COMMIT` → hook, el aviso de fallo también va después, y el retorno no revienta. 623 pruebas, 1641
aserciones.

## [2.16.35] — 2026-12-06

### Corregido

- **La cerradura del pago bloquea una fila, no un rango (#73).** `find_by_order_locked()` hacía
  `SELECT … JOIN postmeta … LIMIT 1 FOR UPDATE`: InnoDB cerraba **todas** las filas de
  `_convoca_order_id` que examinaba. Con una notificación ejecutando hooks y correo dentro de la
  transacción, las demás esperaban en cola, y también la creación de pagos que inserta ese meta (gap
  lock). Ahora se resuelve el pago **sin bloquear** y se bloquea solo su fila en `posts`.
- Si el pago desaparece entre las dos consultas, devuelve `null`: no se entrega un identificador que
  no se ha llegado a bloquear.

### Pruebas

4 casos nuevos: sin pago no se bloquea, la búsqueda no lleva `FOR UPDATE` ni `LOCK IN SHARE MODE`, el
bloqueo va contra `ID = …` y no toca `postmeta`, y la desaparición entre consultas devuelve `null`.
619 pruebas, 1631 aserciones.

## [2.16.34] — 2026-12-06

### Corregido

- **«Confirmar pago manual» solo desde un pago que espera cobro (#76).** El botón aparecía en todo lo
  que no estuviera `paid` —reembolsado, parcialmente reembolsado, fallido— y el manejador no miraba
  el estado. Pulsarlo dejaba un pago **devuelto como cobrado**, con `_convoca_refunded_cents` intacto,
  y volvía a disparar los hooks de pago completado. Un clic deshacía la contabilidad y reenviaba los
  avisos.
- Ahora solo se acepta desde `pending` o `failed`; en cualquier otro estado devuelve error y **no
  toca nada**. El botón deja de pintarse donde no procede.

### Pruebas

6 casos nuevos: desde pendiente y desde fallido sí; desde reembolsado, desde parcialmente reembolsado
y desde ya cobrado no, sin repetir los hooks ni tocar la devolución; y el botón no aparece. 615
pruebas, 1621 aserciones.

## [2.16.33] — 2026-12-06

### Corregido

- **El email del pagador ya no se cambia por GET, ni sin nonce, ni pisando el que consta (#74).** El
  campo «Email de notificación» se leía de `$_GET` y se guardaba tal cual: quien tuviera el enlace de
  pago podía redirigir el recibo de otra persona —con su nombre, NIF y dirección— a su propio correo
  antes de que pagara. Ahora solo se acepta por **POST con nonce** ligado al pago, y solo si el pago
  **no tiene ya** un email: el dato de quien paga no se sobrescribe.
- El formulario de pago imprime ese nonce siempre; antes solo lo llevaba cuando era plantilla.

### Pruebas

6 casos nuevos: por GET no se guarda, por POST sin nonce tampoco, con nonce inválido tampoco, con
nonce válido sí, un email existente no se pisa, y el formulario lleva su campo de nonce. 609 pruebas,
1608 aserciones.

## [2.16.32] — 2026-12-06

### Corregido

- **El formulario firma con la misma versión que envía y que se exige al volver (#75).** Se firmaba
  siempre en V1 y se enviaba la constante V1, mientras la verificación exigía la versión
  **configurada**: con `HMAC_SHA512_V2` puesto, Redsys cobraba y el plugin rechazaba la notificación,
  así que **no se confirmaba ningún pago**.
- **`HMAC_SHA256_V2` desaparece.** No es una versión de Redsys: las únicas son `HMAC_SHA256_V1` y
  `HMAC_SHA512_V2`. El método `sign_v2()` que la implementaba (3DES sustituido por HMAC en la
  derivación, sin documentar) se retira, y cualquier valor desconocido cae a V1.
- La verificación usa `sign_sha512_v2()` para V2, que es el esquema documentado.

### Pruebas

4 casos nuevos: las dos versiones válidas, la inventada que cae a V1, el formulario que envía la
versión configurada, y la ida y vuelta completa (notificación en V2 y en V1 se validan). 603 pruebas,
1602 aserciones.

## [2.16.31] — 2026-11-28

### Corregido

- El widget escucha el nombre **vigente** `convoca_gateway_payment_completed` y deja el retirado
  `convoca_payment_completed`. La corrección anterior había elegido el nombre equivocado.

## [2.16.30] — 2026-11-28

### Corregido

- El widget del panel deja de escuchar el hook deprecado `convoca_gateway_payment_completed`;
  invalida la caché con `convoca_payment_completed`. La batería de salud ya no marca el fallo.

## [2.16.29] — 2026-11-27

### Corregido

- **Devoluciones idempotentes ante solicitudes solapadas (#18).** Cerrojo `convoca_refund_<pago>`
  antes de comprobar saldo y de llamar al TPV; la segunda solicitud devuelve `cents: 0` sin cargo
  y el acumulado nunca supera el importe cobrado.

## [2.16.28] — 2026-11-27

### Corregido

- **Notificación y retorno comparten cerradura (#20).** El retorno síncrono abre transacción y bloquea
  la misma fila (`FOR UPDATE`) que la notificación; si ambas coinciden, solo una confirma y dispara
  el hook. Una prueba recorre las dos entradas sobre el mismo cobro.

## [2.16.27] — 2026-11-27

### Corregido

- **El resumen resta lo devuelto, no el pago entero (#21).** Un cobro de 100 € con 30 € devueltos
  aporta 70 € al total y a la gráfica; cobrar o devolver invalida la caché al momento.

## [2.16.26] — 2026-11-27

### Corregido

- **Ver pagos ya no permite mover dinero (#22).** Devolución, pago manual y donativo exigen
  `convoca_manage_payments` o administrador; con solo `convoca_view_payments` no se pintan los
  formularios y un POST directo devuelve 403.

## [2.16.25] — 2026-11-27

### Corregido

- **La devolución solo se inicia por POST y dice el importe (#23).** El listado deja el enlace GET
  y usa un formulario con nonce; la ficha dice «Devolver X € por el TPV» y la confirmación incluye
  el importe pendiente.

## [2.16.24] — 2026-11-27

### Corregido

- **El export de tesorería ya no se corta y concilia (#24).** Recorre todos los lotes, admite rango
  desde/hasta, añade importe devuelto, recibo y NIF, y usa el email del pagador en cualquier origen.

## [2.16.23] — 2026-11-27

### Corregido

- **Curso y reembolso parcial tienen etiqueta y filtro (#25).** `courses` y `partially_refunded`
  aparecen traducidos en panel y CSV, y en los desplegables de estado y origen.

## [2.16.22] — 2026-11-27

### Corregido

- **Retirados los ajustes de recurrencia sin consumidor (#26).** No había ningún código que
  aplicara periodicidad, máximo de cobros ni gracia; se quitan de la pantalla y del guardado, y se
  limpian las claves antiguas al entrar en Configuración.

## [2.16.21] — 2026-11-27

### Corregido

- **El recordatorio solo se marca si el correo sale (#27).** Si no hay correo o falla el mailer,
  queda `_convoca_reminder_error` con el motivo y el siguiente barrido reintenta, sin quemar el aviso.

## [2.16.20] — 2026-11-27

### Corregido

- **La página de éxito no promete un correo que no se envía (#28).** `will_send_confirmation()` reúne
  las condiciones reales (aviso, donativo, recibo PRO y correo); el texto cambia según el resultado.

## [2.16.19] — 2026-11-27

### Corregido

- **Desinstalar conserva el historial económico (#29).** Los pagos y recibos se mantienen por
  defecto; solo se borran con `CONVOCA_GATEWAY_DELETE_PAYMENTS_ON_UNINSTALL` o la opción expresa.
  Aviso en Plugins con lo que se conserva y lo que se borra.

## [2.16.18] — 2026-11-27

### Corregido

- **Los avisos de caducidad recorren todos los lotes de verdad (#30).** La primera versión paginaba
  mientras escribía la marca de enviado y la demo dio 100 de 150; ahora se recogen todos los IDs
  antes de enviar y después se marcan, sin saltar lotes.

## [2.16.17] — 2026-11-27

### Corregido

- **Los avisos de caducidad ya no se cortan en 100 pagos (#30).** El cron recorre todos los lotes
  de la ventana; la marca `_convoca_expiry_notice_sent` evita repetir el aviso en la pasada siguiente.

## [2.16.16] — 2026-11-27

### Corregido

- **Una fecha de caducidad inválida ya no crea un enlace eterno (#31).** El generador valida
  `Y-m-d` real, rechaza fechas imposibles con un aviso y solo `never` deja el enlace sin caducidad;
  el vacío mantiene los 7 días por defecto.

## [2.16.15] — 2026-11-27

### Corregido

- **Limpieza de la ruta de pago (#32).** Fuera la variable de transacción sin uso, el parámetro de
  caducidad que se aceptaba y se ignoraba (`build_payment_url`/`url_de_pago`) y el constructor
  `build_payment_link()` con su opción inexistente. Sin cambio de comportamiento; desaparece el
  único test omitido del gateway.

## [2.16.14] — 2026-11-27

### Corregido

- **El README declara la versión y el PHP reales (#34).** Versión 2.16.14 y PHP 8.2+, con
  `bin/comprobar-readme.sh` en CI y una prueba que falla si divergen.

## [2.16.13] — 2026-11-27

### Corregido

- **La sal persistente se crea con `add_option()` atómico (#33).** Dos primeras peticiones
  simultáneas ya no pueden sobrescribirse: una gana y la otra lee el mismo valor; los enlaces de
  ambas validan.

## [2.16.12] — 2026-11-27

### Corregido

- **La secuencia de recibos se reserva con `GET_LOCK` (#19).** El incremento atómico anterior no
  fijaba `LAST_INSERT_ID` en la inserción (demo: 65585,2); con cerrojo de MySQL las dos peticiones
  se serializan y devuelven 1 y 2.

## [2.16.11] — 2026-11-27

### Corregido

- **La numeración anual de recibos se reserva de forma atómica (#19).** El contador se incrementa
  en la propia fila de `wp_options` con `LAST_INSERT_ID`, sin leer-modificar-escribir; dos cobros
  simultáneos reciben números distintos y consecutivos.

## [2.16.10] — 2026-11-12

### Cambiado

- **catalogo en_US al dia**
- Dos cadenas que faltaban en el catalogo ingles.

## [2.16.9] — 2026-11-08

### Corregido

- **el recibo usa el acento del sitio** (#16): `Receipt_View` clavaba `#ff8700` en el titular, el filete
  legal y el botón. Ahora lee `Site_Settings::color( 'acento' )`, con el neutro como respaldo.
- Los avisos de «nunca» pasan del verde propio (`#2d5a27`) al verde de WordPress (`#00a32a`).

Prueba nueva: el PHP del plugin no puede contener un color de la paleta de un cliente.

## [2.16.8] — 2026-11-08

### Cambiado

- **el CSS deja de depender de la paleta del tema**: La hoja del pago usa tokens neutros en vez de **7 presets** y **5 colores** de un cliente. La tarjeta mantiene su propio ámbito y su contraste medido. Los plugins usan tokens `--conv-*` con valor
  neutro y el tema de Convoca los rellena con su paleta, así que su aspecto no cambia. Prueba nueva
  (`CssTokensTest`) que falla si vuelven los presets o un color de cliente.

## [2.16.7] — 2026-11-05

### Cambiado

- El importe se pide con `placeholder` «0,00» (coma decimal) e `inputmode` decimal, que en móvil abre el
  teclado numérico.
- La nota del candado sangra en la segunda línea con el texto, no con el emoji.

## [2.16.6] — 2026-11-05

### Corregido

- **La pantalla de pago manual no cargaba la hoja de estilos del plugin.** Era la causa del «todo
  amontonado»: el formulario de tarjeta y Bizum salía con los estilos del tema y sin los suyos. Ahora se
  encola `convoca-gateway` al pintar el formulario.

### Pruebas

- Una prueba vigila que el formulario manual encola la hoja de estilos: si vuelve a faltar, se ve en el
  CI, no en producción.

## [2.16.5] — 2026-11-05

### Cambiado

- **El formulario de pago manual (tarjeta y Bizum) ya no sale amontonado**: una sola columna, etiqueta
  encima y campo a todo el ancho, con el mismo ritmo vertical en los tres campos. Antes no tenía estilos
  propios y heredaba los del tema, con anchos y separaciones distintos.

- **El botón va por encima del aviso de privacidad**, en tarjeta y en Bizum. El aviso sigue dentro del
  formulario y visible —no se pliega—, ahora como bloque de letra pequeña con su título y su enlace a la
  política.

### Pruebas

- La prueba del aviso deja de exigir que vaya antes del botón (era una decisión de diseño, no una
  obligación legal) y pasa a vigilar que siga dentro del formulario, con su enlace y sin plegarse; se
  añade una que comprueba el orden en tarjeta y en Bizum.

## [2.16.4] — 2026-11-02

### Cambiado

- **las operaciones de cobro salen a `Pago_Cobros`**: crear el pago, renovarlo, aplicar el resultado
  del TPV, el token del socio, la emisión desde un enlace y las tres URLs firmadas. Eran ocho
  funciones estáticas que no tocaban la pantalla y vivían mezcladas con las 45 del manejador de página.
  `Payment_Handler` conserva su API pública como delegado, porque `convoca_gateway_create_payment()`
  y otros plugins la llaman: **la URL firmada sale idéntica byte a byte** (comprobada en el sitio con
  un token y una caducidad fijos, antes y después).
- La sal de la pasarela viaja con los cobros. Sigue siendo su propia opción, distinta de la del
  ecosistema.
- `Payment_Handler`: **2.020 → 1.730 líneas** (los delegados llevan su docblock).

## [2.16.3] — 2026-11-02

### Cambiado

- **suelo de PHP a 8.2**: Core lo exige desde 2.3.55 (la librería de QR que ahora comparte pide 8.2). Declararlo evita prometer una versión en la que el plugin no puede funcionar.

## [2.16.2] — 2026-11-01

### Cambiado

- **el formulario de donativo a Payment_Views**

## [2.16.1] — 2026-10-29

### Cambiado

- **boton de devolucion en el panel**

## [2.16.0] — 2026-10-29

### Cambiado

- **devoluciones por Redsys y datos fiscales en el recibo**

## [2.15.0] — 2026-10-28

### Añadido

- **filtro `convoca_gateway_settings_locked`**: cuando un sitio lo pone a `true`, los datos del TPV
  (comercio, terminal, clave secreta, comercio de Bizum y entorno) salen deshabilitados en el panel y
  **no se pueden sobrescribir al guardar**. El resto de ajustes sigue editable.
- Aviso en la pantalla de ajustes explicando que esos datos están fijados.

### Por qué

Una demo pública con las claves del TPV cargadas necesita que nadie pueda cambiar el comercio ni saltar
a `production`: el visitante acabaría en un cobro real que no existe. El candado es del sitio, no del
plugin: una instalación normal no nota nada.

## [2.14.0] — 2026-10-28

### Añadido

- **el cobro pasa a ser de pago**, con **prueba de 14 días**. Se cuenta desde el primer pago que se
  crea, no desde que se instala el plugin.
- Aviso en el panel a falta de tres días y aviso bloqueante al terminar, con enlace a la licencia.

### Importante

- La **notificación de Redsys** y las **páginas OK/KO** quedan **fuera** del candado a propósito: son el
  retorno del banco. Un pago lanzado antes de que caduque la licencia se cobra y se registra igual.
- Los pagos ya creados se pueden consultar, exportar y completar sin licencia.
- Reinstalar no reinicia la prueba: además de la fecha se guarda una huella del sitio.

## [2.13.23] — 2026-10-26

### Cambiado

- **importes y cache de ajustes**
- El importe de un pago deja de reventar cuando la meta llega como cadena.
- La cache de ajustes se puede soltar entre pruebas.

## [2.13.22] — 2026-10-21

### Añadido

- **El formulario de pago informa del tratamiento de datos**, antes del botón: responsable, finalidad, base
  jurídica, destinatarios y derechos, con enlace a la política de privacidad. Es el deber de información del
  art. 13 RGPD, en el momento de recoger los datos.
- **El texto y el enlace son de cada instalación** (Gateway → Privacidad). Por defecto se usa un texto con el
  nombre del sitio y la página de privacidad de WordPress; si no se ha configurado, **el diagnóstico avisa**:
  un texto genérico cumple el expediente, pero el responsable del tratamiento es de cada entidad.

### Por qué no hay casilla de «acepto»

- El pago se apoya en la **ejecución de un contrato** (art. 6.1.b RGPD), no en el consentimiento. Una casilla
  de «he leído y acepto la política de privacidad» no añade base jurídica y la AEPD la ha señalado como el
  patrón que sustituye la información por finalidad: la política no se acepta, se informa. Donde sí hace falta
  casilla es para lo que el contrato no cubre (boletín, cesión a terceros no necesarios): ahí va aparte,
  opcional y sin premarcar.

## [2.13.21] — 2026-10-21

### Añadido

- **Se registra como backend de cobros de `Core\Payments`** por los filtros `convoca_payment_backend`,
  `convoca_payment_reader` y `convoca_payment_receipt`: el núcleo ya no nombra sus clases, y el día que
  haya otra pasarela se sustituye sin tocarlo.
- **Aporta su diagnóstico** al núcleo por el filtro `convoca_system_checks`.

## [2.13.20] — 2026-10-20

### Cambiado

- **El CSS del front sale de siete bloques `<style>` a una hoja.** Estaba repartido en
  `includes/Payment_Handler.php`, uno por vista (formulario de enlace, tarjetas de método, donación,
  transferencia, selector de método, pago correcto y pago fallido): 44 selectores impresos en el
  cuerpo de cada página, sin caché y sin un sitio donde mirarlos. Ahora viven en
  `assets/css/gateway.css`, registrada con dependencia de `convoca-core`.
- **Las dos vistas que compartían nombres de clase ya no se pisan.** El formulario de enlace y el
  selector de método definían `.conv-payment-wrapper`, `.conv-payment-summary`, `.conv-amount` y
  `.conv-desc` con valores distintos; al juntar las hojas, la tarjeta de 600 px se habría quedado en
  480 px sin fondo. El selector de método lleva el modificador `conv-payment-wrapper--compacto` y sus
  reglas van acotadas a él. El bloque de «pago correcto» y el de «pago fallido» eran idénticos: va una
  vez.
- **La pantalla del generador encolaba `convoca-common.css` dos veces** (handle `convoca-common-admin`
  y el `convoca-core` del núcleo). Fuera el duplicado.
- «Convoca Common» → «Convoca Core» en textos y catálogos.

## [2.13.19] — 2026-10-20

### Añadido
- Origen de pago `courses` y filtro `convoca_gateway_valid_origins`: la lista de orígenes estaba
  cerrada a `enroll` y `members`, así que cualquier módulo nuevo que quisiera cobrar recibía
  `invalid_origin` sin salida. Ahora el módulo que cobra añade su origen por filtro.

## [2.13.18] — 2026-10-16

### Arreglado
- **El método elegido viaja en el enlace de pago (issue #9).** Quien elegía «Transferencia bancaria» en el alta
  aterrizaba en `/pago/?convoca_gateway_pago=…&convoca_gateway_key=…` —**sin el método**—, así que la página caía al
  selector genérico y le ofrecía tarjeta y Bizum; con el IBAN sin configurar no veía ni la transferencia ni una
  explicación: el camino moría ahí y el dato había que darlo a mano por WhatsApp. El alta **ya** pasaba el método al
  crear el pago; lo que faltaba era que la URL lo llevara. Con eso la página entra por las instrucciones de
  transferencia que ya existían (IBAN, beneficiario, concepto) —o por el aviso de que falta el IBAN— y el
  justificante se puede subir ahí mismo. El método «any» de un enlace de donación se queda sin parámetro: ahí elige
  quien paga.
- **Doble de `add_query_arg()` del arnés de pruebas, arreglado**: solo entendía la forma de dos argumentos y con la
  de tres (que usa medio plugin) devolvía el **valor** en lugar de la URL. Se destapó al estrenar este arreglo.

## [2.13.14] — 2026-10-15

## [2.13.15] — 2026-10-15

### Cambiado
- **La pantalla de ajustes usa el andamiaje del núcleo (issue convoca-core#16).** `Admin_Settings` suelta su
  constructor con los cinco `add_action` y sus dos `add_submenu_page` (la página visible y la oculta del detalle) y
  pasa a `Convoca\Core\Admin\Pantalla_Admin`. Los ganchos, las capacidades y la prioridad no cambian.
- **Contrato `AndamiajeAdminTest`** (probado en negativo): la pantalla declarada tiene que usar el andamiaje y no
  declarar constructor propio.
- El ignore de PHPStan de `add_submenu_page( null )` se retira: la llamada vive ya en el andamiaje del núcleo y el
  ignore dejó de casar (un ignore que no casa es un error).

### Corregido
- **El exportador de pagos escapaba las fórmulas con una regla propia y más corta (issue convoca-core#16).**
  Tenía la protección escrita a mano —`=`, `+`, `-`, `@`— en vez del ayudante del ecosistema, y **le faltaban
  el tabulador, el retorno de carro y el punto y coma**: justo el separador que usa el CSV que genera. `enroll`
  y `members` ya usaban `Core\Utils::escape_csv_field()`; la pasarela era el único que decidía por su cuenta
  qué es peligroso. Ahora escapa con el mismo ayudante, así que las tres partes aplican la misma regla.

### Añadido
- Contrato (`tests/Unit/EscapadoDelCsvTest.php`) que impide que vuelva a haber aquí una segunda
  implementación de la regla. **Probado en negativo**: contra el fichero anterior caen las dos aserciones.

## [2.13.13] — 2026-10-15

### Cambiado
- **`Payment_Handler::get_payment_link()` se llama `build_payment_url()` (issue convoca-core#16).** El nombre no
  decía lo que hace y era **el mismo** que `Core\Utils::get_payment_link()`, que hace lo contrario: aquella crea
  el pago, esta construye la URL de uno que ya existe. Dentro de la pasarela había nueve llamadas al nombre
  viejo en cuatro ficheros; ahora llaman al nuevo, y `get_payment_link()` queda como **alias de compatibilidad**
  que delega (lo llaman también members, enroll y cualquier integración publicada: se cambia el nombre, no el
  comportamiento).
  - **La URL que genera es la misma byte a byte.** Verificado contra la URL firmada de pagos reales de la demo,
    antes y después del cambio: misma cadena, carácter a carácter.
  - Contrato con prueba, en positivo y en negativo: `build_payment_url()` es el nombre declarado, el alias
    delega, y **no queda ninguna llamada interna al nombre viejo** (la aserción cae contra la versión anterior,
    que tenía ocho).

## [2.13.12] — 2026-10-15

### Cambiado
- **La sal de firma de la pasarela se llama `get_payment_salt()` (issue convoca-core#16).** Se llamaba
  `get_persistent_salt()`, igual que `Convoca\Core\Utils::get_persistent_salt()`, pero **no son la misma**:
  core lee `convoca_persistent_salt` y la pasarela `convoca_gateway_persistent_salt`. Eran **dos secretos con
  el mismo nombre**, y quien leyera el código creería que eran el mismo — con el riesgo de que alguien los
  unificara «para no duplicar», cambiando la sal de un lado y dejando de validar las firmas del otro sin que
  se note hasta que falle un cobro.
  - **El valor NO se toca**: la opción sigue siendo la misma, así que las firmas ya emitidas siguen validando.
    Es un cambio de nombre, no de secreto.

### Pruebas
- `tests/Unit/PaymentSaltTest.php` (tres casos): la firma se calcula con la sal de la pasarela, la sal vive en
  su propia opción y no en la del ecosistema, y no vuelve el nombre compartido. **Negativos probados**: leyendo
  la opción del ecosistema, cae; volviendo el nombre viejo, cae.
- Suite **219** en verde, PHPCS 0.

## [2.13.11] — 2026-10-15

### Arreglado
- **La desinstalación dejaba atrás la sal de firma (issue #10).** `convoca_gateway_persistent_salt` —la sal que
  firma los avisos del TPV— y `convoca_gateway_secret_needs_reentry` se quedaban en la base **para siempre** tras
  desinstalar. La del informe era la más delicada de todo el bloque: una sal que sobrevive al plugin que la creó.
  Las ha encontrado la **prueba de contrato** que lee las claves del propio código.

### Pruebas
- `tests/Unit/OpcionesSeBorranAlDesinstalarTest.php`, con dos comprobaciones: que estén, y que el borrado esté **a
  nivel de fichero** (una opción borrada dentro de un bucle solo se borra a veces — pasó en shifts en este mismo
  arreglo). **Negativo probado**.

# Changelog — convoca-gateway

## [2.13.10] - 2026-10-15

### Corregido

- **El diagnóstico del cobro cacheaba su veredicto sin atarlo a los ajustes** (encontrado al verificar el
  arreglo anterior): el resultado se guardaba una hora y no se invalidaba al cambiar la configuración, así
  que quien acababa de arreglar la clave secreta seguía leyendo «no se puede descifrar» —medido—. Ahora el
  veredicto lleva la huella de los ajustes con los que se calculó y se recalcula en cuanto cambian.

## [2.13.9] - 2026-10-15

### Corregido

- **El diagnóstico decía «clave configurada» sin comprobar que la clave SIRVA** (auditoría de
  navegador): con una clave que no se puede descifrar, `Redsys_Client::secret_key()` devuelve `''`, no hay
  tarjeta ni Bizum y la página de pago se queda sin métodos —y el diagnóstico sonreía igual, porque solo
  miraba que hubiera texto. Ahora comprueba el descifrado y, si falla, lo dice con la severidad de error.

## [2.13.8] — 2026-10-14

### Cambiado
- **El gateway deja de fijar su propio remitente y usa el del núcleo.** Hacía
  `$settings['email_sender_name'] ?? get_bloginfo('name')`, y el `??` **no cae al respaldo cuando la
  clave existe vacía**: con el ajuste guardado en blanco el correo salía como `From:  <correo>`
  (medido por la auditoría de la pasada 10). El `Mailer` de Core ya lee **este mismo ajuste** y resuelve
  el respaldo, así que aquí solo queda el tipo de contenido.

## [2.13.7] - 2026-10-14

### Arreglado

- **El último paso del alta ya no es un callejón sin salida** (recorrido a ciegas con usuario nuevo,
  criterio 16 de la pasada 9 del gauntlet). Cuando no hay ningún método de pago configurado, la
  pantalla decía «No hay ningún método de pago disponible. Contacta con la entidad.» y ahí se
  acababa todo: sin decir qué faltaba, sin decir si el alta se había registrado y **sin un solo
  botón**. Quien rellenaba cuatro pasos se quedaba mirando un aviso.

  Ahora el aviso dice tres cosas:
  1. **Qué ha pasado**: el alta queda registrada y pendiente de pago; no se ha perdido nada.
  2. **Qué falta y dónde se arregla** (credenciales de la pasarela y/o cuenta bancaria para las
     transferencias) con enlace a los ajustes — **solo a quien puede arreglarlo** (`manage_options`);
     a un socio o un visitante esa lista no le sirve y se le mantiene el «contacta con la entidad».
  3. **Por dónde seguir**: un enlace de vuelta (filtro `convoca_gateway_volver_url`).

### Pruebas

- 4 pruebas nuevas de las que **tres fallan** al restaurar el aviso de una línea.
- La primera versión de la prueba invocaba el método nuevo por reflexión y **pasaba con el defecto
  puesto**: el aviso vivía en el punto de llamada y la prueba no lo tocaba. Ahora llama a
  `render_method_cards()`, que es la puerta por la que entra la pantalla de pago.
- Y sin `ReflectionMethod::setAccessible()`: desde PHP 8.1 no hace nada y en 8.5 suelta un
  `Deprecated` que el CI cuenta como incidencia.

## [2.13.6] - 2026-10-13

### Arreglado

- **Contraste AA de la descripción del método de pago**: el texto usaba `#777`, que sobre el fondo
  claro de la tarjeta da **4,29:1** (por debajo del 4,5:1 de AA en texto normal; peor aún sobre
  `#f7f7f7`: 4,18:1). Ahora usa `#6b6b6b`: **5,33:1** sobre blanco y 5,11:1 sobre `#fafafa`, y sigue
  pasando en los cuatro fondos donde aparece el componente.

## v2.13.5 (2026-10-12)

### Arreglado
- **El filtro de IP rechazaba al propio sitio.** En produccion no estaban admitidos ni el
  loopback ni la IP del servidor, asi que cualquier flujo que saliera de la propia maquina
  (la bateria del ecosistema, un `wp` que dispare una notificacion) se descartaba con
  `Notificacion rechazada: IP de origen no autorizada` y dejaba una linea de ERROR en el log
  de produccion en cada pasada. Al reves tambien fallaba: un sitio detras de un proxy podia
  dejar de aceptar notificaciones legitimas sin que nada lo avisara.
- La decision se extrae a `is_allowed_origin_ip()`, publica y con las entradas explicitas,
  para poder probarla sin montar una peticion. Se admiten el loopback, las direcciones del
  propio sitio (nuevo filtro `convoca_gateway_site_ips`) y los rangos de Redsys; un tercero
  desconocido sigue fuera.
- Lo que protege de verdad contra una notificacion inventada es la FIRMA de Redsys, que se
  verifica aparte: esta lista es defensa en profundidad y no puede rechazar a quien sale del
  propio sitio.
- Prueba `RedsysOriginGuardTest`, probada en negativo: con el loopback rechazado vuelve a
  fallar.

## v2.13.4 (2026-10-12)

### Arreglado
- **PHPCS a 0 avisos y 0 errores** en todo el ecosistema, sin el silenciador
  `ignore_warnings_on_exit` en el CI. Entre los avisos habia defectos reales:
  un `var_dump` alcanzable por URL (`?debug=1`) que volcaba los metadatos de una
  inscripcion sin escapar, una clase `CLI_Webhooks` declarada en dos ficheros
  (fatal si se cargaban ambos) y 30 `wp_redirect` que pasan a `wp_safe_redirect`.
- 11 `@` que ocultaban errores de PHP, sustituidos por comprobaciones reales: un `@`
  no arregla nada, esconde el sintoma y deja el registro de avisos mintiendo.
- 14 `error_log()` que solo escribian en el log del servidor pasan al `Logger` del
  ecosistema, que ademas los muestra en el panel.
- `urlencode()` -> `rawurlencode()` en 4 sitios (en una query string, `urlencode`
  codifica el espacio como `+`), `in_array` con comparacion estricta, comparaciones
  `===`, `current_time('timestamp')` y `serialize()` sustituido por `wp_json_encode`.

### Notas
- Sin cambios de comportamiento en los flujos de usuario: lo arreglado son avisos
  del analizador, seguridad de redirecciones y registro de errores.

## v2.13.3 (2026-10-11)

### Corregido
- **Cada cobro dejaba un aviso de deprecación en el log** (cierra #2). `Email_Notifications`
  escuchaba `convoca_payment_completed` y `convoca_payment_failed`, nombres retirados en la
  1.1.0. Ahora escucha `convoca_gateway_payment_completed` y `convoca_gateway_payment_failed`.
  Medido en la demo: eran 28 líneas `PHP Deprecated` de este par en `debug.log`; el correo de
  confirmación del pago no cambia de comportamiento (mismos argumentos y misma prioridad).

## v2.13.2 (2026-10-09)

### ✨ Features
- Las notificaciones de pago pasan por el punto único `Convoca\Core\Mailer` (envoltorio y copia), respetando el remitente propio que ya ponía el plugin.

### 🐛 Fixes
- Enlaces muertos del panel de pagos: «Ver todos los pagos» apuntaba a `edit.php?post_type=pago` (un tipo de contenido con `show_ui=false`, la URL da error) y el botón de Configuración a `options-general.php` cuando la página es un submenú de Pagos. Los dos van ya a `admin.php`, donde están registrados de verdad.

### 🧪 Tests
- Doble fiel de `Convoca\Core\Mailer` para la suite. Un solo bootstrap: se elimina `tests/bootstrap-unit.php`, que duplicaba el arranque con otro juego de dobles y hacía fallar la suite en cualquier runner que lo prefiriera.

### 📦 Infrastructure
- Higiene del producto: retirados el nombre del cliente y el de la asociación de textos y muestras; el changelog deja de nombrar el dominio del cliente.

## v2.13.0 (2026-09-11)

### ✨ Features
- Un enlace de cuota o de inscripción se cierra en cuanto su pago se confirma y es correcto: deja de admitir pagos y no se genera otro enlace para el mismo pago. Un intento erróneo deja el enlace vivo para reintentar.
- Los enlaces de donativo y las plantillas del generador no se cierran al cobrarse: siguen vivos y solo caducan si tienen fecha de caducidad.

### 🧪 Tests
- Pruebas nuevas del cierre del enlace tras un pago cobrado (LinkClosedAfterPaymentTest).

### 📦 Infrastructure
- README y tabla de versiones de SECURITY al día con la realidad del repositorio.

## v2.12.1 (2026-09-11)

### 🐛 Fixes
- La notificación de Redsys no se aplicaba nunca: la transacción no llegaba a ejecutar COMMIT y MySQL descartaba el cambio en silencio. El plugin respondía OK a Redsys pero el pago seguía pendiente en todos los sitios. Los cobros que figuraban pagados lo estaban solo por la vuelta del navegador.

### 🧪 Tests
- Prueba que vigila que la última sentencia de la transacción sea COMMIT.

## v2.12.0 (2026-09-11)

### ✨ Features
- Panel en el escritorio con los pagos empezados que no se terminaron: concepto, importe, método, fecha y, si dejó correo, enlace al pago. Detecta también los pagos antiguos sin marca de tiempo, que llevaban meses colgados e invisibles.

### 📦 Infrastructure
- Traducción al inglés de las cadenas del recibo y del panel (400 cadenas).

## v2.11.1 (2026-09-11)

### ✨ Features
- El recibo es ahora un documento propio y legible: sale fuera del tema (sin cabecera, menú ni pie), con la entidad y sus datos fiscales, el pagador, el método de pago, la referencia y el estado, márgenes de impresión reales y el botón de imprimir fuera del papel.

## v2.11.0 (2026-09-11)

### ✨ Features
- Recordatorio por correo, una sola vez, a quien dejó su email y empezó un pago que no completó: media hora después, con botón para retomarlo.
- El marcador `{producto}` de los correos usa el concepto que ve quien paga, no el nombre interno.

### 📦 Infrastructure
- El cron del recordatorio (cada 15 min) se programa también al arrancar, no solo al activar; la desinstalación limpia los cron vivos.

## v2.10.0 (2026-09-11)

### ✨ Features
- El pago de una cuota o una inscripción guarda el correo de contacto y su URL lleva token con caducidad configurable (7 días por defecto) en vez de la firma de 24 horas.
- Recibo automático de cuotas e inscripciones (funcionalidad PRO, activada por defecto).
- La página de pago de una cuota o inscripción usa las mismas tarjetas de método que el resto.

### 🐛 Fixes
- El listado de enlaces ya no muestra el estado de pago: muestra si el enlace sigue activo y cuántos cobros ha emitido.

### 🧪 Tests
- Fijado que solo una autorización de compra (0000) marca un pago como cobrado, y que el correo lleve el token del pago.

### 📦 Infrastructure
- Traducción al inglés completa del plugin (380 cadenas).

## v2.9.0 (2026-09-11)

### ✨ Features
- Un enlace de pago ya no se convierte en el cobro: cada uso emite un registro de pago propio (origen «Cobro con enlace») y el enlace queda intacto, pudiendo emitir varios cobros mientras no caduque ni se elimine.
- El cobro se emite al enviar el formulario del método de pago, no al abrir la página: una visita o un rastreador no deja registros sueltos.
- El listado de enlaces muestra cuántos cobros ha emitido cada uno.

## v2.8.1 (2026-09-11)

### 🐛 Fixes
- Un pago y un enlace ya no se confunden: los enlaces de pago (plantillas) no aparecen en el listado de pagos, y los cobros del formulario de pago dejan de figurar como enlaces, con origen propio.
- Los orígenes se leen en castellano y el filtro permite ver solo las donaciones.

## v2.8.0 (2026-09-10)

### ✨ Features
- Se pueden eliminar pagos (en cualquier estado) y editar o eliminar enlaces de pago desde el escritorio, con una pantalla de confirmación que avisa de si está pagado, tiene recibo o procede de una inscripción.
- Editar un enlace no toca su token: la URL publicada sigue valiendo.
- El borrado puede hacerse de fila o en bloque, queda registrado en el diario del plugin y no borra los pagos hechos desde un enlace.

### 🐛 Fixes
- El administrador del sitio también puede borrar aunque la capacidad `convoca_manage_payments` no se haya concedido.

### 🧪 Tests
- La comprobación del borrado pasa a ser un comando del repositorio (`composer verify`).

## v2.7.4 (2026-09-10)

### 🐛 Fixes
- El aviso de seguridad habla en primera persona: «No almacenamos tus datos bancarios».
- El resumen del donativo se queda con el concepto: fuera el «Importe libre» redundante.

## v2.7.3 (2026-09-10)

### 🐛 Fixes
- Al enviar un donativo el pago no se creaba: el formulario y el código que lo procesa se habían desacoplado al pasar a dos pantallas. Ahora se despacha por el nonce del propio formulario.

## v2.7.2 (2026-09-10)

### 🐛 Fixes
- En páginas con el editor clásico, las tarjetas de método salían apiladas porque WordPress insertaba un salto de línea entre ellas. El HTML de los bloques de pago se genera ya sin saltos.

## v2.7.1 (2026-09-10)

### ✨ Features
- El pago se pide en dos pasos: primero el método (tarjeta, Bizum o transferencia) y después el importe y los datos, con opción de cambiar de método sin perder lo tecleado.
- Selector de método compartido por el enlace de pago, la página de pago y el donativo.

### 🐛 Fixes
- La página de un enlace de pago ya no falla si el pago no tenía fecha de caducidad guardada.

## v2.7.0 (2026-09-10)

### ✨ Features
- Enlaces de donativo: si la cantidad se deja vacía al generar el enlace, se crea un enlace de importe libre y reutilizable. Quien aporta elige cuánto donar y cada aportación se registra como un pago propio con su recibo.
- Cobro automático por token vía REST de Redsys: la renovación ejecuta un cargo real con el identificador de comercio almacenado.
- Firma HMAC_SHA512_V2 para el canal REST de Redsys, el esquema de firma actual.
- Caducidad de enlaces configurable (7 días por defecto) con aviso previo por correo y botón para solicitar un nuevo enlace que regenera la fecha manteniendo el mismo pago.
- El correo de pago fallido indica el motivo en lenguaje claro (mapa de códigos Redsys) y un botón de «Reintentar pago».
- Recibo HTML imprimible con numeración anual y justificante de donación (Ley 49/2002).
- Exportación a PDF de los pagos.
- Método de pago por defecto configurable en Ajustes (cualquiera, tarjeta, Bizum o transferencia).
- Plantillas de correo con texto por defecto visible y edición en HTML.
- Los checks de diagnóstico enlazan al botón de reparación correspondiente.

### 🐛 Fixes
- El enlace generado nunca se asignaba y el bloque «Enlace generado» era inalcanzable; ahora se muestra la URL.
- La tokenización inicial enviaba un parámetro solo válido para cargos con referencia ya almacenada, y Redsys denegaba el pago presencial; corregida la operativa CIT.
- El identificador de comercio no se capturaba en el retorno síncrono, con lo que el token de tarjeta se perdía.
- La clave HMAC-SHA512 usa la derivada AES en Base64 (antes el binario); sin ello Redsys rechazaba la firma.
- Exportar el CSV de pagos daba error 500 por un tipo erróneo en el email.
- El botón «Reparar» no ejecutaba nada: la acción AJAX no coincidía con el handler registrado.
- «Reparar» ahora también crea y asigna la página principal de pago, no solo las de retorno.
- La desinstalación dejaba tablas, opciones y cron huérfanos y fallaba por una variable global ausente.
- La versión de los archivos (para evitar caché) estaba congelada: el CDN y los navegadores servían JS/CSS antiguos.
- El campo «Email de notificación» se pintaba pero se ignoraba; ahora viaja con el método elegido.
- Eliminado el campo «FUC Bizum», que no existe en la operativa estándar de Redsys (un único FUC para tarjeta y Bizum).

### 🧪 Tests
- Pruebas nuevas de la firma HMAC_SHA512_V2 (vector oficial), el cargo REST por token y la numeración anual de recibos.

### 📦 Infrastructure
- Deuda estática a cero: análisis estático sin baseline y estilo limpio.
- Preparación para WordPress.org: 0 errores de Plugin Check y probado hasta WordPress 7.1.
- Documentación alineada (versiones, seguridad, código de conducta) y email de contacto único.

## v2.6.6 (2026-09-05)

### 🐛 Fixes
- Log de firma `Ds_Signature` inválida en notificación Redsys

### 🧪 Tests
- Tests `verify_notification` (firma válida/inválida, versión fija, base64url, payload vacío)

### 📦 Infrastructure
- CI bloqueante + PHPStan nivel 5 autosuficiente con stub core

## v2.6.5 (2026-09-05)

### 🔐 Security
- Firma por configuración + validación financiera + rate limit

## v2.6.4 (2026-08-08)

### 🐛 Fixes
- Usar capacidades centrales del core (`convoca_view_payments`) en el listado de pagos

## v2.6.3 (2026-08-07)

### 🐛 Fixes
- `build_merchant_params`: defaults para `is_bizum`, `amount_cents` y `url_notify` (eliminados warnings "Undefined array key")

### ✨ Improvements
- Credenciales Redsys TEST configuradas y verificadas en la demo (merchant 161197496, terminal 100)
- Flujo de pago validado end-to-end (notificación → inscripción/membresía confirmada)

## v2.6.2 (2026-06-24)

### 🐛 Fixes
- Corregido email inconsistente en pago-error (usaba el dominio de la tienda → ahora el del propio sitio)

### ✨ Improvements
- Mejoras en notificaciones automáticas de pago

### 📦 Infrastructure
- Updated release ZIPs on getconvoca.app
- Demo environment synchronized

---

*Las versiones desde 2.7.0 se reconstruyeron desde el historial de git (2026-09-11).*
