<?php
/* Disinstallazione: toglie le opzioni e il registro del plugin */
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('t2ga_sicurezza');
delete_option('t2ga_sicurezza_registro');
delete_option('t2ga_sicurezza_limiti');
delete_option('t2ga_sicurezza_eccezioni_firma');
delete_site_transient('t2ga_sic_release_github');
wp_clear_scheduled_hook('t2ga_sic_riepilogo');
delete_metadata('user', 0, 't2ga_sic_creati', '', true);
