<?php
/**
 * Blindatura: regole di sicurezza uguali su tutti i siti, ognuna con il suo interruttore
 * in Impostazioni → Tortuga Sicurezza.
 *
 * Amministratori e utenti fidati (email @tortugaweb.it o elenco) non hanno le limitazioni
 * delle prime due regole: così continuano a funzionare i collegamenti automatici di Tortuga,
 * anche quelli con ruolo Editore.
 */

defined('ABSPATH') || exit;

/* Amministratore o utente fidato */
function t2ga_sic_utente_libero($utente)
{
    if (is_numeric($utente)) {
        $utente = get_userdata((int) $utente);
    }
    if (!$utente instanceof WP_User || !$utente->exists()) {
        return false;
    }
    return in_array('administrator', (array) $utente->roles, true) || t2ga_sic_utente_fidato($utente);
}

/* 1. Password applicazione: solo amministratori e utenti fidati possono crearle e usarle.
      Un account rubato con ruolo Editore potrebbe crearne una per pubblicare in automatico. */
if (t2ga_sic_opzione('password_app_admin')) {
    add_filter('wp_is_application_passwords_available_for_user', function ($disponibile, $utente) {
        return $disponibile && t2ga_sic_utente_libero($utente);
    }, 10, 2);
}

/* 2. Niente HTML grezzo (unfiltered_html) per chi non è amministratore o fidato:
      WordPress filtra script, iframe e codice nascosto nei contenuti che salvano. */
if (t2ga_sic_opzione('html_grezzo')) {
    add_filter('map_meta_cap', function ($caps, $cap, $user_id) {
        if ($cap === 'unfiltered_html' && $user_id && !t2ga_sic_utente_libero($user_id)) {
            return array('do_not_allow');
        }
        return $caps;
    }, 10, 3);
}

/* 3. Elenco utenti dell'API nascosto a chi non è loggato: /wp-json/wp/v2/users risponde 404.
      (rest_endpoints e non rest_pre_dispatch: altri plugin possono scavalcare il secondo) */
if (t2ga_sic_opzione('utenti_api')) {
    add_filter('rest_endpoints', function ($rotte) {
        if (is_user_logged_in()) {
            return $rotte;
        }
        foreach (array_keys($rotte) as $rotta) {
            if (strpos($rotta, '/wp/v2/users') === 0) {
                unset($rotte[$rotta]);
            }
        }
        return $rotte;
    }, PHP_INT_MAX);
}

/* 4. Autore tolto dai dati oEmbed (contengono il link /author/nome-utente/) */
if (t2ga_sic_opzione('oembed_autore')) {
    add_filter('oembed_response_data', function ($dati) {
        unset($dati['author_name'], $dati['author_url']);
        return $dati;
    });
}

/* 5. Pagine autore chiuse: ?author=1 e /author/nome/ portano alla home per chi non è loggato */
if (t2ga_sic_opzione('pagine_autore')) {
    add_action('template_redirect', function () {
        if (is_author() && !is_user_logged_in()) {
            wp_safe_redirect(home_url('/'), 301);
            exit;
        }
    }, 1);
}

/* 6. Editor di file di temi e plugin nel pannello disattivato */
if (t2ga_sic_opzione('editor_file') && !defined('DISALLOW_FILE_EDIT')) {
    define('DISALLOW_FILE_EDIT', true);
}

/* 7. XML-RPC disattivato (metodi, intestazione X-Pingback e link RSD) */
if (t2ga_sic_opzione('xmlrpc')) {
    add_filter('xmlrpc_enabled', '__return_false');
    add_filter('xmlrpc_methods', '__return_empty_array', PHP_INT_MAX);
    add_filter('wp_headers', function ($intestazioni) {
        unset($intestazioni['X-Pingback']);
        return $intestazioni;
    });
    remove_action('wp_head', 'rsd_link');
}

/* 8. Versione di WordPress nascosta dal codice delle pagine e dai feed */
if (t2ga_sic_opzione('versione_wp')) {
    remove_action('wp_head', 'wp_generator');
    add_filter('the_generator', '__return_empty_string');
}
