# Etiquetas temáticas del CDE en la API móvil

El cliente solicita `GET /wp-json/cde-mobile/v1/course?include=families&tags=1`. La opción `tags=1` se puede utilizar con o sin familias. Las lecturas antiguas mantienen su forma y su revisión. No se requiere migración ni se alteran las asignaciones editoriales.

La [API](../site/web/app/mu-plugins/cde-mobile/api.php) consulta `etiqueta_cde` una vez para las lecciones abiertas al usuario y descarta toda relación ajena al índice autorizado. La [respuesta](../site/web/app/mu-plugins/cde-mobile/contract.json) añade `topic_tags` con ID, nombre, descripción en texto plano y referencias a lecciones por orden del índice. Las lecciones de profundización conservan sus propias etiquetas. Los contenedores no transmiten las suyas. Si falla la taxonomía se omite la ampliación. El curso se entrega con caché privada desactivada.

## Verificación

Desde la raíz, ejecutar `php site/tests/cde-mobile-families.php`. Con `--json` se obtienen las respuestas sintéticas `plain`, `Course` y `tagged` para contrastar con el esquema Course del proyecto móvil. La prueba cubre sesión, membresía, acceso individual, dos cuentas, referencias ajenas, consulta en lote, revisión y compatibilidad. No consulta la base de datos ni publica datos.
