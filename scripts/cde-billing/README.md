# Membresías móviles: verificador privado y comprobaciones

Para desplegar, seguir el [procedimiento de producción](production-runbook.md) y la [separación de proveedores](production-connections.md). La instalación desde WP-CLI admite staging y, con controles de destino y respaldo, producción.

Actualización 2026-09-19: prueba compartida Google/web implementada y validada con cuentas sintéticas en staging; proveedores deshabilitados. Ninguna prueba de este directorio demuestra una transacción auténtica de Apple, Google o Stripe.

## Ensayo aislado y control de staging

Para comprobar el contrato de respuestas, ejecutar la matriz con `CDE_MATRIX_CONTRACT=1` y dirigir su salida a `scripts/validate-memberships.py --matrix` del proyecto móvil. La opción añade líneas `CDE_MATRIX_STATE` con estados generados en las tablas temporales. Sustituye el identificador de cuenta por el valor fijo del validador. El modo normal mantiene la salida resumida. Incluir `staging-notice-test.php` junto a la matriz y `google-notice-trace.php` entre los módulos de la copia privada. Comprobar la salida correcta de ambos procesos, la retirada de las cuentas temporales y que existan ejemplos con y sin cambio previsto. No suministrar datos de cuentas reales al validador.

Ejecutar `bash scripts/cde-billing/staging-matrix.sh` desde una copia privada del repositorio en el servidor de staging. Requiere WordPress y PMPro instalados, los tres niveles y una lección activa. Usar una ruta temporal privada fuera de la raíz pública y retirarla después. El proceso carga los módulos candidatos solo en WP-CLI. Usa tablas temporales de la conexión, un catálogo ficticio, verificador externo desactivado y transporte web simulado. No ejecuta la cola general ni dispara compras. Una salida distinta de cero invalida el ensayo.

Ejecutar `wp eval-file /ruta/privada/staging-health.php --skip-themes --quiet` desde el directorio activo de WordPress de staging. Es una lectura agregada. El código 2 indica una incidencia y el 0 indica que ninguno de los umbrales se ha superado. Revisar cualquier error de ejecución por separado. El control detecta programación ausente o atrasada más de cinco minutos, compras sin verificar durante más de quince minutos, estados activos o en gracia vencidos hace al menos cinco minutos, solapamiento de derechos nativos, conflictos registrados o filas de otro entorno. Un pago pendiente reciente se cuenta sin activar la alarma. No ejecuta avisos, reparaciones ni llamadas a las tiendas.

## Arquitectura

La app envía únicamente una referencia de compra. WordPress controla la cuenta, el producto permitido, el entorno y la persistencia; `store_verify.py` consulta al proveedor mediante su biblioteca o API autenticada. Una notificación autenticada provoca otra consulta al proveedor y no concede acceso por sí misma. Las referencias se cifran con libsodium y se vinculan a una única cuenta, también después de eliminarla. No se crea una suscripción Stripe para una compra de tienda.

Los derechos nativos se incorporan al filtro de niveles de PMPro. Una revocación retira ese derecho, conservando cualquier membresía web independiente. La reconciliación usa el evento `cde_mobile_reconcile_memberships`, un máximo de veinte filas por ejecución y vencimientos verificados; un fallo de red no prolonga el acceso. Las operaciones de usuario comparten el bloqueo del módulo de cuenta para evitar carreras con el borrado o cambio de contraseña.

## Configuración privada

Copiar `config.example.json` fuera del directorio web y guardar allí las claves con permisos restrictivos. Dejar `enabled: false` hasta disponer de cuentas, productos, precios aprobados y credenciales sandbox. PHP y el cron necesitan `CDE_BILLING_CONFIG_FILE`, `CDE_BILLING_PYTHON` y `CDE_BILLING_VERIFIER`. Instalar `requirements.txt` en un entorno Python aislado; el proceso verificador no expone un servicio HTTP ni registra claves o recibos.

Apple necesita bundle, grupo de suscripción, productos, clave de App Store Server API y certificados raíz oficiales. Google necesita package, productos/base plans, cuenta de servicio de Play y configuración OIDC de Pub/Sub. El catálogo relaciona cada producto con los niveles PMPro 11, 12 o 13; no fijar precios en cliente. Los avisos usan `/wp-json/cde-mobile/v1/membership/notifications/apple` y `/google` respectivamente; sus rutas requieren acceso de red autorizado y TLS además de validación de firma.

Stripe utiliza una credencial separada del mismo entorno. Actualmente sólo permite consultar una suscripción propia y cambiar `cancel_at_period_end`, con contraseña actual. La excepción de red en staging no admite cargos, reembolsos ni modificación de precios. El cambio de plan web queda pendiente del criterio comercial y de su integración comprobada con PMPro. No usar la clave live de producción para resolver la falta de sandbox.

