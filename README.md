# Sistema web para consultorio dental

Hecho para **Clínica Vega Implant** (Jr. Apurímac 648, Juliaca). Su nombre, dirección, WhatsApp y lema vienen ya puestos en `backend/config/consultorio.php` y se cambian desde **Ajustes**.

Reservas online verificadas por WhatsApp, agenda inteligente, historia clínica con odontograma y paneles para Administración, Recepción y Odontología. Pagos solo informativos (se cobra en el consultorio).

**Stack:** Laravel 13 (PHP 8.3+) · MySQL 8 o MariaDB 10.6+ · Filament 5 para los paneles · React 19 + TypeScript + Vite para la web pública, que habla con Laravel por una API. Pensado para hosting compartido con PHP: sin Node en producción (la web se sube ya compilada) y con un solo cron.

## Backend y frontend

| Carpeta | Qué es |
| --- | --- |
| `backend/` | Laravel. La API de la web (`/api/v1`), los paneles (`/panel`), las hojas para imprimir, los avisos por WhatsApp y toda la lógica del consultorio. También entrega el documento de cada página de la web con su título y sus datos ya escritos: es lo que leen Google y la vista previa de WhatsApp. |
| `frontend/` | React. La web del paciente: inicio, tratamientos, promociones, equipo, reservar cita, Mi cuenta y el enlace personal de WhatsApp. Se compila con Vite dentro de `backend/public/app`, así que en el hosting solo corre PHP. |

Todo vive en un solo dominio: la web usa las cookies y la sesión de Laravel (el celular recordado), sin tokens que guardar ni CORS que configurar.

## Puesta en marcha local

