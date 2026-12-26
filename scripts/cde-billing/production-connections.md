# Conexiones de compras para producción

**17 de diciembre.** El verificador admite `notification_lookup` únicamente para Google. Ante referencias desconocidas, WordPress valida primero el aviso y después consulta a Google. Si la compra confirmada pertenece al otro entorno, se acusa recibo sin guardar derechos. Las compras directas y las confirmaciones siguen rechazando el entorno incorrecto. Actualizar el verificador en ambos servidores antes de compartir el tema. Los fallos del proveedor se mantienen como errores reintentables. Los pasos de configuración externa requieren credenciales separadas y comprobar los destinos vigentes. Véase [el procedimiento actual](production-runbook.md).

## Recepción antes de abrir la contratación

Con `google.enabled=false` y `google.notifications_enabled=true`, solo se permiten las acciones de aviso y consulta de su entorno. Se requieren la cuenta de envío, la audiencia, la validación OIDC y las credenciales privadas de consulta. Los mensajes de prueba autenticados se confirman. Las referencias de otro entorno se confirman tras consultar Play. Una referencia del entorno propio devuelve 503 para reintento mientras las compras estén apagadas. Este modo no crea derechos ni expone productos, no confirma compras y no sustituye la reconciliación de pedidos reales. La entrega de Pub/Sub tiene retención limitada.

Actualizar el verificador privado y WordPress antes de activar este modo. Validar que la app sigue sin poder comprar y que el aviso de prueba oficial llega a ambos destinos. Para suspender la recepción, desactivar el indicador de avisos y revisar el destino en Pub/Sub. No retirar la suscripción de staging.

## Comprobación opcional del mismo aviso en dos destinos

