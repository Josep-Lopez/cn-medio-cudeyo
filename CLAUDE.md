# CN Medio Cudeyo — Guía para Claude Code

## Stack
- **PHP 8.4** + Apache (via Docker)
- **MySQL 8** (via Docker)
- **Sin frameworks** — PHP puro, PDO, sessions nativas
- **Docker Compose** para entorno local

## Arrancar el proyecto
```bash
cd /home/lou/web-natacion-medio-cudeyo/cn-medio-cudeyo
docker compose up -d

# App:        http://localhost:8080
# phpMyAdmin: http://localhost:8081
# Admin:      admin@cnmediocudeyo.es / Admin1234!
```

## Estructura de directorios
```
cn-medio-cudeyo/
├── docker-compose.yml     ← PHP:8080, MySQL, phpMyAdmin:8081
├── Dockerfile             ← php:8.4-apache, pdo_mysql, mod_rewrite
├── schema.sql             ← Se ejecuta automáticamente al primer `up`
├── .env                   ← Credenciales BD (NO subir a git)
├── config/
│   └── db.php             ← PDO connection ($pdo global)
├── includes/
│   ├── auth.php           ← Helpers auth, session, flash, utils
│   ├── layout.php         ← render_header(), render_footer(), render_admin_layout()
│   ├── rfen.php           ← Helpers importación RFEN
│   ├── incidencias.php    ← Helpers dominio incidencias
│   ├── grupos.php         ← Helpers dominio grupos de entrenamiento
│   ├── competicion_entrenador.php ← Helpers competiciones del entrenador: convocatoria, mejor marca auto, mínimas (RFEN/propias), relevos
│   ├── records_relevos.php ← Récords de relevo manuales (vigente = mejor tiempo por relevo×piscina×M/F/X)
│   ├── logros.php         ← marca_logros()/logros_resumen(): ¿la marca es récord del club, marca de edad o mejor personal? (flash al guardar)
│   ├── avisos.php         ← Campanita: comentarios de competición sin leer (nadador ↔ staff), leídos por usuario e hilo
│   ├── entrenos.php       ← Helpers entrenos por grupo (subida fotos/PDF, visibilidad, avisos de nuevos)
│   ├── parciales.php      ← Coeficientes de parciales de la calculadora (config 'parciales_coef'; 50→2×25, 100→4×25, 200→4×50) + importación World Aquatics
│   └── encuestas.php      ← Helpers encuestas estilo Google Forms (ENC_TIPOS, validar, guardar, resultados, export)
└── public/                ← DocumentRoot de Apache
    ├── assets/
    │   ├── css/main.css   ← CSS global (variables, componentes, responsive)
    │   └── js/
    │       ├── calculadora.js ← FINA_TIMES, MINIMAS, calcularAQUA(), etc.
    │       └── encuesta-builder.js ← Editor de encuestas (modelo JS → preguntas_json)
    ├── index.php           ← Homepage pública
    ├── login.php           ← Acceso socios
    ├── logout.php          ← Destruye sesión
    ├── register.php        ← Desactivado: redirige a /contacto (altas solo por admin)
    ├── sobre-nosotros.php  ← Página estática
    ├── calculadoras.php    ← 3 calculadoras JS (AQUA, Mínimas, Parciales)
    ├── biblioteca.php      ← Carpetas colapsables con documentos
    ├── entreno_archivo.php ← Sirve fotos/PDF de entrenos (staff o nadador del grupo)
    ├── noticias/
    │   ├── index.php       ← Listado paginado (12/página)
    │   └── detall.php      ← Detalle noticia (?id=X)
    ├── admin/
    │   ├── usuarios.php    ← CRUD usuarios + aprobar/rechazar
    │   ├── cargos.php      ← Asignar/revocar cargos directiva (presidente, etc.)
    │   ├── marcas.php      ← Gestión marcas por liga > nadador
    │   ├── ranking.php     ← Ranking con filtros liga/prueba/piscina
    │   ├── noticias.php    ← CRUD noticias
    │   ├── config.php      ← Configuración (temporada, FINA, mínimas, parciales calculadora)
    │   ├── parciales_wa.php ← API JSON: campeonatos/pruebas/parciales de World Aquatics (una llamada por prueba)
    │   ├── contacto.php    ← Mensajes de contacto
    │   ├── comunicaciones.php ← Mensajes + encuestas: listado / editor (?nueva, ?editar) / resultados (?ver)
    │   ├── comunicacion_exportar.php ← Respuestas de encuesta a CSV (Excel, ';' + BOM)
    │   ├── rfen_buscar.php ← API búsqueda deportistas RFEN
    │   ├── rfen_importar.php ← Importar marcas desde RFEN
    │   ├── incidencias.php ← Listado + nueva + detalle + edit + eliminar
    │   ├── incidencia_descargar.php ← Descarga de adjuntos
    │   ├── ranking-edades.php ← Ranking por edad (Vista A top-10 + Vista B matriz)
    │   ├── records.php        ← Récords del club (mejor marca vigente por prueba×piscina×sexo) + gestión manual de récords de relevo
    │   ├── puntos-aqua.php    ← Ranking equipo por puntos AQUA (suma N mejores; filtro 1/2/3/4/8/18)
    │   ├── deportistas.php    ← Lista deportistas: asistencia temporada + mejor % mínima; filtros y orden por columna — entrenador
    │   ├── grupos.php         ← Grupos de entrenamiento (crear/editar/borrar, asignar/quitar nadadores) — entrenador
    │   ├── competiciones.php  ← Competiciones del entrenador: listado + pestañas Convocatoria / Relevos / Mínimas / Resultados / Datos
    │   ├── competicion_tiempo.php ← Detalle de tiempo + hilo de comentarios (staff, sin restricción de propiedad)
    │   └── entrenos.php       ← Entrenos: calendario mensual con objetivos privados semana/día (por defecto) / lista / nuevo / editar (texto + fotos/PDF; sin destinatarios = borrador)
    ├── directiva/
    │   ├── socios.php      ← Lista socios + cuotas (directiva ver; tesorero edita)
    │   ├── actas.php       ← Actas (directiva ve publicadas; secretario edita)
    │   └── cuestiones.php  ← Propuestas (cualquier socio crea; presidente decide)
    └── socio/
        ├── panel.php       ← Marcas personales + calendario
        ├── perfil.php      ← Perfil del socio + cambio contraseña
        ├── ranking.php     ← Ranking de la liga (con filtros)
        ├── incidencias.php ← Listado + nueva + detalle (solo propias visibles)
        ├── incidencia_descargar.php ← Descarga de adjuntos (con check)
        ├── ranking-edades.php ← Ranking por edad (Vista A top-10 + Vista B matriz)
        ├── records.php        ← Récords del club (mejor marca vigente por prueba×piscina×sexo)
        ├── puntos-aqua.php    ← Ranking equipo por puntos AQUA (suma N mejores; filtro 1/2/3/4/8/18)
        ├── comunicaciones.php ← Mensajes recibidos + responder encuestas
        ├── competiciones.php  ← Mis convocatorias (próximas/anteriores: pruebas, marca, mínima, relevos, comunicados) + mis tiempos de competición
        ├── competicion_tiempo.php ← Detalle de tiempo propio + hilo de comentarios (solo el dueño o admin)
        └── entrenos.php       ← Entrenos de mis grupos (solo los publicados tras entrar al grupo) y los enviados a mí; marca vistos
```

