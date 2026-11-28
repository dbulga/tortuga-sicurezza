<?php
/**
 * Aggiornamenti dalle release di https://github.com/dbulga/tortuga-sicurezza
 * (campo "Update URI" nell'intestazione del plugin), come il child Tortuga: una nuova release
 * arriva a tutti i siti come un normale aggiornamento (pannello, "Aggiorna tutto", MainWP).
 * Sui siti di prova, per ricevere anche le pre-release, in wp-config.php:
 * define('T2GA_AGGIORNAMENTI_PRERELEASE', true);
 */

defined('ABSPATH') || exit;

const T2GA_SIC_REPO = 'dbulga/tortuga-sicurezza';
const T2GA_SIC_ZIP  = 'tortuga-sicurezza.zip';

/* Ultima release su GitHub (salvata per 6 ore; dopo un errore riprova tra 1 ora) */
function t2ga_sic_release_github()
{
    $chiave = 't2ga_sic_release_github';
    $dati = get_site_transient($chiave);
    if (is_array($dati)) {
        return !empty($dati['version']) ? $dati : false;
    }

    $prerelease = defined('T2GA_AGGIORNAMENTI_PRERELEASE') && T2GA_AGGIORNAMENTI_PRERELEASE;
    $api = 'https://api.github.com/repos/' . T2GA_SIC_REPO . ($prerelease ? '/releases?per_page=5' : '/releases/latest');
    $risposta = wp_remote_get($api, array(
        'timeout' => 10,
        'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'Tortuga-sicurezza-updater'),
    ));

    $dati = array();
    if (!is_wp_error($risposta) && wp_remote_retrieve_response_code($risposta) === 200) {
        $release = json_decode(wp_remote_retrieve_body($risposta), true);
        if ($prerelease && is_array($release)) {
            $release = $release[0] ?? null;
        }
        if (!empty($release['tag_name']) && empty($release['draft'])) {
            foreach ((array) ($release['assets'] ?? array()) as $file) {
                if (($file['name'] ?? '') === T2GA_SIC_ZIP) {
                    $dati = array(
                        'version' => ltrim($release['tag_name'], 'vV'),
                        'url'     => $release['html_url'],
                        'package' => $file['browser_download_url'],
                        'note'    => (string) ($release['body'] ?? ''),
                    );
                }
            }
        }
    }

    set_site_transient($chiave, $dati, $dati ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
    return $dati ?: false;
}

/* WordPress chiede gli aggiornamenti dei plugin con "Update URI" su github.com */
add_filter('update_plugins_github.com', function ($aggiornamento, $dati_plugin, $file_plugin) {
    if ($file_plugin !== plugin_basename(T2GA_SIC_FILE)) {
        return $aggiornamento;
    }
    $release = t2ga_sic_release_github();
    if (!$release) {
        return $aggiornamento;
    }
    return array(
        'slug'         => 'tortuga-sicurezza',
        'version'      => $release['version'],
        'url'          => $release['url'],
        'package'      => $release['package'],
        'requires_php' => '7.4',
    );
}, 10, 3);

/* Finestra "Visualizza dettagli": informazioni prese dalla release, non da WordPress.org */
add_filter('plugins_api', function ($risultato, $azione, $args) {
    if ($azione !== 'plugin_information' || ($args->slug ?? '') !== 'tortuga-sicurezza') {
        return $risultato;
    }
    $release = t2ga_sic_release_github();
    return (object) array(
        'name'          => 'Tortuga Sicurezza',
        'slug'          => 'tortuga-sicurezza',
        'version'       => $release['version'] ?? T2GA_SIC_VERSIONE,
        'author'        => '<a href="https://www.tortugaweb.it">Tortuga</a>',
        'homepage'      => 'https://github.com/' . T2GA_SIC_REPO,
        'download_link' => $release['package'] ?? '',
        'sections'      => array(
            'description' => 'Sicurezza standard Tortuga: sentinella via email, blindatura di WordPress, eccezioni per Security Optimizer.',
            'changelog'   => nl2br(esc_html($release['note'] ?? '')),
        ),
    );
}, 10, 3);

/* Lo zip contiene già la cartella "tortuga-sicurezza": l'aggiornamento resta nella stessa cartella */
add_filter('upgrader_source_selection', function ($sorgente, $remota, $upgrader, $extra = array()) {
    if (empty($extra['plugin']) || $extra['plugin'] !== plugin_basename(T2GA_SIC_FILE) || is_wp_error($sorgente)) {
        return $sorgente;
    }
    $giusta = trailingslashit($remota) . dirname($extra['plugin']) . '/';
    if (untrailingslashit($sorgente) !== untrailingslashit($giusta) && is_dir($sorgente)) {
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($sorgente, $giusta)) {
            return $giusta;
        }
    }
    return $sorgente;
}, 10, 4);
