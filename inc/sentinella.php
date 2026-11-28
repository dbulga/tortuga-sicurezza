<?php
/**
 * Sentinella: avvisi email quando succede qualcosa di sospetto.
 *
 * Avvisi sui contenuti (solo per utenti non fidati):
 * - contenuti_creati   più di N contenuti creati in un giorno, in qualsiasi stato (anche programmati)
 * - articoli_troppi    più di N contenuti pubblicati in un giorno dallo stesso utente
 * - coda_programmati   più di N contenuti programmati in attesa di uscire
 * - parole_sospette    un contenuto pubblicato o programmato contiene parole della lista (casino, bet…)
 * - link_esterni       un contenuto pubblicato o programmato ha più di N link verso altri siti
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
    // Stati di un contenuto vero (non bozze automatiche, revisioni o cestino)
    $stati = array('publish', 'future', 'pending', 'draft', 'private');
    if (!$post instanceof WP_Post || !in_array($post->post_status, $stati, true)) {
        return;
    }
    if (wp_is_post_revision($post) || wp_is_post_autosave($post) || (defined('WP_IMPORTING') && WP_IMPORTING)) {
        return;
    }
    $tipo = get_post_type_object($post->post_type);
    if (!$tipo || !$tipo->public || $post->post_type === 'attachment') {
        return;
    }

    // Chi agisce: l'utente collegato; se manca (pubblicazione programmata fatta dal cron) l'autore
    $attore = get_current_user_id() ?: (int) $post->post_author;
    if (t2ga_sic_utente_fidato($attore)) {
        return;
    }

    $stato_prima       = $prima instanceof WP_Post ? $prima->post_status : 'new';
    $appena_creato     = in_array($stato_prima, array('new', 'auto-draft'), true);
    $appena_pubblicato = $post->post_status === 'publish' && $stato_prima !== 'publish';
    $programmato       = $post->post_status === 'future';
    $soglia            = (int) t2ga_sic_opzione('soglia_articoli');
    $titolo = wp_strip_all_tags($post->post_title) ?: '(senza titolo)';
    $link   = get_permalink($post) . "\nModifica: " . admin_url('post.php?post=' . $post->ID . '&action=edit');
    $quando = $programmato ? ' (programmato per il ' . get_date_from_gmt($post->post_date_gmt, 'd/m/Y H:i') . ')' : '';

    // Pagine pubblicate: avviso a ogni modifica, a parte per la home
    if ($post->post_type === 'page' && $post->post_status === 'publish' && $aggiornamento && !$appena_pubblicato) {
        if ((int) get_option('page_on_front') === (int) $post->ID) {
            t2ga_sic_avviso('home_modificata', 'Home page modificata', "La home page è stata modificata da un utente non fidato.\n{$link}");
        } else {
            t2ga_sic_avviso('pagina_modificata', 'Pagina modificata: ' . $titolo, "La pagina \"{$titolo}\" è stata modificata da un utente non fidato.\n{$link}");
        }
    }

    // Troppi contenuti CREATI oggi dallo stesso utente, in qualsiasi stato (pubblicati, programmati,
    // in attesa, bozze): chi crea 50.000 articoli programmati uno al giorno scatta alla creazione
    if ($appena_creato && $soglia > 0) {
        $oggi = current_time('Y-m-d');
        $creati = get_user_meta($attore, 't2ga_sic_creati', true);
        $creati = (is_array($creati) && ($creati['giorno'] ?? '') === $oggi) ? $creati : array('giorno' => $oggi, 'n' => 0);
        $creati['n']++;
        update_user_meta($attore, 't2ga_sic_creati', $creati);
        if ($creati['n'] > $soglia) {
            t2ga_sic_avviso(
                'contenuti_creati',
                sprintf('%d contenuti creati oggi dallo stesso utente', $creati['n']),
                sprintf("Lo stesso utente non fidato ha creato oggi %d contenuti (soglia: %d), contando anche programmati, in attesa e bozze. L'ultimo è \"%s\" (stato: %s)%s.\n%s", $creati['n'], $soglia, $titolo, $post->post_status, $quando, $link)
            );
        }
    }

    // Troppi contenuti PUBBLICATI oggi dallo stesso utente (es. tante bozze vecchie pubblicate insieme)
    if ($appena_pubblicato && $soglia > 0) {
        $pubblicati = new WP_Query(array(
            'post_type'      => 'any',
            'post_status'    => 'publish',
            'author'         => $attore,
            'date_query'     => array(array('after' => current_time('Y-m-d') . ' 00:00:00', 'inclusive' => true)),
            'fields'         => 'ids',
            'posts_per_page' => $soglia + 1,
            'no_found_rows'  => false,
        ));
        if ($pubblicati->found_posts > $soglia) {
            t2ga_sic_avviso(
                'articoli_troppi',
                sprintf('%d contenuti pubblicati oggi dallo stesso utente', $pubblicati->found_posts),
                sprintf("Lo stesso utente non fidato ha pubblicato oggi %d contenuti (soglia: %d). L'ultimo è \"%s\".\n%s", $pubblicati->found_posts, $soglia, $titolo, $link)
            );
        }
    }

    // Coda dei programmati: un utente non fidato con più di N contenuti in attesa di uscire
    if ($programmato && $soglia > 0) {
        $coda = new WP_Query(array(
            'post_type'      => 'any',
            'post_status'    => 'future',
            'author'         => $attore,
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => false,
        ));
        if ($coda->found_posts > $soglia) {
            t2ga_sic_avviso(
                'coda_programmati',
                sprintf('%d contenuti programmati dallo stesso utente', $coda->found_posts),
                sprintf("Lo stesso utente non fidato ha %d contenuti programmati in attesa di pubblicazione (soglia: %d). L'ultimo è \"%s\"%s.\nElenco: %s\n%s", $coda->found_posts, $soglia, $titolo, $quando, admin_url('edit.php?post_status=future&author=' . $attore), $link)
            );
        }
    }

    // Controlli sul testo: per i contenuti pubblicati e per quelli programmati (prima che escano)
    if (!in_array($post->post_status, array('publish', 'future'), true)) {
        return;
    }
    $contenuto = $post->post_title . "\n" . $post->post_content;

    // Parole sospette
    $trovate = t2ga_sic_parole_sospette($contenuto);
    if ($trovate) {
        t2ga_sic_avviso(
            'parole_sospette',
            'Parole sospette in "' . $titolo . '"',
            'Il contenuto "' . $titolo . '"' . $quando . ' contiene: ' . implode(', ', $trovate) . ".\n{$link}"
        );
    }

    // Link verso altri siti
    $esterni = t2ga_sic_link_esterni($post->post_content);
    $soglia_link = (int) t2ga_sic_opzione('soglia_link');
    if (count($esterni) > $soglia_link) {
        t2ga_sic_avviso(
            'link_esterni',
            sprintf('%d link esterni in "%s"', count($esterni), $titolo),
            sprintf("Il contenuto \"%s\"%s ha %d link verso altri siti (soglia: %d):\n- %s\n%s", $titolo, $quando, count($esterni), $soglia_link, implode("\n- ", array_slice($esterni, 0, 15)), $link)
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