## Convenciones PHP

### Includes desde subdirectorios
```php
// Desde public/*.php (1 nivel de public/)
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/layout.php';

// Desde public/admin/*.php o public/socio/*.php (2 niveles)
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/layout.php';
```

### Session y Auth helpers (`includes/auth.php`)
```php
require_login()           // Redirige a /login.php si no logueado
require_admin()           // 403 si no es admin
require_cargo(['presidente','vocal',...]) // 403 si no tiene cargo (admin pasa)
current_user()            // Array de sesión o null
is_admin()                // bool
cargos_activos($uid=null) // ['vocal','tesorero',...]
user_tiene_cargo($cargo)  // bool
es_directiva()            // bool (presidente|secretario|tesorero|vocal)
cargo_label($cargo)       // 'Tesorero', etc.
cargos_limites()          // ['presidente'=>1, 'vocal'=>5, ...]

tiempo_a_segundos("1:05.43") // → 65.43 (float)
segundos_a_tiempo(65.43)     // → "1:05.43" (string)
format_prueba("50L")         // → "50 Libre"
format_liga("alevin")        // → "Alevín"

flash("Mensaje", "success")   // Guardar flash (success/danger/info/warning)
get_flash()                    // Recuperar y borrar flash
render_flash()                 // Imprimir HTML del flash
e($string)                     // htmlspecialchars() shorthand
```

### Layout helpers (`includes/layout.php`)
```php
render_header($title, $activePage)        // HTML head + navbar
render_footer()                            // footer + mobile menu JS
render_admin_layout($activePage, fn)       // Sidebar admin + main
render_directiva_layout($activePage, fn)   // Sidebar directiva + main
```

### $pdo (PDO global de config/db.php)
- Charset: utf8mb4
- Mode: ERRMODE_EXCEPTION, FETCH_ASSOC
- Siempre usar prepared statements

## Base de datos

**Nombre:** `cn_medio_cudeyo`

