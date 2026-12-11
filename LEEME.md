# Agua-cero · Monitoreo del agua escolar (CBTis 166) · XAMPP + phpMyAdmin

## Instalación (una sola vez)
1. Copia esta carpeta a `C:\xampp\htdocs\` y llámala **agua-cero**.
2. En el panel de XAMPP enciende **Apache** y **MySQL**.
3. Abre phpMyAdmin (http://localhost/phpmyadmin) > pestaña **Importar** (a nivel de servidor,
   sin entrar a ninguna base) > elige `sql/agua_cero.sql` > **Importar**.
   Esto crea la base de datos (se llama `simcra` por dentro; no hace falta cambiarlo) con las tablas y los 2 usuarios administradores.
4. (Opcional) Importa también `sql/datos_ejemplo.sql` para ver el sistema con datos de prueba.
5. Entra a **http://localhost/agua-cero/**

## Datos falsos para probar (150 días)
Importa `sql/datos_falsos.sql` en phpMyAdmin (reemplaza a `datos_ejemplo.sql`). Crea consumos, 16 fugas, pipas, mantenimientos,
lecturas, bitácora y el uso de hoy por área. Se puede importar varias veces: borra y regenera los datos de prueba (no toca usuarios ni cisternas).
Usuarios de prueba: director / Director2026 · tecnico1 / Tecnico2026 · tecnico2 / Tecnica2026 · docente1 / Docente2026 ·
alumno1 / AlumnoAna26 · alumno2 / AlumnoLuis26 · alumno3 / AlumnoSofia26 · pendiente1 / Pendiente2026 (queda pendiente de aprobar).

## Modificar el uso de hoy
En **Inicio** hay una gráfica de pastel (uso de hoy por área) y una de barras (últimos 7 días). Administrador y técnico ven el
formulario **Modificar el uso de hoy**: al guardar, el consumo de hoy se reemplaza por la suma de las áreas y todo se actualiza.

## ¿Ya tenías el sistema instalado?
Importa **solo** `sql/migracion.sql` en phpMyAdmin (no borra tus datos). Agrega las tablas nuevas, el estado y la foto de los usuarios.
Después reemplaza los archivos de la carpeta.

## Registrarse
En la pantalla de inicio de sesión, el botón **Registrarse** pide: foto de perfil (opcional), nombre, contraseña y tipo de usuario.
- El **nombre** y la **contraseña** no pueden repetirse con los de otro usuario.
- **Alumno** (también para docentes): la cuenta queda activa al instante.
- **Administrador, Director y Técnico**: la cuenta queda *pendiente* hasta que un administrador la apruebe en **Usuarios > Aprobar**
  (así nadie puede hacerse administrador por su cuenta).

## Roles
| Rol | Qué puede hacer |
|-----|-----------------|
| Administrador | Todo: usuarios, cisternas, pipas y costos, reportes, metas y bitácora |
| Director | Ver el inicio, los reportes, indicadores y gasto (solo consulta) |
| Técnico | Registrar consumo y niveles, atender fugas y registrar mantenimiento |
| Alumno / docente | Ver el inicio, reportar fugas con foto y ver sus propios reportes |

Los permisos se validan en el servidor (`api.php`), no solo en la pantalla.
Un administrador también puede crear usuarios, desactivarlos o cambiarles la contraseña desde **Usuarios**.

## Usuarios iniciales
| Usuario | Contraseña inicial |
|---------|--------------------|
| Evann   | Marck260829ñ       |
| Julian  | Julian1234         |

Cambiar una contraseña (en CMD, dentro de la carpeta agua-cero):

    C:\xampp\php\php.exe cambiar_clave.php Evann MiNuevaClave

Si tu MySQL tiene contraseña para root, ponla en `config.php`.

## Qué se guarda
Usuarios, roles y fotos de perfil, fugas (con foto e historial de estados), consumos, lecturas de nivel, cisternas,
abastecimientos (pipas/ayuntamiento y costo), acciones de mantenimiento, bitácora, meta de ahorro, número de alumnos y tema.

## Respaldo
phpMyAdmin > base `simcra` > **Exportar** (guarda el .sql) y copia la carpeta `uploads/` (fotos de fugas y de perfil).

## Versión de un solo archivo
`simcra.html` es la versión anterior de un solo archivo (sin servidor, datos en el navegador). **No incluye** el registro, los roles ni los módulos nuevos; usa la versión con XAMPP.