## Comprobaciones reproducibles

Desde la raíz del repositorio:

```sh
php scripts/cde-billing/test_domain.php
PYTHONDONTWRITEBYTECODE=1 /ruta/venv/bin/python -m unittest discover -s scripts/cde-billing -p 'test_*.py'
```

`staging-test.php` y `stripe-staging-test.php` se ejecutan exclusivamente con `wp eval-file` en `/srv/www/espaciosutil.org/current` del host `espacio-sutil-staging`. Ambos rechazan otros entornos. Crean alumnos temporales, limpian sus datos y no operan sobre suscripciones existentes. El primero captura correo y verifica rutas REST, acceso, persistencia y eliminación; el segundo sustituye el transporte HTTP por respuestas sintéticas y no conecta con Stripe. Copiar los guiones temporalmente fuera de `web/` y eliminarlos después de la ejecución.

Resultados registrados: 27 comprobaciones PHP, 9 Python, 34 integración WordPress y 8 Stripe simulado. La integración Python carga el verificador JWS real de Apple para rechazar un payload no firmado, pero no aporta una firma válida sandbox.

Antes de activar compras faltan transacciones auténticas de tiendas, notificaciones, restauración, renovaciones, cambios de plan, reembolsos y revocaciones, además del envío real del código de correo. El cliente debe probarse en dispositivos físicos. No hay APK nueva ni distribución mediante tiendas o TestFlight en esta preparación.

## Despliegue y reversión

Instalar dependencias PHP antes del cargador y de las rutas que las utilizan; validar sintaxis, conservar copia previa y comprobar hashes. El verificador y su entorno Python permanecen fuera de `web/`. `Membership::install()` añade una tabla propia sólo desde WP-CLI en un destino validado por `Installation`.

Antes de revertir código, cerrar ventas. Usar una revisión compatible con los derechos existentes y verificar que se mantienen el verificador, las notificaciones y el cron. Conservar la tabla y sus referencias para auditoría; no borrar compras o registros financieros como parte del rollback. Los recibos de despliegue, arquitectura, contrato y pruebas están documentados en el repositorio de la app, `docs/api/membresias-v1.md` y `docs/entregas/membresias-preparacion-2026-09-07.md`.

## Prueba compartida (19 de septiembre)

El catálogo Google requiere `trial_offer_id`, `billing_period` y los identificadores de producto/plan/nivel. La oferta en Play debe tener siete días gratis y el precio recurrente aprobado. La configuración de ejemplo permanece desactivada y no contiene credenciales. El catálogo devuelto conserva productos sin política válida para permitir restauraciones, pero `trial: null` impide iniciar compras. Las altas Apple quedan bloqueadas hasta implementar y validar una elegibilidad equivalente; restauración y gestión se conservan.

La selección publicada es `trial: {eligible, days: 7, offer_id}`. La intención exige el `offer_id` explícito de Google; vacío significa plan normal. No se sustituye una prueba por pago cuando cambia la elegibilidad. El verificador autenticado conserva `offer_id` y `trial_used`; esta última requiere que la compra con la oferta configurada haya comenzado. Una operación pendiente o cancelada antes de comenzar no consume nada.

`SharedTrial` usa la misma meta `espaciosutil_pmpro_trial_used` que PMPro y una huella de referencia adicional para restaurar sin repetir la prueba. El consumo y el derecho nativo se confirman dentro de la misma transacción InnoDB y bajo el bloqueo de usuario. Se rechaza otra referencia gratuita, incluso si caducó o se revocó la anterior. Las operaciones web se comprueban con la firma real de los hooks PMPro: primero un argumento; después de autenticar/crear usuario, `pmpro_checkout_order_creation_checks` reserva antes de crear la orden.

La reserva no consume la prueba. El protocolo 2 exige una única apertura durante 24 horas, también con el mismo plan y en cambios. Una cancelación inequívoca puede liberar la reserva nativa propia mediante su UUID. Si el resultado es incierto se restaura. Una compra pendiente verificada queda protegida aun después de caducar la reserva. Una prueba verificada incompatible se registra en la cuenta con huella, fecha y motivo, sin recibos en claro. Revisar la incidencia antes de autorizar otra alta. No reasignar, cancelar ni cobrar automáticamente.

## Fase 1 de contratación · 23/12/2026

