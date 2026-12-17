# Conexiones de compras para producción

**17 de diciembre.** El verificador admite `notification_lookup` únicamente para Google. Ante referencias desconocidas, WordPress valida primero el aviso y después consulta a Google. Si la compra confirmada pertenece al otro entorno, se acusa recibo sin guardar derechos. Las compras directas y las confirmaciones siguen rechazando el entorno incorrecto. Actualizar el verificador en ambos servidores antes de compartir el tema. Los fallos del proveedor se mantienen como errores reintentables. Los pasos de configuración externa requieren credenciales separadas y comprobar los destinos vigentes. Véase [el procedimiento actual](production-runbook.md).

## Recepción antes de abrir la contratación

Con `google.enabled=false` y `google.notifications_enabled=true`, solo se permiten las acciones de aviso y consulta de su entorno. Se requieren la cuenta de envío, la audiencia, la validación OIDC y las credenciales privadas de consulta. Los mensajes de prueba autenticados se confirman. Las referencias de otro entorno se confirman tras consultar Play. Una referencia del entorno propio devuelve 503 para reintento mientras las compras estén apagadas. Este modo no crea derechos ni expone productos, no confirma compras y no sustituye la reconciliación de pedidos reales. La entrega de Pub/Sub tiene retención limitada.

Actualizar el verificador privado y WordPress antes de activar este modo. Validar que la app sigue sin poder comprar y que el aviso de prueba oficial llega a ambos destinos. Para suspender la recepción, desactivar el indicador de avisos y revisar el destino en Pub/Sub. No retirar la suscripción de staging.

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
