<?php
/*
Plugin Name: Encaje - Despliegue automático del sitio
Description: Avisa a GitHub Actions para recompilar y desplegar el front (Astro) cuando se publica, actualiza o despublica un post, proyecto, banner o página.
Author: Encaje
Version: 1.0
*/

/*
 * Requiere en wp-config.php:
 *   define('ENCAJE_GITHUB_TOKEN', 'github_pat_...');
 * Opcional (por defecto AnthonyFISEI/encaje):
 *   define('ENCAJE_GITHUB_REPO', 'usuario/repositorio');
 *
 * Sin el token no hace nada.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Tipos de contenido que se muestran en el sitio
const ENCAJE_DEPLOY_POST_TYPES = ['post', 'project', 'slider', 'page'];

// 1. Marcar que hay que desplegar cuando cambia contenido público
add_action('transition_post_status', function ($new_status, $old_status, $post) {
    if (!in_array($post->post_type, ENCAJE_DEPLOY_POST_TYPES, true)) {
        return;
    }
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }
    if (defined('WP_IMPORTING') && WP_IMPORTING) {
        return;
    }
    // Publicar, actualizar algo publicado, o despublicar / mandar a la papelera.
    // Borradores y pendientes que nunca se publicaron no afectan al sitio.
    if ($new_status !== 'publish' && $old_status !== 'publish') {
        return;
    }

    $GLOBALS['encaje_deploy_pending'] = [
        'post_id'   => $post->ID,
        'post_type' => $post->post_type,
        'title'     => wp_strip_all_tags(get_the_title($post)),
        'status'    => $old_status . ' -> ' . $new_status,
    ];
}, 10, 3);

// 2. Enviar un solo aviso al final de la petición, cuando ACF y las galerías ya se guardaron.
//    Si llegan varios avisos seguidos, GitHub Actions cancela el build anterior y se queda con el último.
add_action('shutdown', function () {
    if (empty($GLOBALS['encaje_deploy_pending'])) {
        return;
    }
    if (!defined('ENCAJE_GITHUB_TOKEN') || !ENCAJE_GITHUB_TOKEN) {
        return;
    }

    $repo = defined('ENCAJE_GITHUB_REPO') ? ENCAJE_GITHUB_REPO : 'AnthonyFISEI/encaje';

    $response = wp_remote_post("https://api.github.com/repos/{$repo}/dispatches", [
        'timeout' => 8,
        'headers' => [
            'Authorization'        => 'Bearer ' . ENCAJE_GITHUB_TOKEN,
            'Accept'               => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent'           => 'encaje-wordpress',
            'Content-Type'         => 'application/json',
        ],
        'body' => wp_json_encode([
            'event_type'     => 'wordpress-content-updated',
            'client_payload' => $GLOBALS['encaje_deploy_pending'],
        ]),
    ]);

    $code = is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_response_code($response);

    // Último resultado, útil para revisar si el aviso llegó (204 = correcto)
    update_option('encaje_deploy_last', [
        'time'    => current_time('mysql'),
        'result'  => $code,
        'payload' => $GLOBALS['encaje_deploy_pending'],
    ], false);

    if ($code !== 204) {
        error_log('[encaje-deploy] GitHub dispatch falló: ' . print_r($code, true));
    }
});
