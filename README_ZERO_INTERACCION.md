# ¿“Cero interacción” real en cPanel? (Explicación clara)

Tu idea (“dar en **Restaurar copia de seguridad** y que TODO quede al 100%”) **solo es 100% posible** si tu cPanel/proveedor te permite restaurar una **copia completa de cuenta** que incluya:
- Archivos (home/public_html)
- Base de datos MySQL
- Usuarios MySQL y permisos

En muchos hostings compartidos, la opción de restaurar:
- **solo restaura archivos**, o
- restaura un **.sql** pero **NO crea** la base de datos/usuario automáticamente,
porque **crear bases de datos/usuarios** lo controla cPanel (no PHP).

## Solución práctica (mínima interacción, casi “1 clic”)

Se añadió un **instalador automático**:
- `install.php`

Con esto, el flujo queda así:
1) Restauras/subes archivos del proyecto
2) Abres la web y el sistema ejecuta `install.php` automáticamente
3) `install.php` crea tablas y datos (incluye usuario inicial)

### La única parte que puede requerir 1 acción humana
Si tu hosting no permite crear la base de datos desde PHP, tendrás que crear:
- la base de datos
- el usuario MySQL
- asignar permisos

Eso se hace una sola vez en **cPanel → MySQL Databases**.

## ¿Cómo saber si tu cPanel permite “Full Restore”?

En cPanel busca:
- **Backup Wizard** → Restore
  - si solo ves “Home Directory / MySQL Databases”, normalmente NO es restore completo de cuenta
- “Restore a Full Backup / Full Account Backup Restore”
  - esto suele requerir permisos especiales (proveedor / reseller / root)

