<?php

// La API con revisión de tiendas comprueba la identidad incluso en el curso habitual.
// Estas pruebas cargan el despachador sin el arranque de membresías de WordPress.
$reviewModule = dirname(__DIR__, 2) . '/web/app/mu-plugins/cde-mobile/review.php';
if (is_file($reviewModule)) {
    require_once $reviewModule;
    function get_userdata($id) { return (object) ['user_email'=>'student@example.invalid']; }
    function get_user_meta($id, $key, $single) { return ''; }
}