| Tabla | Descripción |
|-------|-------------|
| `users` | Socios y admins (bcrypt, estado, liga, sexo, **tipo_socio**, **fecha_nacimiento**, **tutor_user_id**) |
| `noticias` | Noticias publicables |
| `biblioteca` | Documentos por categoría |
| `marcas` | Marcas de natación (UNIQUE: user+prueba+piscina+temporada) |
| `config` | Par clave-valor (fina_times, minimas_rfen, temporada_activa) |
| `contactos` | Mensajes del formulario de contacto |
| `incidencias` | Incidencias del club (lesiones/conducta/operativas/justificantes) con estados y visibilidad por socio |
| `incidencia_adjuntos` | Ficheros adjuntos por incidencia (PDF/JPG/PNG, máx 5 MB, máx 5/incidencia) |
| `incidencia_comentarios` | Hilo de comentarios bidireccional (admin + socio asociado) |
| `cargos` | Cargos directiva (presidente/secretario/tesorero/vocal/responsable_menores/encargado_redes) con fecha_inicio/fin |
| `cuotas` | Cuotas socio por temporada (importe, estado: pendiente/pagada/exenta, fecha_pago, método) |
| `actas` | Actas de reuniones (fecha, título, contenido, autor, publicada) |
| `cuestiones` | Propuestas de socios (estado: propuesta/aprobada/rechazada, decision_por presidente) |
| `cuestion_comentarios` | Hilo de comentarios por cuestión |
| `grupos_entrenamiento` | Grupos de entrenamiento del entrenador (nombre, descripción) |
| `grupo_nadadores` | Relación N:N grupo↔nadador (un nadador puede estar en varios grupos) |
| `competicion_entrenador` | Competiciones registradas por el entrenador (nombre, lugar, fecha) — **no** confundir con `competiciones`/`competicion_resultados` de otra feature |
| `competicion_entrenador_tiempos` | Tiempos por nadador×prueba×competición, con parciales en texto libre. Los manuales crean también una fila en `marcas` (`marca_id`; se borra con el tiempo o cuando llega la oficial de RFEN) |
| `competicion_entrenador_convocados` / `competicion_entrenador_pruebas` | Nadadores convocados y sus pruebas; la mejor marca (ventana `marcas_desde/hasta`, sin tiempos de la propia competición) se guarda como foto y se recalcula al cambiar datos/mínimas |
| `competicion_entrenador_prueba_comentarios` | Hilo entrenador↔nadador por prueba inscrita. El objetivo va en `competicion_entrenador_pruebas` (`objetivo`, `objetivo_tiempo/seg`, `objetivo_estado`: NULL = automático, lo manual manda; `ce_estado_objetivo()`) |
| `competicion_entrenador_vistos` | Último comentario leído por usuario e hilo (`tipo` prueba/tiempo + `ref_id`); alimenta la campanita |
| `competicion_entrenador_minimas` | Mínimas propias de una competición (`minimas_fuente='propias'`): prueba × piscina × sexo × rango año nacimiento (gana el rango más estrecho) |
| `competicion_entrenador_relevos` / `competicion_entrenador_relevo_nadadores` | Relevos (4x50/100/200 L, 8x50 L, 4x50/100 X; M/F/X mixto mitad y mitad) con 4 u 8 postas (`relevo_num_postas()`, tiempo de posta opcional) y tiempo final opcional; estimado = suma mejores marcas |
| `comunicaciones` | Mensajes y encuestas (destinatario todos/liga/individual/**convocados** = `competicion_entrenador.id`, resuelto en vivo; encuestas: `fecha_cierre`, `cerrada`) |
| `encuestas_preguntas` / `encuestas_opciones` | Preguntas (tipos: opciones, casillas, desplegable, escala, texto_corto, texto_libre; `obligatoria`) y opciones (`es_libre` = «Otro») |
| `encuestas_respuestas` | Respuestas (casillas = varias filas por pregunta; escala en `valor`) |
| `encuestas_envios` | Quién ha respondido cada encuesta (UNIQUE comunicacion+user) |
| `competicion_entrenador_comentarios` | Hilo de comentarios privado entrenador↔nadador por tiempo |
| `entrenos` / `entreno_grupos` | Entrenos publicados por el entrenador (título, fecha, descripción) y grupos destino (N:N) |
| `entreno_nadadores` | Nadadores concretos a los que se envía un entreno (además de, o en vez de, grupos) |
| `entreno_archivos` | Fotos/PDF por entreno (JPG/PNG/WEBP/PDF, máx 10 MB, máx 10/entreno) en `public/uploads/entrenos/` (acceso directo denegado) |
| `entreno_objetivos` | Objetivos privados del entrenador en el calendario de entrenos (`tipo` dia/semana; semana = lunes; UNIQUE user+tipo+fecha). Entreno sin destinatarios = borrador solo del autor; `entrenos.compartido_at` marca cuándo se compartió (visibilidad para grupos) |
| `entreno_vistos` | Qué entrenos ha visto cada nadador (aviso de nuevos en navbar y panel) |
| `records_relevos` | Récords de relevo del club introducidos a mano (nadadores en texto libre `nadador1..8` + `parcialN` por posta, 5-8 solo en 8x50; `userN_id` si el nombre coincide con un socio → sale en su perfil; histórico, el vigente es el mejor tiempo) |
| `festivos` | Días festivos marcados a mano desde Pasar lista; cuentan como fin de semana en asistencia (`es_dia_extra()`) |

**Tiempo format:** Almacenado como `mm:ss.cc` string + `tiempo_seg` float para ordenar.

## Diseño

### Colores
```css
--blue:  #093FB4   /* Principal, botones */
--red:   #BF4646   /* Peligro, error */
--green: #16a34a   /* Éxito */
--text:  #111
--gray:  #888
--bg:    #f5f5f5
```

### Font
Inter (Google Fonts) + Arial fallback

### Breakpoints responsive
- 991px → Tablet (navbar hamburger, admin sidebar oculto)
- 767px → Mobile landscape
- 479px → Mobile

## Flujo de autenticación

1. Admin crea el usuario desde `/admin/usuarios.php` (registro público desactivado)
2. Admin aprueba desde `/admin/usuarios.php` → `estado = activo`
3. Login → sesión `$_SESSION['user']` con: id, nombre, email, rol, liga, sexo, estado
4. Admin → redirige a `/admin/usuarios`
5. Socio → redirige a `/socio/panel`

## Ligas (categorías)
`benjamin` · `alevin` · `infantil` · `junior` · `absoluto` · `master`

## Pruebas (18 pruebas)
`50L 100L 200L 400L 800L 1500L` (Libre)
`50E 100E 200E` (Espalda)
`50B 100B 200B` (Braza)
`50M 100M 200M` (Mariposa)
`100X 200X 400X` (Estilos)

## Estado de páginas

| Página | Archivo | Estado |
|--------|---------|--------|
| Inicio | `public/index.php` | ✅ |
| Login | `public/login.php` | ✅ |
| Registro | `public/register.php` | ✅ |
| Sobre nosotros | `public/sobre-nosotros.php` | ✅ |
| Calculadoras | `public/calculadoras.php` | ✅ |
| Biblioteca | `public/biblioteca.php` | ✅ |
| Noticias — Lista | `public/noticias/index.php` | ✅ |
| Noticias — Detalle | `public/noticias/detall.php` | ✅ |
| Admin — Usuarios | `public/admin/usuarios.php` | ✅ |
| Admin — Marcas | `public/admin/marcas.php` | ✅ |
| Admin — Ranking | `public/admin/ranking.php` | ✅ |
| Admin — Noticias | `public/admin/noticias.php` | ✅ |
| Admin — Config | `public/admin/config.php` | ✅ |
| Admin — Contacto | `public/admin/contacto.php` | ✅ |
| Socio — Panel | `public/socio/panel.php` | ✅ |
| Socio — Ranking | `public/socio/ranking.php` | ✅ |
| Socio — Perfil | `public/socio/perfil.php` | ✅ |
| Admin — Incidencias | `public/admin/incidencias.php` | ✅ |
| Admin — Cargos | `public/admin/cargos.php` | ✅ |
| Socio — Incidencias | `public/socio/incidencias.php` | ✅ |
| Directiva — Socios y cuotas | `public/directiva/socios.php` | ✅ |
| Directiva — Actas | `public/directiva/actas.php` | ✅ |
| Directiva — Cuestiones | `public/directiva/cuestiones.php` | ✅ |
| Socio — Ranking por edad | `public/socio/ranking-edades.php` | ✅ |
| Admin — Ranking por edad | `public/admin/ranking-edades.php` | ✅ |
| Socio — Récords del club | `public/socio/records.php` | ✅ |
| Admin — Récords del club | `public/admin/records.php` | ✅ |
| Socio — Puntos AQUA | `public/socio/puntos-aqua.php` | ✅ |
| Admin — Puntos AQUA | `public/admin/puntos-aqua.php` | ✅ |
| Admin — Grupos de entrenamiento | `public/admin/grupos.php` | ✅ |
| Admin — Competiciones | `public/admin/competiciones.php` + `competicion_tiempo.php` | ✅ |
| Socio — Mis competiciones | `public/socio/competiciones.php` + `competicion_tiempo.php` | ✅ |
| Admin — Entrenos | `public/admin/entrenos.php` | ✅ |
| Socio — Mis entrenos | `public/socio/entrenos.php` | ✅ |

## Pendiente / futuro
- [ ] Calendari: confirmar que el Google Calendar embed funciona
- [ ] Deploy en Hostinger/Railway/VPS
- [ ] Exportar ranking a CSV/Excel
