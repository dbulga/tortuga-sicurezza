<?php
/**
 * Eccezioni al blocco delle cartelle di Security Optimizer (SiteGround).
 * Era il plugin "Tortuga Eccezioni Security Optimizer" 1.0.0.
 *
 * Come funziona
 * - Security Optimizer ("Blocca e proteggi le cartelle di sistema") scrive in wp-content/.htaccess una regola
 *   che vieta l'apertura diretta di qualsiasi file .php. Prevede un filtro ufficiale, sgs_whitelist_wp_content,
 *   per aggiungere eccezioni: qui si usa quello e non si tocca nient'altro.
 * - Le eccezioni sono nell'elenco ECCEZIONI: ognuna vale solo se il plugin che la richiede è installato.
 * - Quando l'elenco delle eccezioni attive cambia (attivazione, installazione o rimozione di un plugin
 *   dell'elenco, interruttore nelle impostazioni) le regole di Security Optimizer si riscrivono da sole,
 *   come fa il suo pannello. Disattivando il plugin le regole tornano quelle originali.
 *
 * Per aggiungere un caso nuovo: una riga in ECCEZIONI (percorso del file dentro wp-content/plugins => motivo),
 * oppure, solo per un sito, il filtro tortuga_eccezioni_security.
 * Nota: Apache confronta solo il nome del file, quindi l'eccezione vale per ogni file con quel nome dentro
 * wp-content. Vanno aggiunti solo nomi specifici (come trp-ajax.php), mai nomi generici (index.php, ajax.php).
 */

defined('ABSPATH') || exit;

final class T2ga_Sic_Eccezioni_Security
{
    /** Firma delle eccezioni usate nell'ultima riscrittura delle regole. */
    const OPZIONE_FIRMA = 't2ga_sicurezza_eccezioni_firma';

    /** File che devono restare raggiungibili, con il motivo. Chiave: percorso dentro wp-content/plugins. */
    const ECCEZIONI = array(
        'translatepress-multilingual/includes/trp-ajax.php' => 'TranslatePress: traduzione dei testi caricati dopo la pagina (carosello, moduli, contenuti dinamici)',
    );

    public static function init()
    {
        add_filter('sgs_whitelist_wp_content', array(__CLASS__, 'aggiungi_eccezioni'));

        // Le regole si riscrivono solo in bacheca o da WP-CLI, mai mentre un visitatore apre una pagina.
        add_action('admin_init', array(__CLASS__, 'aggiorna_regole_se_serve'));
        add_action('activated_plugin', array(__CLASS__, 'aggiorna_regole_se_serve'), 20);
        add_action('deactivated_plugin', array(__CLASS__, 'aggiorna_regole_se_serve'), 20);
        add_action('upgrader_process_complete', array(__CLASS__, 'aggiorna_regole_se_serve'), 20);
    }

    /** Eccezioni attive su questo sito: [nome file => motivo]. Vuoto se l'interruttore è spento. */
    public static function eccezioni_attive()
    {
        if (!t2ga_sic_opzione('eccezioni_security')) {
            return array();
        }
        $elenco = (array) apply_filters('tortuga_eccezioni_security', self::ECCEZIONI);
        $attive = array();
        foreach ($elenco as $percorso => $motivo) {
            $nome = basename((string) $percorso);
            // Solo nomi di file .php, senza caratteri che potrebbero alterare la regola di Apache.
            if (!preg_match('/^[A-Za-z0-9._-]+\.php$/', $nome) || $nome === 'index.php') {
                continue;
            }
            if (file_exists(WP_PLUGIN_DIR . '/' . ltrim((string) $percorso, '/'))) {
                $attive[$nome] = (string) $motivo;
            }
        }
        ksort($attive);
        return $attive;
    }

    /** Filtro di Security Optimizer: aggiunge i nomi dei file all'elenco delle eccezioni. */
    public static function aggiungi_eccezioni($whitelist)
    {
        return array_values(array_unique(array_merge((array) $whitelist, array_keys(self::eccezioni_attive()))));
    }

    /** Blocco delle cartelle attivo in Security Optimizer? */
    private static function blocco_attivo()
    {
        return class_exists('\SG_Security\Htaccess_Service\Directory_Service')
            && 1 === (int) get_option('sg_security_lock_system_folders', 0);
    }

    /** Riscrive le regole delle cartelle con il metodo di Security Optimizer (spegni e riaccendi). */
    private static function riscrivi_regole()
    {
        if (!self::blocco_attivo()) {
            return false;
        }
        $servizio = new \SG_Security\Htaccess_Service\Directory_Service();
        $servizio->toggle_rules(0);
        $servizio->toggle_rules(1);
        return true;
    }

    private static function firma()
    {
        return self::blocco_attivo() ? md5(wp_json_encode(array_keys(self::eccezioni_attive()))) : 'blocco-spento';
    }

    /** Riscrive le regole quando le eccezioni attive non sono più quelle dell'ultima volta. */
    public static function aggiorna_regole_se_serve()
    {
        if (!is_admin() && !(defined('WP_CLI') && WP_CLI)) {
            return;
        }
        $firma = self::firma();
        if (get_option(self::OPZIONE_FIRMA) === $firma) {
            return;
        }
        self::riscrivi_regole();
        update_option(self::OPZIONE_FIRMA, $firma, false);
    }

    public static function attivazione()
    {
        // Il filtro potrebbe essere stato tolto da una disattivazione nella stessa richiesta.
        if (!has_filter('sgs_whitelist_wp_content', array(__CLASS__, 'aggiungi_eccezioni'))) {
            add_filter('sgs_whitelist_wp_content', array(__CLASS__, 'aggiungi_eccezioni'));
        }
        delete_option(self::OPZIONE_FIRMA);
        if (self::riscrivi_regole()) {
            update_option(self::OPZIONE_FIRMA, self::firma(), false);
        }
    }

    /** Alla disattivazione le regole tornano quelle originali di Security Optimizer. */
    public static function disattivazione()
    {
        remove_filter('sgs_whitelist_wp_content', array(__CLASS__, 'aggiungi_eccezioni'));
        self::riscrivi_regole();
        delete_option(self::OPZIONE_FIRMA);
    }

    /** Una riga di stato per la pagina delle impostazioni. */
    public static function stato()
    {
        if (!self::blocco_attivo()) {
            return 'Su questo sito il blocco delle cartelle di Security Optimizer è spento: nessuna eccezione necessaria.';
        }
        $attive = self::eccezioni_attive();
        return $attive
            ? 'Eccezioni attive: ' . implode(', ', array_keys($attive)) . '.'
            : 'Nessuna eccezione necessaria su questo sito.';
    }
}

T2ga_Sic_Eccezioni_Security::init();
