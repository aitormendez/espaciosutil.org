# Recursos públicos en los despliegues de Trellis

El 17 de diciembre de 2026 la compilación local con `umask 077` generó directorios `0700` y archivos `0600`. La sincronización conservó esos permisos pese a `--chmod`. WordPress podía generar la portada y Nginx respondía con 404 al solicitar las hojas de estilo y los scripts.

Los despliegues de staging y producción desde el Mac y GitHub Actions usan los mismos controles. Se necesita el checkout de entrega que incluye estas tareas y el acceso HTTPS al dominio canónico del entorno desde el controlador.

## Antes de activar la versión

[El hook de compilación](../../trellis/deploy-hooks/build-before.yml) ejecuta [la normalización](../../trellis/deploy-hooks/asset_permissions.py) en el servidor después de las dos sincronizaciones. Se limita a `themes/sage/public/build` y `plugins/espacio-sutil-blocks/build` dentro de `web/app` de la nueva versión. Fija el grupo `web_group` de Trellis, actualmente `www-data`, y permisos `0750` para los directorios y `0640` para los recursos estáticos. Rechaza enlaces simbólicos y deja intactos PHP, manifiestos y otros metadatos. Comprueba las entradas de CSS y JavaScript, las dependencias directas de la aplicación y los dos recursos públicos del bloque de vídeo. Un error en este paso impide activar la nueva versión.

## Después de activar la versión

[El hook final](../../trellis/deploy-hooks/finalize-after.yml) se ejecuta tras el hook estándar de Trellis y la recarga de PHP-FPM. [El verificador](../../trellis/deploy-hooks/verify_assets.py) consulta la portada con un parámetro de versión para evitar la caché y después la URL canónica sin parámetros. Exige que ambas incluyan los estilos y el script de entrada que figuran en el manifiesto local de Vite. Descarga estos recursos, las importaciones directas de JavaScript y el CSS y JavaScript públicos del bloque de vídeo. Cada respuesta debe tener estado 200, tipo MIME correcto y contenido no vacío idéntico al archivo compilado. La prueba comprueba la entrega de archivos, sin ejecutar JavaScript en un navegador.

Trellis reintenta cada 10 segundos para cubrir los 30 segundos de caché de producción y su renovación. Si persiste el error, el despliegue falla con el dominio, la versión y el motivo. **La versión ya está activa y no hay reversión automática.** Revisar el destino de `current`, la URL fallida y los permisos de la versión afectada. Antes de revertir, comprobar también los permisos de la versión anterior.

Para repetir la comprobación desde la raíz del mismo checkout, con la compilación original y el identificador de la versión correspondiente, usar el dominio del entorno afectado. El siguiente ejemplo usa producción.

```sh
(cd site/web/app && python3 ../../../trellis/deploy-hooks/verify_assets.py espaciosutil.org ID_DE_VERSION)
```

Para ejecutar las pruebas locales sin conexión a los servidores, usar `python3 -B -m unittest discover -s trellis/tests -v` desde la raíz del proyecto.
