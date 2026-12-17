# Instalación móvil en producción: procedimiento preparado

## Procedimiento vigente · 17 de diciembre de 2026

Usar un checkout limpio de `origin/main` y verificar el mismo SHA en staging antes de producción. Trellis configura en producción las rutas de configuración, verificador, intérprete y `CDE_MOBILE_ACTIVATION_FILE` bajo `shared/cde-billing`. Mantener ausentes el marcador `api-enabled` y la variable heredada `CDE_MOBILE_ENABLED` durante la primera instalación. Dejar los proveedores deshabilitados y comprobar que el catálogo está en modo production.

El ensayo de recuperación de diciembre restauró las 69 tablas del respaldo real en MariaDB sin red, sobre un socket privado y con las URL efectivas de Bedrock. Se comprobó cada tabla, se ejecutó el instalador dos veces y se compararon las cinco definiciones de tablas y las sumas de usuarios, metadatos, niveles de alumnos y pedidos. Se confirmó un único evento de reconciliación. Para futuras migraciones repetir con copia reciente. Ejecutar el instalador de producción desde una carpeta privada que no contenga copias de los módulos del ensayo para que cargue los módulos de la release.

Tras verificar estructura, índices, versiones y cron, crear el archivo privado `api-enabled` en la ruta declarada. Validar el acceso anónimo, el acceso con sesión y la web. Para desactivar la API, renombrar el marcador y confirmar que las rutas desaparecen. Conservar configuración, tablas y derechos. Si se revierte la entrega de Trellis, restaurar también el verificador anterior y retirar únicamente el evento nuevo si procede. La activación técnica de cada tienda se hace por separado.

## Registro histórico de octubre

Estado 2026-10-06: preparado localmente; no ejecutado ni desplegado. Requiere aprobación del despliegue concreto. La API está deshabilitada y no existen tablas móviles en el servidor auditado. Preparar las tablas no activa por sí solo la API ni los proveedores.

## Evidencia de lectura

Host `ubuntu-s-1vcpu-1gb-lon1-01`, dirección `134.209.21.17`, release `/srv/www/espaciosutil.org/releases/20261001071522`, URL `https://espaciosutil.org/`, WP_ENV `production`, PHP 8.4.18, PMPro 3.8.6, usermeta InnoDB, sodium y proc_open disponibles. El cargador y trece módulos móviles están presentes. No hay configuración billing en el entorno ni reconciliación programada. La ruta pública de membresía devuelve `rest_no_route` (404). No se han consultado credenciales ni datos personales de alumnos.

## Preparación y precondiciones

1. Comparar hashes y revisar el conjunto completo de módulos móviles y el trial web con staging. Conservar cambios no relacionados con esta entrega.
2. Obtener un respaldo completo de base de datos y código/configuración privados, fuera de web, con permisos restrictivos; comprobar su restauración en un entorno aislado. Registrar fecha, ruta, checksum y prueba de restauración. El control de checksum del instalador no acredita recuperabilidad.
3. Desplegar el conjunto revisado con la API aún deshabilitada. Los cambios de instalación afectan a `storage.php`, `membership.php` y su nueva dependencia `installation.php`; desplegar la dependencia antes que sus consumidores o mediante un cambio de release atómico.
4. Conservar `prepare-production.php` fuera de web. Puede ejecutarse desde el repositorio o una ruta privada: resuelve los módulos mediante ABSPATH en el servidor Bedrock. Ejecutar primero `wp eval-file /ruta/privada/prepare-production.php check` como usuario web en el directorio current. El modo predeterminado también es check y no invoca migraciones.
5. Revisar el informe. Cualquier host, URL o entorno distinto aborta; API/proveedores habilitados, falta de InnoDB/sodium/proc_open o configuración ilegible también abortan. No eliminar esas comprobaciones para continuar.

## Migración, sólo tras aprobación

Ejecutar como usuario web con `CDE_MOBILE_INSTALL_TARGET=production:espaciosutil.org`, `CDE_MOBILE_BACKUP_FILE` apuntando al respaldo privado y `CDE_MOBILE_BACKUP_SHA256` igual a su huella revisada: `wp eval-file /ruta/privada/prepare-production.php apply`. No introducir secretos en estos argumentos. La instalación crea o ajusta únicamente tablas `cde_mobile_*`, guarda versiones de esquema y programa la reconciliación. No modifica suscripciones PMPro/Stripe ni importa fixtures.

Comprobar definición, índices y motor de las cinco tablas, opciones de esquema, programación y una segunda ejecución idempotente en una copia de producción aislada antes de aplicar al servidor. Estas verificaciones SQL reales siguen pendientes; los tests unitarios de destino no las sustituyen. Ante fallo parcial, detener la activación y conservar el informe; no borrar tablas ni reintentar a ciegas.