Preparado el 26/12/2026 en desarrollo y validado con datos ficticios. Sin desplegar ni habilitar en los servidores. La comparación de dos destinos reales requiere autorización para ambos. La hora y el código HTTP por sí solos no prueban qué evento se procesó. Verificar primero que ambos destinos están suscritos al mismo tema, ya que el [identificador de Pub/Sub](https://docs.cloud.google.com/pubsub/docs/reference/rest/v1/PubsubMessage) es único dentro de un tema.

El diagnóstico está desactivado por defecto. Se ejecuta después de verificar la notificación de Google y consultar al proveedor. Solo registra la hora Unix, el entorno, una huella determinista del identificador y los datos del mensaje y el resultado. `persisted` acredita que se verificó y guardó el estado de la compra. Ese estado puede ser activo, pendiente, suspendido o caducado. `other_environment` acredita que el proveedor la clasificó como ajena al entorno receptor. No se registran el identificador original, el mensaje, las cuentas ni los recibos. Una consulta fallida, un aviso sin identificador, un mensaje de prueba sin transacción o una compra sin titular identificado no permiten certificar una pareja. La respuesta a Google no depende de la escritura del diagnóstico.

1. En un ensayo autorizado, preparar en cada destino un archivo vacío `google-notices.jsonl` junto a la configuración privada de facturación, fuera de la raíz pública, en un directorio restringido. Debe ser un archivo ordinario sin enlaces, de uso exclusivo del proceso de PHP, con permisos 0600. No sustituir evidencias de un ensayo anterior. El diagnóstico no crea archivos. El límite es 1 MiB.
2. Indicar en `CDE_GOOGLE_TRACE_START` el segundo Unix de inicio de la ventana controlada. Solo se admite la hora siguiente a ese instante. No modificar las ventas, el destino de las notificaciones, el proceso de verificación ni la renovación para capturar un evento. Identificar un intervalo breve y aislado de una operación de prueba conocida.
3. Comparar copias privadas de los dos archivos sin añadirlos al repositorio con `python3 scripts/cde-billing/compare_google_notices.py ARCHIVO_STAGING ARCHIVO_PRODUCCION INICIO_UNIX FIN_UNIX`. El resumen cuenta cada aviso una vez aunque se reintente. Código 0 si existe al menos una coincidencia y todos los avisos guardados en staging dentro del intervalo se descartaron en el otro destino. Código 1 si falta evidencia. Código 2 si los datos son contradictorios o inválidos. Si los dos destinos guardaron el mismo aviso, detener la certificación y revisar la incidencia.
4. Contrastar el resultado con el estado de la suscripción, el nivel de PMPro y una lección en staging, y con la ausencia de nuevos derechos de esa prueba en el otro destino. Si hubo varias operaciones simultáneas sin posibilidad de distinguirlas, repetir en un intervalo aislado. Quitar el indicador en ambos destinos y retirar los archivos temporales al concluir el ensayo autorizado. Conservar en el seguimiento solo fecha, recuentos y conclusiones.

Las pruebas locales están en `test_google_notice_trace.php` y `test_compare_google_notices.py`. La matriz de staging carga el verificador ficticio de `staging-notice-test.php` solo en un proceso privado de WP-CLI, con tablas temporales y configuración sintética. El ensayo no autentica avisos reales, no llama a Google ni cambia la instalación activa.

## Antecedentes

Preparación del 6 de octubre de 2026; ninguna conexión nueva activada. Catálogo: cde_mensual/mensual/P1M/nivel 11, cde_semestral/semestral/P6M/nivel 12, cde_anual/anual/P1Y/nivel 13; oferta prueba-7-dias. Mantener enabled=false hasta completar despliegue y comprobaciones.

## Google y notificaciones

El registro operativo de staging identifica el tema projects/espacio-sutil/topics/cde-play-staging y la suscripción cde-play-staging-push. Es información documental del 20 de septiembre; no se ha vuelto a consultar el estado de Cloud en esta sesión. El paquete org.espaciosutil.cde es compartido por las variantes internal y production. Antes de crear recursos, inspeccionar el tema configurado actualmente en Play, las suscripciones existentes, su OIDC, audiencia y política de caducidad.

Endpoint previsto: https://espaciosutil.org/wp-json/cde-mobile/v1/membership/notifications/google. Su audiencia OIDC debe coincidir exactamente. Mantener identidad de envío explícita, validación de firma y consulta autenticada a Google antes de modificar derechos. La cuenta de servicio de producción y su fichero privado quedan pendientes de resolver; no crear credenciales nuevas ni copiar la clave de staging de forma implícita. Plantilla sin secretos: config.production.example.json.

## Requisito detectado al revisar código

Membership::notification() consulta Google si una referencia no está registrada. google_snapshot() rechaza un testPurchase que no coincide con el entorno. Si se añaden dos suscripciones push al mismo tema, los avisos del otro entorno llegarán a ambas y actualmente producirán un error/reintento. Antes de conectar el segundo destino hay que diseñar y probar el descarte confirmado de avisos ajenos: sólo después de autenticar OIDC y consultar la compra con Google, nunca confiar en campos no verificados del mensaje ni aceptar una compra de prueba como real.

Criterios: aviso del entorno correcto actualiza el derecho; aviso autenticado de otro entorno se confirma sin escribir derechos; errores de autenticación, proveedor o red no se confunden con un aviso ajeno; compra directa con entorno incorrecto continúa rechazada. Conservar recuperación de compras antes de que la app envíe el recibo, notificaciones duplicadas y revocaciones. No retirar el destino de staging para evitar este problema.

## Servidor

Instalar verificador y dependencias fijadas fuera de web; configurar PHP-FPM y cron con los mismos paths privados y permisos mínimos. Preparar respaldo/restauración, instalar esquema, verificar endpoint autenticado y cron, habilitar Google después de revisar el conjunto. Apple permanece deshabilitado; Stripe web conserva sus condiciones y no se migra a Google.

## Respaldo real disponible

Creado en el servidor de producción, directorio privado /srv/www/espaciosutil.org/shared/cde-release-backups/20261006-pre-mobile. Contiene database.sql.gz, mobile-code.tar.gz, environment.env, release.txt y SHA256SUMS; archivos 0600. gzip y tar legibles; tres huellas verificadas en el servidor. Release respaldado 20261001071522; WordPress vivo 7.1.2. SHA-256 de base comprimida: d1db92234666e13ba7c4ca01da2b44d195830f83ef162a09049f835631e0cd7b; código móvil: 7acf9a784a1f9cdb2466374f6323078935bd52a767afd17ae602292cf82fe3de.

La configuración se copió desde current/.env, después de comprobar que shared/.env no existe. El respaldo no contiene toda la biblioteca multimedia ni sustituye una recuperación completa del sitio; cubre base, módulos afectados y configuración para esta entrega. No se ha transferido la base al Mac: revisión automática rechazó el traslado de datos privados y se ha solicitado autorización específica. La integridad del archivo no acredita todavía su restauración real. El ensayo anterior sólo restauró datos sintéticos con WordPress 7.0.3.