El permiso de vender es independiente de la capacidad de verificar. Para cerrar las altas y cambios basta con quitar o desactivar `google.sales_enabled`. Mantener `enabled`, la configuración de avisos, las claves, los productos y el cron cuando se requiera recuperar o mantener derechos. Apple permanece cerrada en esta fase. Los clientes anteriores conservan la restauración y no pueden obtener una autorización de venta.

Los pedidos CDE de otro entorno explícito se excluyen. La comprobación de Stripe Checkout es de solo lectura y requiere `stripe.checkout_checks_enabled`, `secret_key_file` y entorno coincidente. Es independiente del permiso de gestionar renovaciones. Solo se excluye un token de Stripe verificado como caducado y sin pagar, sin suscripción, factura ni intentos de pago o configuración. La comprobación positiva se conserva 24 horas por sesión, titular y pedido. Clave ausente, errores, revisión y datos incompletos conservan el bloqueo. No se altera el pedido.

El cron de staging ejecuta cada cinco minutos desde el directorio `current` la orden `/usr/bin/flock -n /srv/www/espaciosutil.org/shared/cde-billing/reconcile.lock /usr/bin/wp cron event run cde_mobile_reconcile_memberships --quiet`. Usar el `wp-cli.yml` de la versión activa. Comprobar dos ciclos automáticos antes de validar el ensayo independiente del controlador con una referencia sintética.

Las pruebas CLI de staging se lanzan desde `current`, sin compras nativas preexistentes y bajo el mismo bloqueo de reconciliación. Copiar estos scripts a una carpeta privada fuera de la raíz pública. Ejecutar `wp eval-file "$B/staging-test.php"`, `wp eval-file "$B/stripe-staging-test.php"` y `CDE_MU_TEST="$(realpath web/app/mu-plugins)" wp eval-file "$B/staging-race.php" "$B/staging-race.php"`. Comprobar que no persisten cuentas temporales, pedidos ni filas nativas. La prueba concurrente usa tres procesos independientes y una barrera de arranque.

### Ensayo aislado con suscripciones de prueba ya registradas

Para validar únicamente los candidatos de `membership.php` y `stripe-membership.php` junto a los módulos instalados, preparar en staging un directorio privado que conserve sus rutas relativas en `site/web/app/mu-plugins/cde-mobile/` y las de los tres ensayos PHP anteriores en `scripts/cde-billing/`. Incluir allí el lanzador y usar `bash scripts/cde-billing/staging-isolated.sh`. El proceso crea una copia temporal de los módulos para WP-CLI. Cada conexión usa una tabla temporal con el esquema de las suscripciones y sin filas anteriores. La prueba de concurrencia comparte las reservas de una sola cuenta ficticia mediante los metadatos de WordPress. No se debe ejecutar desde el servidor web ni usar para validar cambios en otros módulos. Comprobar al terminar la limpieza de cuentas, pedidos y contratos de ensayo y la conservación de los registros anteriores.

El ensayo intercepta HTTP y correo y usa datos sintéticos. El permiso de ventas de Apple exige `sales_enabled` explícito, independiente del verificador. La modalidad de ensayo separado sigue exigiendo su cuenta ficticia y `rehearsal_enabled`. La respuesta de Stripe debe confirmar estado y renovación. Ante ausencia o discrepancia, volver a consultar antes de repetir una operación.

## Ejecución del verificador y notificaciones Google

El verificador debe ejecutarse mediante el lanzador fijo `python-runner`, instalado junto al entorno privado fuera de `web/`. Esto permite conservar la restricción `open_basedir` de PHP-FPM. Los diagnósticos se capturan en memoria; una salida no JSON se trata como fallo y no se devuelve al cliente.

El endpoint exacto `/wp-json/cde-mobile/v1/membership/notifications/google` admite avisos POST HTTPS con OIDC y audiencia configurada. El include Nginx de staging limita el cuerpo a 32 KiB y fija la ruta REST para impedir desvíos por parámetros; el resto del sitio conserva su control de acceso. La identidad, audiencia y credenciales se configuran fuera de Git. La excepción se habilita únicamente con `staging_cde_google_notifications`.

`voidedPurchaseNotification` de suscripciones provoca una nueva consulta autenticada; el aviso por sí solo no concede ni revoca acceso. Los productos de pago único no generan derechos. Los tipos desconocidos se rechazan. [Formato oficial de Google](https://developer.android.com/google/play/billing/rtdn-reference).

Las pruebas unitarias usan dobles de los proveedores. Antes de activar compras se necesitan pruebas reales en sandbox de contratación, renovación, restauración, cancelación y notificaciones; integrar este código no acredita esos recorridos ni activa los proveedores. Los recibos operativos y detalles de configuración del servicio se conservan de forma privada.
