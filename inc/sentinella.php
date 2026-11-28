<?php
/**
 * Sentinella: avvisi email quando succede qualcosa di sospetto.
 *
 * Avvisi sui contenuti (solo per utenti non fidati):
 * - articoli_troppi    più di N contenuti pubblicati in un giorno dallo stesso utente
 * - parole_sospette    un contenuto pubblicato contiene parole della lista (casino, bet…)
 * - link_esterni       un contenuto pubblicato ha più di N link verso altri siti
 * - home_modificata    la home page è stata modificata
 * - pagina_modificata  un'altra pagina è stata modificata
 * Avvisi sugli accessi (per chiunque):
 * - nuovo_utente, ruolo_cambiato, password_applicazione, plugin_disattivato
 *
 * Limite: al massimo un'email all'ora per tipo; gli eventi in più vanno nel registro e in un
 * riepilogo mandato a fine ora.
 */

defined('ABSPATH') || exit;

/**
 * Registra l'evento e manda l'email (salvo limite orario).
 * $args['limite'] = false per mandarla sempre (prova, disattivazione del plugin).
 * Ritorna true se l'email è partita.
 */
function t2ga_sic_avviso($tipo, $oggetto, $testo, $args = array())
{
    $testo = trim($testo . "\n\n" . t2ga_sic_contesto());
    t2ga_sic_registra($tipo, $oggetto, $testo);

    if (!t2ga_sic_opzione('sentinella') && $tipo !== 'prova') {
        return false;
    }

    // Limite orario in un'opzione (non in un transient: con la cache degli oggetti
    // la scadenza di un transient non si può leggere)
    $limite = $args['limite'] ?? true;
    if ($limite) {
        $limiti = get_option('t2ga_sicurezza_limiti', array());
        $limiti = is_array($limiti) ? $limiti : array();
        $stato  = $limiti[$tipo] ?? null;
        if (is_array($stato) && (int) $stato['fine'] > time()) {
            $limiti[$tipo]['sospesi'] = (int) $stato['sospesi'] + 1;
            update_option('t2ga_sicurezza_limiti', $limiti, false);
            if (!wp_next_scheduled('t2ga_sic_riepilogo', array($tipo))) {
                wp_schedule_single_event((int) $stato['fine'], 't2ga_sic_riepilogo', array($tipo));
            }
            return false;
        }
        $limiti[$tipo] = array('fine' => time() + HOUR_IN_SECONDS, 'sospesi' => 0);
        update_option('t2ga_sicurezza_limiti', $limiti, false);
    }

    return t2ga_sic_email($oggetto, $testo . "\n\nAltri eventi dello stesso tipo nella prossima ora arrivano in un riepilogo. Registro completo: " . admin_url('options-general.php?page=tortuga-sicurezza'));
}

/* Riepilogo degli eventi trattenuti dal limite orario */
add_action('t2ga_sic_riepilogo', function ($tipo) {
    $limiti  = get_option('t2ga_sicurezza_limiti', array());
    $sospesi = (int) ($limiti[$tipo]['sospesi'] ?? 0);
    unset($limiti[$tipo]);
    update_option('t2ga_sicurezza_limiti', $limiti, false);
    if ($sospesi < 1 || !t2ga_sic_opzione('sentinella')) {
        return;
    }
    $righe = array();
    foreach ((array) get_option(T2GA_SIC_REGISTRO, array()) as $evento) {
        if (($evento['tipo'] ?? '') === $tipo) {
            $righe[] = '- ' . $evento['quando'] . ' · ' . $evento['oggetto'];
        }
        if (count($righe) >= 20) {
            break;
        }
    }
    t2ga_sic_email(
        sprintf('Riepilogo: altri %d eventi "%s"', $sospesi, $tipo),
        "Nell'ultima ora ci sono stati altri {$sospesi} eventi di tipo \"{$tipo}\". Gli ultimi:\n\n" . implode("\n", $righe)
            . "\n\nRegistro completo: " . admin_url('options-general.php?page=tortuga-sicurezza')
    );
});

function t2ga_sic_email($oggetto, $testo)
{
    $destinatari = t2ga_sic_elenco(t2ga_sic_opzione('email'));
    if (!$destinatari) {
        return false;
    }
    $sito = wp_parse_url(home_url(), PHP_URL_HOST);
    return wp_mail(
        $destinatari,
        '[Tortuga Sicurezza] ' . $sito . ' · ' . $oggetto,
        "Sito: " . home_url('/') . "\n\n" . $testo . "\n\n— Tortuga Sicurezza " . T2GA_SIC_VERSIONE
    );
}

