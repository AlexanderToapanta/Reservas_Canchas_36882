# Reserva de canchas deportivas

Proyecto de **Aplicaciones Distribuidas — segundo parcial (NRC 36882)**. Implementa el SRS `SRS-RCD-001, v1.1` con **Laravel, PostgreSQL y Docker**. Repositorio: [AlexanderToapanta/Reservas_Canchas_36882](https://github.com/AlexanderToapanta/Reservas_Canchas_36882).

> **Estado local:** base, reservas y parte administrativa/interfaz implementadas. La UI está en `/`; el catálogo y disponibilidad son públicos y las acciones de cliente/administración requieren JWT. Ejecuta `php artisan test` para las pruebas. Confirma Docker/PostgreSQL con `docker compose up` en un entorno con el motor disponible.

## Puesta en marcha de la base

```bash
# Copiar .env.example a .env (en PowerShell: Copy-Item .env.example .env)
docker compose up -d --build
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app php artisan test
```

La API queda en `http://localhost:8000/api`. Comprobar `GET /api/health` para aplicación y PostgreSQL. En desarrollo, `admin@demo.test`, `cliente@demo.test` y `cliente2@demo.test` usan la contraseña `Demo36882!`. La clave de aplicación y el secreto JWT de `.env.example` son **solo para la demostración local**: reemplazarlos antes de cualquier despliegue compartido. `.env` está ignorado por Git.

Rutas implementadas ahora: `POST /api/register`, `POST /api/login`, `GET /api/me` (JWT), `GET /api/admin/ping` (JWT y rol administrador) y `GET /api/health`. La interfaz en `/` permite explorar, registrarse, iniciar sesión, consultar disponibilidad, reservar y administrar canchas/bloqueos. Rutas administrativas: `/api/admin/courts`, `/api/admin/courts/{id}/hours`, `/api/admin/courts/{id}/tariffs`, `/api/admin/courts/{id}/blocks` y `/api/admin/reports.csv`. Ejemplo de login:

```bash
curl -X POST http://localhost:8000/api/login -H "Content-Type: application/json" -d '{"email":"cliente@demo.test","password":"Demo36882!"}'
```

## Qué debe funcionar

Un visitante consulta canchas y horarios. Un cliente inicia sesión con JWT, reserva una franja libre, ve sus reservas y cancela dentro del plazo. Un administrador configura canchas, horarios, tarifas y bloqueos. El sistema impide dobles reservas y deja trazabilidad de las operaciones.

Reglas de partida del SRS: bloques de 60 minutos; duración de 1 a 3 bloques; reservas hasta 30 días por adelantado; máximo 3 reservas futuras por cliente; cancelación del cliente hasta 2 horas antes. Son **parámetros del proyecto**, sujetos a validación, no números dispersos en controladores.

No se implementan en esta entrega pagos electrónicos, facturación, torneos ni integraciones externas.

## Orden de trabajo y dependencias

1. **Alexander entrega la base inicial**: carpeta del SRS, Laravel, configuración Docker/PostgreSQL, migraciones, datos de prueba y autenticación JWT. Está implementada; falta comprobar el arranque de los contenedores y las migraciones en PostgreSQL.
2. **Carlos implementa el núcleo de reservas**: reglas en servicios, excepciones propias, concurrencia y transacción ACID.
3. **Josué implementa la operación administrativa y la experiencia de uso**: catálogo, horarios, bloqueos, vistas o cliente de API, reportes, logs y demostración integrada.
4. **Los tres integran y prueban**: cada persona revisa un flujo ajeno, ensaya un cambio pequeño en la capa correcta y puede explicar los cinco temas del parcial.

Trabajar en ramas `feat/alexander-base`, `feat/carlos-reservas` y `feat/josue-operacion`. Integrar por PR a `main` en ese orden; antes de mezclar una rama, ejecutar migraciones y pruebas contra PostgreSQL desde Docker.

## Responsabilidades y pruebas

### Alexander — inicio del proyecto, SRS, infraestructura y JWT

**Entregables**

- Crear `docs/srs/` en el repositorio y subir allí `requisitos_canchas.pdf` (SRS v1.1). Mantener el mismo identificador y versión en la documentación. Git no conserva carpetas vacías: el PDF debe ir en el commit que crea la carpeta.
- Inicializar Laravel, `Dockerfile`, `compose.yaml`, `.env.example` y configuración de PostgreSQL. No subir `.env`, contraseñas ni claves reales.
- Crear migraciones para usuarios, sedes, canchas, horarios operativos, tarifas, bloqueos, reservas, notificaciones y auditoría; incluir claves foráneas e índices por cancha/intervalo.
- Crear seeders deterministas: un administrador, dos clientes, una sede, dos canchas, horarios, una tarifa, una reserva futura y una franja libre. Credenciales de demostración solo de desarrollo y documentadas sin secretos de producción.
- Implementar registro, login JWT y middleware de autenticación/autorización. El usuario de una ruta protegida se obtiene del token, **nunca** de `user_id` enviado por el cliente.
- Dejar un endpoint de salud y comandos reproducibles para levantar, migrar, poblar y probar el proyecto.

**Pruebas a entregar**

| Prueba | Resultado exigido |
| --- | --- |
| Levantar desde cero | `docker compose up -d --build`, migraciones y seeders terminan sin intervención manual ni errores. |
| Migraciones | `php artisan migrate:fresh --seed` crea las tablas y datos esperados en PostgreSQL. |
| JWT válido | Login devuelve token; una ruta protegida responde con la identidad del token. |
| JWT ausente, vencido o alterado | Ruta protegida responde `401` y no modifica datos. |
| Rol incorrecto | Cliente con JWT válido en ruta administrativa recibe `403`. |
| Identidad falsificada | Enviar otro `user_id` en el cuerpo no permite consultar o reservar como tercero. |

**Commits propuestos, en este orden**

```text
docs(srs): agregar especificacion v1.1 en docs/srs
chore(init): iniciar Laravel con Docker y PostgreSQL
feat(db): crear migraciones y datos de demostracion
feat(auth): proteger rutas con JWT y roles
test(auth): cubrir token invalido, permisos e identidad
```

### Carlos — reservas, servicios, excepciones y transacciones

**Entregables**

- Crear `ReservationService` y contratos o repositorios necesarios; inyectar el servicio en `ReservationController`. El controlador valida la forma HTTP y delega: las reglas RN-01 a RN-05, RN-08 y la decisión de confirmar/cancelar viven en servicios.
- Implementar consulta de disponibilidad, creación idempotente de reserva, listado de reservas propias y cancelación. Respetar franjas `[inicio, fin)` para que intervalos contiguos no se solapen.
- Implementar excepciones de dominio, por ejemplo `SlotUnavailableException`, `BookingLimitException` y `CancellationDeadlineException`, y un manejador central que devuelva JSON con `code`, `message` y estado HTTP (`409` para conflicto; `422` para regla/entrada inválida).
- Proteger contra solicitudes simultáneas en PostgreSQL mediante una estrategia verificable de bloqueo transaccional o restricción de exclusión. Comprobar de nuevo la disponibilidad dentro de la transacción; una consulta previa para mostrar el calendario no garantiza el cupo.
- En la confirmación, guardar **reserva + notificación + auditoría de éxito** dentro de una misma transacción. En cancelación, actualizar estado y aviso sin borrar historial. No emitir un log de “éxito” antes del `commit`.

**Pruebas a entregar**

| Prueba | Resultado exigido |
| --- | --- |
| Reserva válida | `201`, código único, precio instantáneo y franja deja de estar disponible. |
| Solape y bloqueo | Rechazo `409` con código claro; ninguna reserva adicional persiste. |
| Límite y plazo | Cuarta reserva futura y cancelación tardía se rechazan con su excepción propia. |
| Titularidad | Un cliente no puede ver ni cancelar la reserva de otro. |
| Idempotencia | Repetir la misma clave no crea una segunda reserva. |
| Concurrencia | 20 solicitudes simultáneas a la misma cancha/franja: exactamente una confirma; las demás reciben conflicto. |
| Rollback ACID | Forzar un fallo al crear la notificación: no persisten reserva, notificación ni auditoría de éxito. |

Usar pruebas de integración contra PostgreSQL para concurrencia y rollback; SQLite no valida esas garantías de PostgreSQL.

**Commits propuestos, en este orden**

```text
feat(reservas): agregar servicio y reglas de disponibilidad
feat(reservas): confirmar y cancelar con excepciones de dominio
feat(db): impedir reservas solapadas bajo concurrencia
feat(reservas): guardar reserva aviso y auditoria en transaccion
test(reservas): cubrir reglas concurrencia idempotencia y rollback
```

### Josué — administración, interfaz, logs e integración

**Entregables**

- Implementar servicios y rutas administrativas para canchas, horarios, tarifas y bloqueos. Los controladores reciben servicios por inyección. Aplicar RN-06 y RN-07; un bloqueo no se crea encima de una reserva confirmada.
- Implementar catálogo y disponibilidad para visitante y el flujo web o cliente de API para registro, login, reserva, mis reservas y cancelación. La interfaz debe mostrar el mensaje de las excepciones sin exponer trazas internas.
- Implementar notificaciones internas visibles al usuario y reporte por periodo, cancha y estado, con exportación CSV. Mantener autorización en el servidor aunque la interfaz oculte botones.
- Configurar logs estructurados con `correlation_id`, actor, entidad, acción, hora y resultado para login fallido, reserva, cancelación, bloqueo y error de negocio. No registrar JWT, contraseñas ni datos personales innecesarios.
- Preparar la guía de demostración y el documento de Moodle: tema, qué se construyó, funcionamiento, ubicación de cada tema del parcial y enlace al repositorio.

**Pruebas a entregar**

| Prueba | Resultado exigido |
| --- | --- |
| Catálogo | Visitante ve solo canchas activas y disponibilidad coherente. |
| Administración | Administrador crea/edita cancha, horario y tarifa; cliente recibe `403` en esas rutas. |
| Bloqueo | Franja bloqueada desaparece de disponibilidad; bloqueo sobre reserva confirmada se rechaza. |
| Reporte | Filtros y CSV coinciden con reservas sembradas; cliente no accede. |
| Interfaz | Flujo de reserva y cancelación funciona en escritorio y ancho móvil de 360 px, con errores legibles. |
| Logs | Cada operación/error deja contexto y `correlation_id`; búsqueda en log enlaza petición y resultado, sin secretos. |

**Commits propuestos, en este orden**

```text
feat(admin): gestionar canchas horarios tarifas y bloqueos
feat(ui): mostrar catalogo disponibilidad y mis reservas
feat(reportes): agregar ocupacion y exportacion CSV
feat(logs): registrar operaciones y errores con contexto
test(admin): cubrir permisos bloqueos reportes e interfaz
docs(sustentacion): documentar ejecucion y evidencia
```

## Contrato compartido antes de programar

Los tres acuerdan estos puntos al terminar la base de Alexander:

- Estados de reserva: `confirmed` y `cancelled`; nunca eliminar físicamente una reserva para cancelarla.
- Fechas persistidas en UTC; la API identifica la zona horaria de la sede al presentar horarios.
- Respuesta de error: `{"code":"SLOT_UNAVAILABLE","message":"La franja ya no está disponible","request_id":"..."}`. No depender del texto exacto para lógica del cliente.
- Rutas propuestas: `POST /api/register`, `POST /api/login`, `GET /api/courts`, `GET /api/courts/{id}/availability`, `POST /api/reservations`, `GET /api/reservations`, `DELETE /api/reservations/{id}` y rutas `/api/admin/...` protegidas por rol. Adaptar nombres de forma consistente si el equipo ya definió otros.
- La clave de idempotencia se recibe en un encabezado o campo acordado y se asocia al usuario autenticado. La reserva usa el usuario del JWT.
- Cada PR indica RF/RNF/AT cubiertos y la salida de sus pruebas.

## Verificación integrada y sustentación

La evaluación pide **dos momentos**: explicación de 10 minutos y cambio solicitado de 20 minutos. El docente elige al expositor en el momento; por eso **Alexander, Carlos y Josué deben poder explicar y modificar todo el proyecto**, además de dominar su parte. El cambio se evalúa también por la capa donde se hace.

| Tema obligatorio | Evidencia que cualquiera debe poder mostrar |
| --- | --- |
| Servicios y SOLID | Regla de negocio en servicio inyectado en controlador; prueba del servicio. |
| Excepciones propias | Provocar un error de negocio y mostrar clase propia, manejador y respuesta JSON clara. |
| Logs | Ejecutar operación y error; localizar `request_id` y contexto útil en `storage/logs`. |
| Transacciones ACID | Forzar fallo intermedio; demostrar que ninguna de las escrituras se guardó. |
| JWT | Sin token `401`, sin rol `403`, token correcto funciona y la identidad viene del token. |

**Ensayo común:** cada integrante ejecuta el proyecto desde cero, corre las pruebas, hace una reserva válida, provoca un conflicto y un rollback, revisa logs y explica el recorrido `ruta → middleware → controlador → servicio → PostgreSQL`. Luego recibe un cambio de práctica (por ejemplo, reducir el límite de reservas futuras) y lo implementa en servicio, excepción/prueba y respuesta correspondiente, sin trasladar reglas al controlador.

Antes de la sustentación: contenedores levantados, migraciones aplicadas, datos de prueba cargados, comandos comprobados, prueba integral pasando y enlace del repositorio en el documento de Moodle.

## Comandos objetivo

Comandos de la configuración actual (servicio `app`):

```bash
docker compose up -d --build
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app php artisan test
docker compose logs --tail=100 app
```

Para demostrar concurrencia y rollback, agregar scripts o pruebas reproducibles al repositorio y documentar su comando exacto; una demostración manual sin verificación en la base de datos no basta.

## Estructura objetivo

```text
.
├── README.md
├── docs/
│   └── srs/
│       └── requisitos_canchas.pdf
├── app/
│   ├── Exceptions/
│   ├── Http/Controllers/
│   └── Services/
├── database/
│   ├── migrations/
│   └── seeders/
├── tests/
├── Dockerfile
├── compose.yaml
└── .env.example
```

**Definición de terminado:** repositorio descargable y ejecutable por el docente, pruebas de los cinco temas reproducibles, datos de demo listos, README actualizado con comandos reales y documento de Moodle con enlace al repositorio.

