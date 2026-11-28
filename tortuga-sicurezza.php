<?php
/**
 * Plugin Name:       Tortuga Sicurezza
 * Description:       Sicurezza standard Tortuga per tutti i siti: avvisa via email quando succede qualcosa di sospetto (sentinella), blinda i punti deboli di WordPress e lascia raggiungibili i file che Security Optimizer blocca per errore. Impostazioni → Tortuga Sicurezza.
 * Version:           1.0.0
 * Author:            Tortuga
 * Author URI:        https://www.tortugaweb.it
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Update URI:        https://github.com/dbulga/tortuga-sicurezza
 * Text Domain:       tortuga-sicurezza
 *
 * Chiude i buchi più usati per pubblicare spam con un account rubato (password applicazione,
 * HTML grezzo, nomi utente pubblici) e avvisa subito se succede qualcosa di sospetto.
 *
 * File:
 * - inc/impostazioni.php        opzioni, pagina Impostazioni → Tortuga Sicurezza, registro eventi
 * - inc/sentinella.php          avvisi email (blocco 1)
 * - inc/blindatura.php          regole di sicurezza, ognuna con il suo interruttore (blocco 2)
 * - inc/eccezioni-security.php  eccezioni al blocco delle cartelle di Security Optimizer
 *                               (era il plugin "Tortuga Eccezioni Security Optimizer")
 * - inc/aggiornamenti.php       aggiornamenti dalle release di GitHub, come il child Tortuga
 */

defined('ABSPATH') || exit;

define('T2GA_SIC_VERSIONE', '1.0.0');
define('T2GA_SIC_FILE', __FILE__);
define('T2GA_SIC_DIR', __DIR__);

require_once __DIR__ . '/inc/impostazioni.php';
require_once __DIR__ . '/inc/sentinella.php';
require_once __DIR__ . '/inc/blindatura.php';
require_once __DIR__ . '/inc/eccezioni-security.php';
require_once __DIR__ . '/inc/aggiornamenti.php';

register_activation_hook(__FILE__, 't2ga_sic_attivazione');
register_deactivation_hook(__FILE__, 't2ga_sic_disattivazione');

/* Attivazione: riscrive le regole di Security Optimizer con le eccezioni */
function t2ga_sic_attivazione()
{
    T2ga_Sic_Eccezioni_Security::attivazione();
}

/* Disattivazione: avviso alla sentinella e regole di Security Optimizer come in origine */
function t2ga_sic_disattivazione()
{
    t2ga_sic_avviso(
        'plugin_disattivato',
        'Tortuga Sicurezza è stato disattivato',
        'Il plugin Tortuga Sicurezza è stato disattivato. Da questo momento sentinella e blindatura sono spente su questo sito.'
            . "\nSe non l'ha fatto qualcuno di Tortuga, controllare subito chi è entrato nel pannello.",
        array('limite' => false)
    );
    T2ga_Sic_Eccezioni_Security::disattivazione();
}