/* Chi, da dove, quando: in fondo a ogni avviso */
function t2ga_sic_contesto()
{
    $utente = wp_get_current_user();
    $chi = $utente->exists()
        ? sprintf('%s (%s, ruolo: %s)', $utente->user_login, $utente->user_email, implode(', ', $utente->roles) ?: 'nessuno')
        : 'nessun utente collegato (cron, API o sistema)';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'n/d';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip .= ' (inoltrato per: ' . sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'])) . ')';
    }
    $via = defined('REST_REQUEST') && REST_REQUEST ? 'API REST'
        : (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST ? 'XML-RPC'
        : (wp_doing_cron() ? 'cron' : (defined('WP_CLI') && WP_CLI ? 'WP-CLI' : 'pannello o sito')));
    return "Utente: {$chi}\nIP: {$ip}\nVia: {$via}\nQuando: " . current_time('d/m/Y H:i:s');
}

/* ---------------------------------------------------------------------------
   Contenuti
   --------------------------------------------------------------------------- */

add_action('wp_after_insert_post', 't2ga_sic_controlla_contenuto', 20, 4);

function t2ga_sic_controlla_contenuto($post_id, $post, $aggiornamento, $prima)
{
    if (!$post instanceof WP_Post || $post->post_status !== 'publish') {
        return;
    }
    if (wp_is_post_revision($post) || wp_is_post_autosave($post) || (defined('WP_IMPORTING') && WP_IMPORTING)) {
        return;
    }
    $tipo = get_post_type_object($post->post_type);
    if (!$tipo || !$tipo->public || $post->post_type === 'attachment') {
        return;
    }

    // Chi agisce: l'utente collegato; se manca (pubblicazione programmata) l'autore
    $attore = get_current_user_id() ?: (int) $post->post_author;
    if (t2ga_sic_utente_fidato($attore)) {
        return;
    }

    $appena_pubblicato = !$prima instanceof WP_Post || $prima->post_status !== 'publish';
    $titolo = wp_strip_all_tags($post->post_title) ?: '(senza titolo)';
    $link   = get_permalink($post) . "\nModifica: " . admin_url('post.php?post=' . $post->ID . '&action=edit');

    // Pagine: avviso a ogni modifica, a parte per la home
    if ($post->post_type === 'page' && $aggiornamento && !$appena_pubblicato) {
        if ((int) get_option('page_on_front') === (int) $post->ID) {
            t2ga_sic_avviso('home_modificata', 'Home page modificata', "La home page è stata modificata da un utente non fidato.\n{$link}");
        } else {
            t2ga_sic_avviso('pagina_modificata', 'Pagina modificata: ' . $titolo, "La pagina \"{$titolo}\" è stata modificata da un utente non fidato.\n{$link}");
        }
    }

    // Troppi contenuti pubblicati oggi dallo stesso utente
    if ($appena_pubblicato) {
        $soglia = (int) t2ga_sic_opzione('soglia_articoli');
        $oggi = new WP_Query(array(
            'post_type'      => 'any',
            'post_status'    => 'publish',
            'author'         => $attore,
            'date_query'     => array(array('after' => current_time('Y-m-d') . ' 00:00:00', 'inclusive' => true)),
            'fields'         => 'ids',
            'posts_per_page' => $soglia + 1,
            'no_found_rows'  => false,
        ));
        if ($soglia > 0 && $oggi->found_posts > $soglia) {
            t2ga_sic_avviso(
                'articoli_troppi',
                sprintf('%d contenuti pubblicati oggi dallo stesso utente', $oggi->found_posts),
                sprintf("Lo stesso utente non fidato ha pubblicato oggi %d contenuti (soglia: %d). L'ultimo è \"%s\".\n%s", $oggi->found_posts, $soglia, $titolo, $link)
            );
        }
    }

    $contenuto = $post->post_title . "\n" . $post->post_content;

    // Parole sospette
    $trovate = t2ga_sic_parole_sospette($contenuto);
    if ($trovate) {
        t2ga_sic_avviso(
            'parole_sospette',
            'Parole sospette in "' . $titolo . '"',
            'Il contenuto "' . $titolo . '" contiene: ' . implode(', ', $trovate) . ".\n{$link}"
        );
    }

    // Link verso altri siti
    $esterni = t2ga_sic_link_esterni($post->post_content);
    $soglia_link = (int) t2ga_sic_opzione('soglia_link');
    if (count($esterni) > $soglia_link) {
        t2ga_sic_avviso(
            'link_esterni',
            sprintf('%d link esterni in "%s"', count($esterni), $titolo),
            sprintf("Il contenuto \"%s\" ha %d link verso altri siti (soglia: %d):\n- %s\n%s", $titolo, count($esterni), $soglia_link, implode("\n- ", array_slice($esterni, 0, 15)), $link)
        );
    }
}

