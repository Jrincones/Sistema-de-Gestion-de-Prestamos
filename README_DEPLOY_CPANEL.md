# Sistema de Gestión de Préstamos (PHP + MySQL)

Requisitos recomendados:
- PHP 7.4+ (ideal PHP 8.x)
- MySQL / MariaDB (cPanel)
- Extensión PDO MySQL habilitada (normal en cPanel)

## 1) Subir archivos a cPanel

Opción A (File Manager):
1. Entre a **cPanel → File Manager**.
2. Vaya a `public_html/`.
3. Cree una carpeta (por ejemplo) `prestamos/`.
4. Suba **todo el contenido** de esta carpeta del proyecto dentro de `public_html/prestamos/`.

Opción B (FTP):
1. Conéctese por FTP a `public_html/`.
2. Suba la carpeta `prestamos/` completa.

URL típica:
- Si lo sube a subcarpeta: `https://SU-DOMINIO.com/prestamos/`
- Si lo sube al root: `https://SU-DOMINIO.com/`

## 2) Crear base de datos y usuario (cPanel)

1. Abra **cPanel → MySQL Databases**.
2. Cree una **Base de datos** (ej: `suusuario_prestamos`).
3. Cree un **Usuario MySQL** y su contraseña.
4. En **Add User To Database**, asigne el usuario a la base de datos.
5. Marque **ALL PRIVILEGES** y guarde.

## 3) Importar el SQL desde phpMyAdmin

1. Abra **cPanel → phpMyAdmin**.
2. Seleccione su base de datos a la izquierda.
3. Vaya a la pestaña **Import**.
4. Seleccione el archivo: `database.sql` (incluido en el proyecto).
5. Ejecute el import.

Esto crea todas las tablas. El usuario inicial se crea automáticamente desde `install.php`:
- por defecto: usuario `admin`
- contraseña: se genera automáticamente (se muestra una sola vez al finalizar la instalación)

Opcional (más control):
- Defina variables de entorno en su hosting (si su cPanel lo permite):
  - `APP_ADMIN_USER`
  - `APP_ADMIN_PASS`

## 4) Configurar la conexión (muy importante)

Edite el archivo:
`config/config.php`

Cambie estas variables:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'NOMBRE_BASE_DE_DATOS');
define('DB_USER', 'USUARIO_BD');
define('DB_PASS', 'PASSWORD_BD');
```

### BASE_URL (si está en subcarpeta)
En el mismo archivo:
```php
define('BASE_URL', '/prestamos/');
```
Si está en el root del dominio, use:
```php
define('BASE_URL', '/');
```

## 5) Entrar al sistema

Abra en el navegador:
- `https://SU-DOMINIO.com/prestamos/`

Luego:
1. Inicie sesión con las credenciales mostradas por el instalador.
2. Entre a **Credenciales** y cambie el usuario/contraseña.

## 6) Flujo de uso

1. **Clientes** → crear cliente.
2. En el listado de clientes: **Nuevo préstamo**.
3. El sistema registra el mes inicial con:
   - intereses = capital × (%/100)
   - total = capital + intereses
4. En **Dashboard** o **Historial**, use **Registrar abono / generar**:
   - nuevo capital = total anterior − abono
   - aplica nuevamente el % sobre el nuevo capital para obtener interés y total del nuevo mes
   - si el cliente no paga: registre abono **0** → se genera el siguiente mes con interés sobre el total anterior (interés sobre interés)

## 7) Exportación (Excel/PDF)

En el **Historial** de cada préstamo hay botones:
- **Exportar Excel (CSV)**: descarga `.csv` (Excel lo abre sin problemas)
- **Exportar PDF**: PDF simple sin librerías externas (ideal para hosting compartido)

## Notas de seguridad

- Todas las consultas usan **PDO con sentencias preparadas** para reducir riesgo de inyección SQL.
- El sistema usa sesiones y token CSRF en formularios.
- Hay `.htaccess` para evitar listado de directorios y proteger carpetas `config/` e `includes/` (si su hosting lo permite).
