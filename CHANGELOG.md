# Changelog

Tots els canvis importants del projecte queden anotats aquí.
Format basat en [Keep a Changelog](https://keepachangelog.com/ca/1.1.0/).

## [Sense publicar]

### Afegit
- Calendari d'entrenaments a `/admin/entrenos` (vista per defecte; la llista continua a «Lista»): objectius setmanals i diaris en text lliure, privats de cada entrenador, i els entrenos col·locats al seu dia.
- Entrenos en esborrany: si no es tria cap grup ni nedador, només el veu qui l'ha creat; es comparteix més tard triant destinataris (migració `044_calendario_entrenos.sql`).

## Historial anterior (des de git)

### 2026-12-13
- fix(competiciones): borrar también marcas sin enlazar de competiciones no oficiales
- feat(competiciones): tiempos de competiciones no oficiales fuera de ranking y perfil
- feat(competiciones): competición oficial y categorías (máster con edades en relevos)

### 2026-12-11
- feat(competiciones): 50 Libre Popular, calles según World Aquatics y puntos FINA

### 2026-12-08
- feat(series): programa de pruebas configurable y series generadas con botón
- feat(competiciones): convocatoria en borrador hasta publicarla y competiciones celebradas en gris
- chore(docker): exponer MySQL y phpMyAdmin solo en localhost
- feat(competiciones): pestaña Series con series de salida imprimibles
- feat(encuestas): permitir editar encuestas con respuestas conservándolas

### 2026-12-05
- fix: quitar comentarios de deportistas en competiciones y ocultar mínima en masters

### 2026-12-04
- feat(calculadoras): parciales configurables e importación de World Aquatics
- feat(calculadoras): parciales de 50m por estilo (P1/P2 a 25m)

### 2026-11-25
- feat(avisos): campanita con comentarios de competición sin leer

### 2026-11-24
- feat(entrenos): enviar entrenos a nadadores concretos
- feat(asistencia): todos los deportistas pueden apuntarse de lunes a viernes
- ci: deploy automático a DonDominio al subir a main
- feat(competiciones): objetivos y comentarios por prueba, resultado de relevos y buscadores

### 2026-11-22
- feat(marcas): avisos de récord, convocar por categoría y tiempos manuales en ranking

### 2026-11-03
- fix(uploads): imágenes de noticias/equipación daban 500 en producción
- feat(competiciones): borrar tiempos e importar resultados de RFEN

### 2026-10-30
- feat: comunicados a convocados y relevo 8x50 libre

### 2026-10-25
- feat(deportista): perfil en pestañas y récords individuales

### 2026-10-24
- fix(asistencia): permitir apuntarse en finde/festivo con falta verificada

### 2026-10-23
- docs: actualizar CLAUDE.md con competiciones, relevos y festivos
- chore(deploy): script de subida a DonDominio por FTPS
- fix(minimas): calcular la edad por temporada, no por año natural
- feat(records): récords de relevo introducidos a mano
- feat(competiciones): convocatoria, mejor marca, mínimas y relevos
- feat(asistencia): marcar días festivos desde Pasar lista

### 2026-10-10
- feat(auth): caducar la sesión tras 2 h sin actividad
- feat(deportistas): ocultar masters de la lista
- feat(deportistas): asistencia y % de mínima con filtros y orden
- feat(minimas): badge de % de aproximación a la mínima RFEN
- feat(entrenos): entrenamientos por grupo con fotos y PDF
- feat(asistencia): total anual de asistencia
- feat(asistencia): autorregistro del deportista pendiente de verificar
- feat(registro): desactivar registro público; altas solo por admin

### 2026-09-25
- feat(comunicaciones): encuestas estilo formulario con resultados y export CSV
- feat(deportista): editar asistencia haciendo clic en el calendario
- feat(deportista): filtros de temporada, prueba y piscina en marcas
- fix(asistencia): fin de semana suma como extra sin contar en el total
- feat(cargos): vicepresidente y acceso de encargado de redes a noticias
- feat(asistencia): calendario del socio y ficha de deportista
- fix(rfen): no marcar error si RFEN indica que no hay registros

### 2026-07-26
- fix(entrenador): excluir nadadores inactivos de grupos y competiciones
- feat(socio): detalle de tiempo de competición con hilo de comentarios propio
- feat(socio): listado de mis tiempos de competición
- feat(entrenador): detalle de tiempo de competición con hilo de comentarios
- feat(entrenador): página de gestión de competiciones y tiempos
- feat(competiciones): helpers de dominio para tiempos de competición del entrenador
- feat(asistencia): filtro por grupo de entrenamiento
- feat(entrenador): página de gestión de grupos de entrenamiento
- feat(grupos): helpers de dominio para grupos de entrenamiento
- feat(db): tablas grupos de entrenamiento y competicion_entrenador
- chore: ignora directorio .worktrees
- docs: plan implementación grupos de entrenamiento + competiciones entrenador
- docs: renombra tablas competicion_entrenador* para evitar choque con feature/competiciones
- docs: corrige spec entrenador para usar /admin/* en vez de área nueva
- docs: spec grupos de entrenamiento + competiciones con foro para entrenador
- feat(equipacion): interruptor "próximamente" para desactivar la tienda
- style(equipacion): separación superior en el layout del catálogo
- feat(equipacion): mostrar stock disponible y quitar tope fijo de cantidad
- fix(equipacion): responsive del catálogo + estado activo del navbar
- feat(equipacion): mover enlace Equipación del menú de perfil a la navbar
- fix(equipacion): excluir stripe_webhook del redirect 301 a URL limpia
- feat(equipacion): mostrar foto y permitir compra sin límite en bajo pedido
- fix(equipacion): derivar extensión de foto del MIME real, no del nombre subido
- feat(equipacion): subida de foto y checkbox bajo pedido en catálogo directiva
- feat(equipacion): helpers de stock ignoran artículos bajo pedido
- feat(equipacion): directorio de subida de fotos de producto
- feat(db): añadir imagen_url y bajo_pedido a equipacion_items
- docs: plan implementación foto de producto + bajo pedido (equipación)
- docs: spec foto de producto + artículos bajo pedido (equipación)

### 2026-07-24
- fix(equipacion): log paid-but-not-pendiente_pago webhook races para auditoría
- feat(equipacion): enlaces de navegación en sidebar directiva/admin y menú socio
- feat(equipacion): gestión de pedidos para directiva (entregar/cancelar)
- feat(equipacion): CRUD de catálogo (items + tallas + stock) para directiva
- feat(equipacion): historial de pedidos del socio + cancelación propia
- feat(equipacion): webhook Stripe (pagado/expirado, idempotente)
- feat(equipacion): endpoint de creación de Stripe Checkout Session
- fix(equipacion): validar stock real y tope de cantidad al añadir al carrito
- feat(equipacion): página socio catálogo + carrito
- feat(equipacion): helpers de carrito en sesión y reserva/reposición de stock
- feat: configuración Stripe (secret/publishable/webhook keys + APP_URL)
- build: quitar git innecesario de la imagen (solo unzip hacía falta)
- build: añadir Composer + stripe/stripe-php al Dockerfile
- feat(db): tablas equipacion_items/variantes/pedidos/lineas
- docs: plan implementación módulo de equipación
- fix(cargos): director_tecnico pierde acceso a cargos.php + rename a "Gestión Club"
- fix(cargos): ajustes verificacion manual director_tecnico/entrenador
- feat(layout): navbar + sidebar admin filtrados por cargo
- feat(directiva): director_tecnico ve actas/socios/cuestiones
- feat(admin): abrir admin/* a director_tecnico y entrenador
- docs: spec módulo de equipación (pedidos + pago Stripe)
- feat(auth): require_admin_area() + cargos director_tecnico/entrenador
- feat(db): add director_tecnico y entrenador al ENUM cargos
- docs: plan implementación cargos director técnico + entrenador
- docs: spec cargos director técnico + entrenador

### 2026-07-11
- feat: es_parcial en marcas + cron RFEN mejorado

### 2026-06-24
- feat: puntos AQUA, récords del club y rediseño categorías sobre-nosotros

### 2026-06-20
- feat(records): pestaña Récords del club + puntos AQUA

### 2026-06-13
- style(ranking-edades): rename tabs 'Por liga'/'Por edad' to 'Ranking'/'Marcas de Edad'

### 2026-05-31
- feat(ranking-edades): hide scroll buttons when matriz fits viewport
- feat(ranking-edades): short name + horizontal scroll buttons
- fix(ranking-edades): remove display:block override on cell anchors
- feat(ranking-edades): horizontal cell layout + default sexo='Todos'
- fix(ranking-edades): per-sex link in matriz cell + remove name truncation
- feat(ranking-edades): show best M and F in same matriz cell
- style(ranking-edades): drop year from matriz cells
- feat(ranking-edades): scroll-margin-top and year in block title
- feat(ranking-edades): scroll to clicked age block via #edad-N anchor
- style(ranking-edades): use full 4-digit year (2012) instead of abbreviated ('12)
- fix(admin/ranking-edades): capture \$current_year in render_admin_layout closure
- feat(ranking-edades): show year of birth above age in column headers
- refactor(ranking-edades): flip matriz orientation

### 2026-05-24
- fix(ranking-edades): cast nadador key to string for active match
- docs: add ranking-edades pages to CLAUDE.md inventory
- feat(admin): add ranking por edades (espejo socio)
- feat(socio): add ranking por edades (Vista A + Vista B)
- feat(admin/ranking): add 'Por edad' toggle in header
- feat(socio/ranking): add 'Por edad' toggle in header
- style: add CSS for ranking por edades
- feat(auth): add edad_deportiva() helper
- docs: add ranking-edades implementation plan
- docs: add ranking-edades design spec
- feat(socio): toggle 25m/50m en widget récords del club
- feat(admin): añadir sección Directiva en sidebar admin
- feat(socio): toggle 25m/50m en widget ranking del club
- feat(directiva): sistema de cargos, cuotas, actas y cuestiones

### 2026-05-23
- docs: añadir incidencias al inventario CLAUDE.md
- feat(incidencias): endpoint descarga de adjuntos para socio con check de permisos
- feat(incidencias): socio detalle (ver + comentar + adjuntos propios)
- feat(incidencias): socio crear nueva incidencia propia
- feat(incidencias): socio listado de incidencias propias
- feat(incidencias): admin eliminar incidencia con modal de confirmación
- feat(incidencias): endpoint descarga de adjuntos para admin
- feat(incidencias): admin acciones (estado, visibilidad, editar, comentar, adjuntos)
- feat(incidencias): admin vista detalle (campos + adjuntos + comentarios)
- feat(incidencias): admin crear nueva incidencia + adjuntos opcionales
- feat(incidencias): admin listado con filtros + paginación + badges
- feat(incidencias): entradas de navegación en admin y socio
- feat(comunicaciones): renderizar botón 'Ver detalle' si link_url existe
- fix(incidencias): limpiar fichero huérfano si falla INSERT del adjunto
- feat(incidencias): helpers de dominio (CRUD + adjuntos + notif)
- feat(incidencias): migración SQL + directorio uploads protegido
- docs: plan de implementación incidencias (15 tareas)
- docs: spec sistema gestión de incidencias
- chore: ignorar .agents/ y skills-lock.json
- feat: opción "Todos" por defecto, buscador y FAB en asistencia

### 2026-05-17
- fix: desglose TOP 3 / TOP 10 por piscina en panel del socio
- docs: plan de implementación competiciones + fichas nadador (13 tareas)
- docs: actualizar spec a arquitectura de subdominio independiente
- docs: aclarar política de colisión de slugs en spec
- docs: spec competiciones + fichas nadador (subset SplashMe)

### 2026-05-10
- fix: IDOR en comunicaciones, sortUrl top10 perdido, autologin tutor trap
- feat: primer login obligatorio, récords del club, panel mejorado, tabla usuarios compacta

### 2026-04-26
- feat: RFEN improvements, ranking overhaul, Instagram widget, junior/absoluto split
- feat: add CLI script for automated RFEN import of all users
- rfen_importar: use shared helpers from includes/rfen.php, extend seasons to 2012
- feat: extract RFEN helpers and import logic to includes/rfen.php
- migration 006: drop lliga column from marques table
- soci/ranking: filter and display category from users table
- admin/ranking: filter and display category from users table
- rfen_importar: stop saving lliga per mark on import
- admin/marques: remove lliga from marks CRUD and UI
- schema: remove lliga column from marques table

### 2026-04-04
- Update admin flows, rankings, and RFEN import

### 2026-03-13
- Afegir imatges i .htaccess de config
- Millores UI: stats centrades, hamburger icon, filtres responsive i dades reals

### 2026-03-08
- Delete CNAME
- Update CNAME
- Create CNAME

### 2026-03-06
- Initial commit
