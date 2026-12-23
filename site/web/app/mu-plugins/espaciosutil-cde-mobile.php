<?php

/**
 * Plugin Name: Espacio Sutil — CDE móvil
 * Description: Dominio compartido y API de la aplicación CDE.
 */
declare(strict_types=1);
require_once __DIR__ . '/cde-mobile/access.php';

// La entrega de producción se activa sólo después de verificar la migración.
$mobileActivation = getenv('CDE_MOBILE_ACTIVATION_FILE');
if ((defined('WP_ENV') && WP_ENV === 'staging') || getenv('CDE_MOBILE_ENABLED') === '1'
    || (defined('WP_ENV') && WP_ENV === 'production' && $mobileActivation && is_file($mobileActivation)
        && get_option('cde_mobile_schema') === '1' && get_option('cde_mobile_billing_schema') === '1')) {
    foreach (['storage','progress','media','quiz','study','search','account','membership','stripe-membership','registration','families','presentations','api','legacy'] as $module) {
        require_once __DIR__ . '/cde-mobile/' . $module . '.php';
    }
}