## Activación posterior

Preparar por separado el verificador Python y dependencias fijadas fuera de web, credenciales privadas, configuración production y catálogo aprobado. Google exige notificaciones OIDC y audiencia del endpoint de producción; diseñar la suscripción Pub/Sub adicional sin retirar la de staging. No aceptar compras testPurchase en producción para simplificar QA. La prueba de compra de producción necesita un procedimiento expresamente aprobado; el estado de tester de Google no convierte el cargo simulado en compra real.

Habilitar API y compras en pasos separados después de revisar el despliegue. Verificar sesión, autorización de contenido, membresía web, correo, progreso, cuestionarios y gestión de cuenta. Mantener compras deshabilitadas hasta verificar notificaciones y reconciliación. No copiar cuentas ni sesiones sintéticas ni configurar claves sandbox como live.

## Reversión

Deshabilitar API/proveedores, recuperar el release y configuración anteriores y retirar sólo el evento de reconciliación móvil si fue creado por esta entrega. Conservar tablas y referencias de compras; nunca borrar registros financieros en un rollback. Si ya hubo usuarios móviles o compras, revisar compatibilidad antes de restaurar una base completa: no sobrescribir nuevos datos de alumnos con el respaldo previo.

## Verificación local

`php scripts/cde-billing/test_installation.php`: diez casos, incluidos CLI obligatorio, host/entorno/URL incorrectos y falta de confirmación de destino. `test_domain.php`: 27 comprobaciones; `test_shared_trial.php`: 24 comprobaciones. Sintaxis PHP correcta en los archivos modificados y script de preparación. No acredita instalación SQL real ni recepción de notificaciones.

## Comprobación adicional del 6 de octubre

El respaldo se valida ahora en Installation::assertAllowed(), por lo que también se exige al invocar directamente Schema::install() o Membership::install() en producción. Debe ser un archivo legible de al menos 1024 bytes, con permisos sin acceso de grupo/otros, fuera del árbol web resuelto y con SHA-256 coincidente. Se añaden siete casos de prueba: archivo válido, huella incorrecta, archivo ausente, ubicación web, raíz web inexistente, directorio y permisos públicos.

No se pudo iniciar la prueba SQL aislada: Docker Desktop declara estar arrancado, pero su socket no responde y el reinicio oficial agotó el tiempo de espera sin detener tres procesos com.docker.backend. No se forzaron procesos ni se utilizó una base de datos existente como alternativa. Recuperar el motor local y ejecutar la instalación repetida y restauración antes de aprobar el despliegue. Ningún resultado de esta sesión acredita aún esas dos pruebas.

## Ensayo SQL completado después de recuperar Docker

El usuario completó el arranque de Docker. Se usaron exclusivamente contenedores `cde-migration-db-20261006` y `cde-migration-wp-20261006`, red Docker interna sin puertos publicados, MariaDB 10.11 y WordPress 7.0.3 con PHP 8.3. La base `cde_synthetic` contiene una instalación vacía y una revisión sintética; no se copió producción. La identidad de host y URL de producción se reprodujo dentro del contenedor aislado para ejercitar los controles del instalador. Esto no es una conexión al servidor real. Producción usa PHP 8.4.18, por lo que este ensayo no acredita equivalencia completa del runtime.

Se ejecutó prepare-production.php check, se respaldó la base y se ejecutó apply. La segunda ejecución reveló un error de dbDelta al interpretar tres índices de sesiones declarados en una línea. Se separaron PRIMARY KEY y los dos UNIQUE KEY en líneas propias. Tras la corrección, la fixture migration-check.php confirma cinco tablas InnoDB, definición SQL sin cambios al repetir instalación, conservación de la revisión sintética, los tres índices esperados y un único evento de reconciliación. La ejecución no produjo errores en stderr.

Se restauraron before.sql y after.sql en bases temporales distintas. La primera conserva el usuario sintético y no contiene tablas móviles; la segunda conserva todos los recuentos de tablas y la revisión sintética de valor 7. Resultados no sensibles en evidence/migration-2026-10-06.json y evidence/restore-2026-10-06.json. Los dumps permanecen sólo en /private/tmp/cde-migration-20261006/backup, con permisos 0600, y no se versionan.

Pendiente antes de desplegar: respaldo y restauración comprobados del sitio real, revisión del conjunto exacto a desplegar, configuración privada de proveedores y validación con el runtime de destino. El ensayo sintético cierra el bloqueo local de la migración; no autoriza ni acredita despliegue o cobros reales.