/* Parole della lista trovate nel testo, come parole intere */
function t2ga_sic_parole_sospette($testo)
{
    $testo = wp_strip_all_tags($testo);
    $trovate = array();
    foreach (t2ga_sic_elenco(t2ga_sic_opzione('parole')) as $parola) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($parola, '/') . '(?![\p{L}\p{N}])/iu', $testo)) {
            $trovate[] = $parola;
        }
    }
    return $trovate;
}

/* Indirizzi dei link verso domini diversi da quello del sito (sottodomini compresi) */
function t2ga_sic_link_esterni($html)
{
    $mio = preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
    $esterni = array();
    if (preg_match_all('/<a\s[^>]*href\s*=\s*["\']?(https?:\/\/[^"\'\s>]+)/i', (string) $html, $trovati)) {
        foreach ($trovati[1] as $url) {
            $host = preg_replace('/^www\./', '', strtolower((string) wp_parse_url($url, PHP_URL_HOST)));
            if ($host !== '' && $host !== $mio && substr($host, -strlen('.' . $mio)) !== '.' . $mio) {
                $esterni[] = $url;
            }
        }
    }
    return array_values(array_unique($esterni));
}

/* ---------------------------------------------------------------------------
   Utenti e accessi
   --------------------------------------------------------------------------- */

add_action('user_register', function ($user_id) {
    $nuovo = get_userdata($user_id);
    if (!$nuovo) {
        return;
    }
    t2ga_sic_avviso(
        'nuovo_utente',
        'Nuovo utente: ' . $nuovo->user_login,
        sprintf("Creato l'utente %s (%s) con ruolo: %s.\n%s", $nuovo->user_login, $nuovo->user_email, implode(', ', $nuovo->roles) ?: 'nessuno', admin_url('user-edit.php?user_id=' . $user_id))
    );
});

add_action('set_user_role', function ($user_id, $ruolo, $vecchi) {
    $utente = get_userdata($user_id);
    if (!$utente || array_values((array) $vecchi) === array($ruolo)) {
        return;
    }
    // Utente appena creato: il ruolo iniziale lo segnala già l'avviso "nuovo_utente"
    if (empty($vecchi) && strtotime($utente->user_registered . ' UTC') > time() - 120) {
        return;
    }
    t2ga_sic_avviso(
        'ruolo_cambiato',
        'Ruolo cambiato: ' . $utente->user_login,
        sprintf("L'utente %s (%s) è passato da \"%s\" a \"%s\".\n%s", $utente->user_login, $utente->user_email, implode(', ', (array) $vecchi) ?: 'nessuno', $ruolo ?: 'nessuno', admin_url('user-edit.php?user_id=' . $user_id))
    );
}, 10, 3);

add_action('add_user_role', function ($user_id, $ruolo) {
    $utente = get_userdata($user_id);
    if (!$utente || doing_action('user_register')) {
        return;
    }
    // Utente appena creato: il ruolo iniziale lo segnala già l'avviso "nuovo_utente"
    if (strtotime($utente->user_registered . ' UTC') > time() - 120) {
        return;
    }
    t2ga_sic_avviso(
        'ruolo_cambiato',
        'Ruolo aggiunto: ' . $utente->user_login,
        sprintf("All'utente %s (%s) è stato aggiunto il ruolo \"%s\".\n%s", $utente->user_login, $utente->user_email, $ruolo, admin_url('user-edit.php?user_id=' . $user_id))
    );
}, 10, 2);

add_action('wp_create_application_password', function ($user_id, $voce) {
    $utente = get_userdata($user_id);
    if (!$utente) {
        return;
    }
    t2ga_sic_avviso(
        'password_applicazione',
        'Nuova password applicazione per ' . $utente->user_login,
        sprintf("Creata la password applicazione \"%s\" per l'utente %s (%s, ruolo: %s). Permette di accedere all'API senza passare dal login.\nSe non l'ha creata qualcuno di Tortuga, revocarla subito: %s", $voce['name'] ?? '', $utente->user_login, $utente->user_email, implode(', ', $utente->roles) ?: 'nessuno', admin_url('user-edit.php?user_id=' . $user_id . '#application-passwords-section'))
    );
}, 10, 2);