Hace falta PHP 8.3+, Composer, una base de datos **MySQL 8 o MariaDB 10.6+** y Node 22+ (Node solo en la computadora donde se desarrolla). Para dejarlo funcionando en la laptop del consultorio, mira [Instalación en una laptop con Windows](#instalación-en-una-laptop-con-windows).

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
# crear la base de datos MySQL y completar DB_* en .env
php artisan migrate --seed
npm --prefix ../frontend install
composer dev
```

`composer dev` levanta Laravel en `http://localhost:8000` junto con el servidor de Vite: la web se actualiza sola al guardar un archivo de `frontend/`. Para verla como en el hosting, sin el servidor de Vite: `npm --prefix ../frontend run build` y `php artisan serve`.

La consulta de DNI y los feriados de Nager.Date salen por HTTPS. En Windows, si dicen que no responden y `storage/logs/laravel.log` muestra `cURL error 60`, a PHP le faltan los certificados: se descarga https://curl.se/ca/cacert.pem y en `php.ini` (lo indica `php --ini`) se apuntan `curl.cainfo` y `openssl.cafile` a ese archivo.

En local, `--seed` crea datos de demostración, con 11 meses de historia para que Resumen y Ganancias tengan qué mostrar (tarda unos segundos). Panel: `/panel` con `admin@consultorio.test` (el Dr. Vega, que administra el panel y es el único doctor) o `recepcion@consultorio.test` (clave `password`).

### Pruebas

| Dónde | Comando | Qué revisa |
| --- | --- | --- |
| `backend/` | `php artisan test` | La API, los paneles y las reglas del consultorio. Usan SQLite en memoria; también pasan sobre MySQL. |
| `backend/` | `vendor/bin/pint --test` | El formato del código PHP. |
| `frontend/` | `npm test` | Las páginas y piezas de la web, con Vitest y Testing Library, contra una API de mentira. |
| `frontend/` | `npm run lint`, `npm run typecheck` y `npm run format:check` | ESLint, los tipos de TypeScript y el formato (Prettier). |

GitHub Actions corre todo eso en cada pull request y en cada cambio de `main` (`.github/workflows/tests.yml`).

## Publicación en hosting compartido

El hosting no necesita Node: la web se compila antes de subirla. Hay dos formas de tener el sistema listo para subir:

- **Descargar el paquete.** En cada cambio de `main`, GitHub Actions deja el paquete `consultorio-para-hosting` (pestaña **Actions** → la última ejecución de **Pruebas** → **Artifacts**). Trae la carpeta `backend/` con la web ya compilada.
- **Compilar en la computadora.** `npm --prefix frontend ci` y `npm --prefix frontend run build`, y subir la carpeta `backend/` completa. La web compilada queda en `backend/public/app`, que no está en git: hay que subirla también.

De aquí en adelante, las carpetas y los comandos son dentro de `backend/`.

1. La raíz pública del dominio apunta a la carpeta `public/`.
2. `.env` con `APP_ENV=production`, `APP_DEBUG=false`, los datos de la base (MySQL 8 o MariaDB 10.6+) y `APP_URL` con la dirección real y `https://` (por ejemplo `https://vegaimplant.pe`): de ahí salen el mapa del sitio para Google, los enlaces de las citas que van por WhatsApp y la vista previa al compartir la web. Con `http://localhost`, esos enlaces no le sirven a nadie.
3. `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force` y `php artisan db:seed --class=CatalogSeeder --force` (solo catálogos, sin datos de prueba). La primera vez, también `php artisan avisos:crear-claves`: ver [Avisos en el celular y Mi cuenta como app](#avisos-en-el-celular-y-mi-cuenta-como-app).
4. Un único cron cada minuto:
   `* * * * * php /ruta/al/proyecto/artisan schedule:run >> /dev/null 2>&1`
   Ese cron prepara los recordatorios del día anterior, marca las citas sin confirmar, procesa la cola, limpia enlaces vencidos y guarda cada madrugada una copia de la base de datos. Cada pasada deja su hora: si pasa más de una hora sin correr, **Hoy** se lo avisa a quien administra. En una laptop con Windows no hay cron: ver [Instalación en una laptop con Windows](#instalación-en-una-laptop-con-windows).
5. PHP con la extensión **GD** (casi todos los hostings la traen): comprime radiografías y fotos al subirlas. Esos archivos y las firmas quedan en `storage/app/private/clinica`, fuera de `public/`; inclúyanlo en las copias de seguridad junto con la base de datos.
6. Las fotos de la web (doctores, tratamientos, promociones, antes y después) se guardan en `public/media`, achicadas y sin datos de ubicación. También van en las copias de seguridad.
7. **Copias de seguridad:** cada día a las 3:00 a. m. se guarda una copia de la base de datos en `storage/app/private/respaldos` (se conservan las últimas 14). Cualquiera que administre el panel ve en **Configuración → Copias de seguridad** si están al día, crea una, borra las viejas y cambia cuántas se conservan (`BACKUPS_KEEP` es solo el valor con que nace ese número). Descargarlas, y bajar en `.zip` las radiografías, fotos, documentos y firmas de los puntos 5 y 6, solo puede quien administra y también atiende, porque traen historias clínicas. Quién descarga o borra cada copia queda en **Configuración → Historial de cambios**. Cada copia del día también puede guardarse sola en otra carpeta: ver «La copia fuera de la laptop» en la sección de Windows.

   **Restaurar una copia.** Probado sobre MariaDB 10.11 con una base vacía (hosting nuevo) y con una base dañada: las 66 tablas volvieron con las mismas filas, índices y llaves foráneas, y el panel abrió con normalidad.
   1. `php artisan down`, para que nadie registre nada mientras tanto.
   2. En un hosting nuevo, instalar el sistema como en los puntos 1 a 4 con la base de datos creada y vacía. No hace falta `migrate` ni el seeder: la copia trae las tablas.
   3. Subir la copia `respaldo_AAAA-MM-DD_HHMMSS.sql.gz` a `storage/app/private/respaldos/` y correr `php artisan respaldo:restaurar respaldo_AAAA-MM-DD_HHMMSS.sql.gz` (sin nombre, toma la más reciente de esa carpeta). Reemplaza **toda** la base de datos: lo registrado después de esa copia se pierde.
   4. Sin consola, importar ese mismo archivo en phpMyAdmin con el conjunto de caracteres `utf-8`. Con la consola de MySQL: `gunzip -c respaldo_….sql.gz | mysql --default-character-set=utf8mb4 -u usuario -p base`. Las copias empiezan con `SET NAMES utf8mb4;`; una de una versión anterior del sistema no trae esa línea, y si se importa sin `utf8mb4` quedan dañadas las tildes y las ñ.
   5. Descomprimir **todos** los `.zip` de archivos, del más antiguo al más nuevo: la carpeta `clinica` va dentro de `storage/app/private/` y la carpeta `web` es `public/media/`.
   6. `php artisan migrate --force` (por si el sistema es más nuevo que la copia), `php artisan optimize:clear` y `php artisan up`.
   7. Las sesiones vienen vacías: todos vuelven a entrar con su correo y su contraseña. Revisar la agenda de hoy, un paciente con radiografías y la caja del día.
8. En **Ajustes** se revisan los datos de la clínica (vienen los del recetario) y se agregan el correo, las redes y los textos del inicio. El horario de atención que muestra la web sale solo de los horarios de los doctores.
9. **Correo para recuperar contraseñas (antes de usarlo con pacientes):** en `.env`, `MAIL_MAILER=smtp` con los datos del buzón que da el hosting (`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` y `MAIL_FROM_ADDRESS`). Con eso, "¿Olvidaste tu contraseña?" en el inicio de sesión envía al correo del usuario un enlace que sirve una hora (sale con el cron del punto 4, en menos de un minuto). Mientras siga en `log`, esa página solo dice que se le pida la contraseña a quien administra el panel, que la cambia en **Configuración → Usuarios**. Por eso conviene que el correo de quien administra sea uno que de verdad revise. Si quien administra olvida la suya y no hay correo, quien tenga acceso al servidor le pone una temporal con `php artisan usuario:clave su@correo.com`.

10. **Puesta a punto:** **Configuración → Puesta a punto** dice qué falta para empezar a atender (horarios de los doctores, precios, usuario de recepción, RUC, celular, tareas automáticas, primera copia y copia extra), y **Página web → Puesta a punto**, lo que falta en la web.

## Instalación en una laptop con Windows

Mientras el consultorio use el sistema en su propia laptop, sin hosting:

1. Se instala como en [Puesta en marcha local](#puesta-en-marcha-local), con PHP 8.3+, Composer y una base **MySQL 8 o MariaDB 10.6+** (si usas un paquete como XAMPP, revisa sus versiones: suele traer un PHP y una MariaDB más antiguos), la web ya compilada (`npm --prefix frontend run build`) y `php artisan db:seed --class=CatalogSeeder` en lugar de `--seed`, para empezar sin datos de prueba.
2. **Para abrir el sistema:** doble clic en `infra\windows\iniciar-consultorio.bat`. Lo abre en `http://127.0.0.1:8000/panel` y, mientras su ventana siga abierta, también corre las tareas automáticas (`php artisan schedule:work`). Conviene un acceso directo en el escritorio: clic derecho → Enviar a → Escritorio.
3. **Para que las tareas automáticas corran siempre:** doble clic en `infra\windows\encender-tareas-automaticas.bat` y aceptar el permiso que pide Windows. Se hace una vez: crea en el Programador de tareas la tarea "Consultorio - tareas automaticas", que ejecuta `php artisan schedule:run` cada minuto aunque el sistema esté cerrado o nadie haya iniciado sesión, también a batería y sin abrir ventanas. Para quitarla: `infra\windows\quitar-tareas-automaticas.bat`, o `schtasks /delete /tn "Consultorio - tareas automaticas" /f` en una consola abierta como administrador.
4. **Correo para recuperar contraseñas:** como en el punto 9 de la sección anterior, con los datos del correo del consultorio. Sin eso, el enlace de "¿Olvidaste tu contraseña?" no llega: quien administra cambia la contraseña desde **Configuración → Usuarios**.

Sin las tareas automáticas no salen los recordatorios, no se cargan las cuotas, la lista de espera no se libera y no se crean las copias de seguridad. Si pasa más de una hora sin que corran, **Hoy** se lo avisa a quien administra, y **Configuración → Puesta a punto** lo marca como pendiente.

**Con la laptop apagada, dormida o en hibernación no corre nada.** Al prenderla, el sistema se pone al día solo: la copia del día se crea en ese momento y los recordatorios que tocaban mientras tanto salen más tarde. Por eso, cuando se atienda todos los días con pacientes, conviene pasar a un hosting (sección anterior) o dejar la laptop enchufada y sin suspensión.

**La web y los enlaces para pacientes.** En la laptop, `APP_URL` queda como `http://127.0.0.1:8000`: los pacientes no pueden abrir la web ni los enlaces de sus citas que van en los mensajes de WhatsApp. Eso funciona cuando el sistema pasa a un hosting con su dirección real y `https://` (punto 2 de la sección anterior).

**La copia fuera de la laptop.** La copia de cada día se queda en la misma laptop: si se malogra, se moja o la roban, se pierde con ella. En **Configuración → Copias de seguridad → Copia extra en otra carpeta**, quien puede descargar las copias elige una carpeta donde cada copia del día se guarda también, con solo las últimas:

- **OneDrive** (viene con Windows) o **Google Drive para escritorio**: la carpeta se sube sola a la nube. Hace el papel de "subir la copia a Drive" sin que el sistema necesite una cuenta ni claves de Google. Con Google Drive hay que usar el modo **Reflejar archivos** y su carpeta "Mi unidad": la unidad `G:` del modo transmisión no la ven las tareas automáticas.
- Un **USB** que no se quede junto a la laptop. Si un día no está conectado, el sistema avisa en Hoy y vuelve a intentarlo cada 15 minutos.

La carpeta tiene que existir, dejar guardar archivos y estar fuera de `backend/` (nunca en `storage/` ni en `public/`). Las copias van comprimidas pero sin cifrar, igual que las que se descargan: esa cuenta o ese USB tienen que ser solo del consultorio. Las radiografías, fotos y firmas siguen bajándose desde Copias de seguridad, en `.zip`.

## Cómo está organizado

### `backend/`

| Carpeta | Qué hay |
| --- | --- |
| `app/Models` | Modelos. Los datos clínicos, citas y pagos registran cada cambio (`Concerns/Auditable`) y no se borran. |
| `app/Enums` | Estados y opciones con su texto en español (estado de la cita, medio de pago, parentesco…). |
| `app/Services/Agenda` | Agenda inteligente: horarios donde cabe la duración completa más la esterilización, con prioridad a los pegados a otras citas. |
| `app/Services/Booking` | Reservas, confirmación, cambios de horario en dos niveles y cancelaciones. Toda escritura en la agenda pasa por aquí. |
| `app/Services/Access` | Enlaces personales por WhatsApp y dispositivos recordados (sin contraseñas ni códigos). |
| `app/Services/WhatsApp` | Bandeja de avisos: hoy se envían con un clic desde el WhatsApp del consultorio; mañana, por la API oficial sin cambiar nada más. |
| `app/Services/Billing` | Cargos y pagos: lo realizado se carga solo al terminar la atención y recepción cobra desde la cita. Saldo = cargos − pagos. |
| `app/Services/Clinical` | Historia clínica: atención, odontograma, plan de tratamiento, recetas, radiografías y fotos (comprimidas) y consentimientos firmados en pantalla. |
| `app/Services/Reports` | Ganancias (cobrado y realizado, por día, doctor, tratamiento y medio de pago) y los números del Resumen. Las mismas tablas alimentan el panel, la hoja para imprimir o guardar en PDF y el Excel (`app/Support/Spreadsheet`, sin librerías extra). |
| `app/Services/Backup` | Copia de seguridad de la base de datos en `.sql.gz`, sin depender de `mysqldump`, y su restauración. |
| `app/Http/Controllers/Api/V1`, `app/Http/Resources/V1`, `routes/api.php` | La API de la web: el contenido de cada página (inicio con el próximo horario libre, tratamientos con precio "desde", equipo con COP, promociones, antes y después, opiniones, preguntas frecuentes), reservar en 3 pasos, Mi cuenta y el enlace personal de WhatsApp. El contenido se edita en el panel, grupo **Web** (solo quien administra). |
| `app/Http/Controllers/Site`, `app/Services/Web`, `routes/web.php` | El documento de cada página de la web (`SpaController`, `SpaDocument`): carga el frontend y lleva escritos el título, la descripción, los datos para Google (schema.org `Dentist`, `FAQPage`), el contenido de la página en texto simple para quien no ejecuta JavaScript (`PlainPage`) y los datos de la página, para que se pinte sin esperar. También `sitemap.xml`, `robots.txt` y el archivo para guardar la cita en el calendario. |
| `config/consultorio.php` | Valores por defecto (plazos, topes, tiempos). Se pueden cambiar desde el panel (tabla `settings`). |

### `frontend/src/`

| Carpeta | Qué hay |
| --- | --- |
| `api/` | El cliente de la API (`client.ts`), las consultas con caché (`queries.ts`), las acciones del paciente como confirmar o cancelar (`actions.ts`) y la forma de cada respuesta (`types.ts`). |
| `app/` | Las direcciones de la web (`router.tsx`), que son las mismas de `backend/routes/web.php`, y lo que envuelve a todas las páginas. |
| `pages/` | Las páginas: inicio, tratamientos, promociones, equipo, antes y después, opiniones, preguntas frecuentes, contacto y privacidad; reservar cita (`booking/`), Mi cuenta (`account/`), el enlace de WhatsApp (`link/`) y cambiar el horario (`change/`). |
| `components/` | Las piezas que comparten: el marco de la página (`layout/`), las de contenido como la tarjeta de una cita o los horarios libres (`site/`) y las básicas (`ui/`). |
| `lib/` | Direcciones, avisos, el título y los datos para Google de cada página, y los enlaces de WhatsApp. |
| `styles/site.css` | Los estilos de la web, escritos a mano. |
| `test/` | Lo que comparten las pruebas: la API de mentira y datos de ejemplo. Cada prueba va junto a lo que prueba (`*.test.tsx`). |

## La API de la web

La web le pide todo a Laravel en `/api/v1`, dentro del mismo dominio. El contrato completo, con cada ruta, sus parámetros, sus respuestas y sus errores, está en [`docs/api/openapi.json`](docs/api/openapi.json) (OpenAPI 3.1); las pruebas del backend y de la web comparan cada respuesta con él, así que no se puede cambiar una sin actualizarlo.

| Grupo | Para qué |
| --- | --- |
| `GET site`, `home`, `treatments`, `promotions`, `team`, `cases`, `reviews`, `faqs`, `pages/…` | Los datos del consultorio y el contenido de cada página. |
| `booking/…` | Reservar: los tratamientos, los días y horarios libres, y crear la cita. |
| `account/…` | Mi cuenta desde el celular recordado: citas, confirmar, cancelar, cambiar el horario, la salud antes de la cita. |
| `links/{token}/…` | El enlace personal que llega por WhatsApp: ver la cita, confirmarla, cambiarla, cancelarla o entrar a Mi cuenta. |

- Las páginas responden `{ "data": …, "meta": … }`: lo que la pantalla muestra, con los textos ya listos, y el título, la descripción y los datos para Google.
- Las acciones (`POST`) responden con lo que se le dice al paciente (`message`) o con lo que la pantalla muestra después (`data`), y llevan el encabezado `X-XSRF-TOKEN` con el valor de la cookie `XSRF-TOKEN`.
- Los errores llegan con su estado: `422` con `errors` por campo, `409` con un `code` cuando algo cambió mientras tanto (`slot_taken`: el horario se ocupó), `403` y `404` cuando la página no es para ese celular o no existe, y `429` cuando hay demasiados intentos seguidos.

## Reglas del negocio que implementa

- **Familias:** un celular (`accounts`) puede tener varios pacientes a cargo; cada uno con su propia historia y odontograma.
- **Reserva web al instante** si el horario está libre. Queda *pendiente* hasta que el paciente confirma: con su enlace o, desde el celular de la familia (el que ya tocó un enlace de su número), con "Confirmar asistencia" en la misma pantalla de la reserva. El día anterior, si no confirmó, se marca *sin confirmar* para que recepción llame.
- **Topes:** 2 citas web futuras por paciente y un tope por celular (configurable). Recepción puede bloquear números.
- **Primera cita** en la web (evaluación o tratamiento simple). Las siguientes las programa el doctor; un paciente con plan en curso no reserva sesiones solo.
- **Mi cuenta sin contraseñas:** el celular queda recordado al tocar el enlace personal que llega por WhatsApp, o al reservar la primera cita con un número que el consultorio no tenía. Ese celular queda sin verificar hasta que toque un enlace: sus reservas no cuentan como hechas desde el celular de la familia, y si el dueño del número toca un enlace desde otro celular, deja de estar recordado. Las citas pasadas, los pagos y los datos siempre piden un enlace nuevo.
- **Nueva cita en el panel:** los tratamientos más pedidos a un toque, el doctor que atendió al paciente la última vez ya puesto, los próximos siete días con cuántos horarios libres tiene cada uno (si hoy ya no queda lugar, se abre en el siguiente día que sí) y las horas separadas en mañana y tarde, con las recomendadas (las que no dejan huecos) marcadas. "Otra hora", para lo que está fuera del horario o un sobrecupo, hoy solo ofrece las horas que todavía no pasaron.
- **Cambios de horario:** con más de 24 h, mismo doctor y tratamiento, el cambio es automático; si no (o la sesión tiene *fecha fija*), el paciente propone hasta 3 horarios y recepción o el doctor aprueba uno.
- **Cancelación** directa hasta el plazo que define el consultorio; después, debe comunicarse.
- **Feriados:** en **Agenda → Bloqueos de horario**, **Cargar feriados** bloquea de una vez los del año en que el consultorio no atiende. La lista junta los feriados nacionales que conoce el sistema con los de [Nager.Date](https://date.nager.at), una API pública y gratis (sin cuenta ni clave, y solo se le pide el año), así que un feriado nuevo por ley aparece solo. Si Nager.Date no responde, queda la lista del sistema y la ventana lo dice.
- **Pendientes en el menú:** cada opción principal muestra cuánto espera adentro, aunque esté en una de sus opciones de adentro, y al pasar el mouse dice qué cuenta: Agenda (citas de hoy y mañana por confirmar y cambios de horario pedidos), Pacientes (atenciones sin terminar y trabajos de laboratorio por revisar), Caja (a quiénes falta cobrarles lo de hoy), Inventario y Avisos. En el celular, Agenda y Pacientes llevan el mismo número en la barra de abajo.
- **Doctores** solo manejan su propia agenda; cada cambio prepara el aviso al paciente y alerta a recepción.
- **Datos clínicos** solo los ven los doctores y quien administra, si también atiende (Ley N.º 29733).
- **Cobros:** al terminar la atención se carga solo lo realizado: la sesión del procedimiento del plan (su parte del precio acordado; la última sesión, lo que falta) o el tratamiento de la cita a su precio, con el descuento de la promoción. Recepción lo revisa en "Cobrar", corrige o agrega conceptos y registra el pago (efectivo, tarjeta, Yape, Plin, transferencia). Los doctores no manejan dinero: si el paciente debe algo al terminar, recepción recibe el aviso solo. Quien administra y también atiende elige entre cobrar o **Pasar a recepción**. Cargos y pagos no se borran: se anulan con motivo.
- **Ganancias y gráficos:** los ve quien administra. Recepción no. Cada doctor puede ver solo los suyos si se activa en **Ajustes → Reportes** (apagado al inicio). Lo anulado nunca suma.
- **Antes y después** solo se publica si el paciente lo autorizó por escrito; queda registrado quién lo confirmó y cuándo. Las opiniones se copian de Google tal cual: la web no inventa reseñas ni resultados.

## WhatsApp: etapa 1 y etapa 2

- **Etapa 1 (`WHATSAPP_DRIVER=click_to_chat`):** el panel arma el mensaje con un enlace personal nuevo y abre WhatsApp ya escrito; recepción solo presiona Enviar. Sin programas no oficiales.
- **Etapa 2 (`WHATSAPP_DRIVER=cloud_api`):** con el trámite de Meta listo, se completan `WHATSAPP_CLOUD_TOKEN` y `WHATSAPP_PHONE_NUMBER_ID`, y en cada texto del panel el nombre de su plantilla aprobada. `whatsapp:enviar` los manda solos cada 5 minutos.

## Avisos en el celular y Mi cuenta como app

Cada paciente elige en **Mi cuenta → Avisos** dónde le llegan los avisos de sus citas y cuotas: en la pantalla de su celular (como los de cualquier app), por WhatsApp o por los dos. Lo que se ve con el celular bloqueado dice solo de quién es, el día, la hora y el doctor; el tratamiento y los montos se ven al abrir Mi cuenta.

- **Una sola vez por instalación:** `php artisan avisos:crear-claves` guarda en `.env` las claves con que el consultorio firma los avisos (`VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`). No se cambian después: con claves nuevas, cada paciente tiene que volver a activarlos. Sin ellas, Mi cuenta no ofrece los avisos y todo sigue por WhatsApp.
- **Solo con `https://`:** los navegadores no muestran avisos de una web sin candado. En la laptop (`http://127.0.0.1:8000`) se ven las opciones, pero los avisos funcionan cuando el sistema está en el hosting.
- **Salen solos:** el cron de cada minuto (`avisos:enviar-al-celular`) los manda a los celulares que los activaron. Si alguien eligió solo el celular y el aviso no llega a mostrarse en media hora (cambió de celular, salió de Mi cuenta), vuelve a **Avisos → Por enviar** para que salga por WhatsApp. En **Avisos**, los que salieron así dicen «En su celular».
- **Android (Chrome):** Mi cuenta ofrece **Instalar la app**: queda un ícono en la pantalla que abre Mi cuenta directo.
- **iPhone (iOS 16.4 o más nuevo):** los avisos llegan solo con la web agregada a la pantalla de inicio. Mi cuenta muestra los pasos (Safari → Compartir → Agregar a inicio). La app no comparte la sesión de Safari, así que la primera vez pide un código de 6 números que Mi cuenta muestra en Safari (vale 15 minutos y sirve una vez).

## Consulta de DNI (RENIEC)

Al registrar un paciente (en **Pacientes → Nuevo** o como paciente nuevo en la ventana de la cita), la lupa junto al DNI pone sus nombres y apellidos como están en RENIEC, para no escribirlos a mano ni con errores en la historia clínica. Usa [Decolecta](https://decolecta.com): la cuenta gratis trae 1,000 consultas al mes y solo se gasta una cuando se toca la lupa.

- Se crea la cuenta en decolecta.com, se copia la clave y se pone en `DNI_LOOKUP_TOKEN` del `.env`. Sin clave, la lupa no aparece.
- Sale solo el número de DNI: ningún otro dato del paciente ni del consultorio. Si RENIEC no lo tiene, la consulta no responde o se acabaron las consultas del mes, lo dice y los nombres se escriben a mano como siempre.
