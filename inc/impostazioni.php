<?php
/**
 * Opzioni del plugin, utenti fidati, registro eventi e pagina Impostazioni → Tortuga Sicurezza.
 */

defined('ABSPATH') || exit;

const T2GA_SIC_OPZIONE  = 't2ga_sicurezza';
const T2GA_SIC_REGISTRO = 't2ga_sicurezza_registro';

/* Valori predefiniti: tutto acceso, avvisi ad assistenza@tortugaweb.it */
function t2ga_sic_predefiniti()
{
    return array(
        // Sentinella (blocco 1)
        'sentinella'         => 1,
        'email'              => 'assistenza@tortugaweb.it',
        'domini_fidati'      => 'tortugaweb.it',
        'utenti_fidati'      => '',
        'soglia_articoli'    => 3,
        'soglia_link'        => 2,
        'parole'             => "casino\ncasinò\nkasino\nkasyn\nbetting\nscommesse\nsportwetten\napuestas\napostas\nbonus senza deposito\nfree spins\nfreispiele\njackpot\nslot\npoker\nroulette\nblackjack\ncrypto\nbitcoin\nviagra\ncialis\nloan\nprestito veloce\nescort",
        // Blindatura (blocco 2)
        'password_app_admin' => 1,
        'html_grezzo'        => 1,
        'utenti_api'         => 1,
        'oembed_autore'      => 1,
        'pagine_autore'      => 1,
        'editor_file'        => 1,
        'xmlrpc'             => 1,
        'versione_wp'        => 1,
        // Eccezioni Security Optimizer
        'eccezioni_security' => 1,
    );
}

/* Opzioni salvate, completate con i predefiniti */
function t2ga_sic_opzioni()
{
    static $cache = null;
    if (null === $cache) {
        $salvate = get_option(T2GA_SIC_OPZIONE, array());
        $cache = array_merge(t2ga_sic_predefiniti(), is_array($salvate) ? $salvate : array());
    }
    return $cache;
}

function t2ga_sic_opzione($chiave)
{
    $opzioni = t2ga_sic_opzioni();
    return $opzioni[$chiave] ?? null;
}

/* Elenco da testo (una voce per riga o separate da virgola), in minuscolo e senza vuoti */
function t2ga_sic_elenco($testo)
{
    $voci = preg_split('/[\r\n,]+/', (string) $testo);
    $voci = array_map(function ($voce) {
        return strtolower(trim($voce));
    }, $voci);
    return array_values(array_unique(array_filter($voci, 'strlen')));
}

/**
 * Utente fidato: email su un dominio fidato (es. @tortugaweb.it) oppure nome utente o email
 * nell'elenco degli utenti fidati. Il ruolo non conta: anche un amministratore del cliente
 * non è fidato, perché la sua password può essere rubata come quella di chiunque.
 */
function t2ga_sic_utente_fidato($utente)
{
    if (is_numeric($utente)) {
        $utente = get_userdata((int) $utente);
    }
    if (!$utente instanceof WP_User || !$utente->exists()) {
        return false;
    }
    $email = strtolower((string) $utente->user_email);
    $login = strtolower((string) $utente->user_login);

    $fidati = t2ga_sic_elenco(t2ga_sic_opzione('utenti_fidati'));
    if (in_array($login, $fidati, true) || in_array($email, $fidati, true)) {
        return true;
    }
    $dominio = substr(strrchr($email, '@') ?: '', 1);
    return $dominio !== '' && in_array($dominio, t2ga_sic_elenco(t2ga_sic_opzione('domini_fidati')), true);
}

/* Registro: ultimi 100 eventi (non caricato a ogni pagina) */
function t2ga_sic_registra($tipo, $oggetto, $testo)
{
    $registro = get_option(T2GA_SIC_REGISTRO, array());
    if (!is_array($registro)) {
        $registro = array();
    }
    array_unshift($registro, array(
        'quando'  => current_time('mysql'),
        'tipo'    => $tipo,
        'oggetto' => $oggetto,
        'testo'   => $testo,
    ));
    update_option(T2GA_SIC_REGISTRO, array_slice($registro, 0, 100), false);
}

/* ---------------------------------------------------------------------------
   Pagina Impostazioni → Tortuga Sicurezza
   --------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    add_options_page('Tortuga Sicurezza', 'Tortuga Sicurezza', 'manage_options', 'tortuga-sicurezza', 't2ga_sic_pagina');
});

add_filter('plugin_action_links_' . plugin_basename(T2GA_SIC_FILE), function ($link) {
    array_unshift($link, '<a href="' . esc_url(admin_url('options-general.php?page=tortuga-sicurezza')) . '">Impostazioni</a>');
    return $link;
});

add_action('admin_init', function () {
    register_setting('tortuga-sicurezza', T2GA_SIC_OPZIONE, array(
        'type'              => 'array',
        'sanitize_callback' => 't2ga_sic_pulisci_opzioni',
        'default'           => t2ga_sic_predefiniti(),
    ));
});

/* Controllo dei valori salvati dalla pagina */
function t2ga_sic_pulisci_opzioni($dati)
{
    $dati  = is_array($dati) ? $dati : array();
    $pulite = array();
    foreach (t2ga_sic_predefiniti() as $chiave => $predefinito) {
        if (is_int($predefinito) && in_array($predefinito, array(0, 1), true) && !in_array($chiave, array('soglia_articoli', 'soglia_link'), true)) {
            $pulite[$chiave] = empty($dati[$chiave]) ? 0 : 1;
        } elseif (in_array($chiave, array('soglia_articoli', 'soglia_link'), true)) {
            $pulite[$chiave] = max(0, (int) ($dati[$chiave] ?? $predefinito));
        } elseif ($chiave === 'email') {
            $email = array_filter(array_map('sanitize_email', t2ga_sic_elenco($dati[$chiave] ?? '')), 'is_email');
            $pulite[$chiave] = $email ? implode(', ', $email) : $predefinito;
        } else {
            $pulite[$chiave] = sanitize_textarea_field($dati[$chiave] ?? '');
        }
    }
    return $pulite;
}

/* Email di prova */
add_action('admin_post_t2ga_sic_prova', function () {
    if (!current_user_can('manage_options')) {
        wp_die('Non autorizzato.');
    }
    check_admin_referer('t2ga_sic_prova');
    $inviata = t2ga_sic_avviso(
        'prova',
        'Email di prova',
        'Email di prova della sentinella Tortuga Sicurezza: se la ricevi, gli avvisi arrivano.',
        array('limite' => false)
    );
    wp_safe_redirect(add_query_arg('t2ga_prova', $inviata ? 'ok' : 'errore', admin_url('options-general.php?page=tortuga-sicurezza')));
    exit;
});

function t2ga_sic_pagina()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $o = t2ga_sic_opzioni();
    $n = T2GA_SIC_OPZIONE;

    $casella = function ($chiave, $etichetta, $nota = '') use ($o, $n) {
        printf(
            '<label style="display:block;margin:0 0 10px"><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> <strong>%4$s</strong>%5$s</label>',
            esc_attr($n),
            esc_attr($chiave),
            checked(1, (int) $o[$chiave], false),
            esc_html($etichetta),
            $nota ? '<br><span class="description" style="margin-left:24px">' . esc_html($nota) . '</span>' : ''
        );
    };
    ?>
    <div class="wrap">
        <h1>Tortuga Sicurezza <span style="font-size:13px;color:#646970">v<?php echo esc_html(T2GA_SIC_VERSIONE); ?></span></h1>

        <?php if (isset($_GET['t2ga_prova'])) : ?>
            <div class="notice notice-<?php echo $_GET['t2ga_prova'] === 'ok' ? 'success' : 'error'; ?> is-dismissible">
                <p><?php echo $_GET['t2ga_prova'] === 'ok' ? 'Email di prova inviata.' : 'Invio non riuscito: controllare WP Mail SMTP.'; ?></p>
            </div>
        <?php endif; ?>

        <form method="post" action="options.php">
            <?php settings_fields('tortuga-sicurezza'); ?>

            <h2>1. Sentinella</h2>
            <p>Manda un avviso quando succede qualcosa di sospetto. Al massimo un'email all'ora per tipo di evento: gli altri finiscono nel riepilogo e nel registro qui sotto.</p>
            <?php $casella('sentinella', 'Sentinella attiva'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="t2ga-email">Email degli avvisi</label></th>
                    <td><input id="t2ga-email" class="regular-text" type="text" name="<?php echo esc_attr($n); ?>[email]" value="<?php echo esc_attr($o['email']); ?>">
                        <p class="description">Più indirizzi separati da virgola.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="t2ga-domini">Domini fidati</label></th>
                    <td><input id="t2ga-domini" class="regular-text" type="text" name="<?php echo esc_attr($n); ?>[domini_fidati]" value="<?php echo esc_attr($o['domini_fidati']); ?>">
                        <p class="description">Gli utenti con email su questi domini non fanno scattare gli avvisi sui contenuti e non hanno le limitazioni della blindatura.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="t2ga-utenti">Altri utenti fidati</label></th>
                    <td><textarea id="t2ga-utenti" class="large-text" rows="2" name="<?php echo esc_attr($n); ?>[utenti_fidati]"><?php echo esc_textarea($o['utenti_fidati']); ?></textarea>
                        <p class="description">Nome utente o email, uno per riga.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="t2ga-soglia-a">Articoli al giorno</label></th>
                    <td><input id="t2ga-soglia-a" class="small-text" type="number" min="0" name="<?php echo esc_attr($n); ?>[soglia_articoli]" value="<?php echo esc_attr($o['soglia_articoli']); ?>">
                        <span class="description">Avviso quando un utente non fidato ne crea (anche programmati o bozze) o ne pubblica più di questi in un giorno, o ne ha più di questi programmati in coda.</span></td>
                </tr>
                <tr>
                    <th scope="row"><label for="t2ga-soglia-l">Link esterni</label></th>
                    <td><input id="t2ga-soglia-l" class="small-text" type="number" min="0" name="<?php echo esc_attr($n); ?>[soglia_link]" value="<?php echo esc_attr($o['soglia_link']); ?>">
                        <span class="description">Avviso quando un contenuto di un utente non fidato ha più link verso altri siti.</span></td>
                </tr>
                <tr>
                    <th scope="row"><label for="t2ga-parole">Parole sospette</label></th>
                    <td><textarea id="t2ga-parole" class="large-text code" rows="6" name="<?php echo esc_attr($n); ?>[parole]"><?php echo esc_textarea($o['parole']); ?></textarea>
                        <p class="description">Una per riga. Si cercano come parole intere, senza distinguere maiuscole e minuscole.</p></td>
                </tr>
            </table>

            <h2>2. Blindatura</h2>
            <p>Gli utenti fidati e gli amministratori non hanno le limitazioni dei punti 1 e 2.</p>
            <?php
            $casella('password_app_admin', 'Password applicazione solo per amministratori e utenti fidati', 'Gli altri ruoli non possono crearle né usarle.');
            $casella('html_grezzo', 'Niente HTML grezzo per chi non è amministratore', 'Toglie il permesso unfiltered_html: niente script, iframe o blocchi nascosti. Attenzione: se il cliente salva una pagina con una mappa o un video incorporato, l\'iframe può sparire. Su quei siti spegnere questa voce.');
            $casella('utenti_api', 'Elenco utenti dell\'API nascosto a chi non è loggato', '/wp-json/wp/v2/users risponde 404: i nomi utente non sono più pubblici.');
            $casella('oembed_autore', 'Autore tolto dai dati oEmbed');
            $casella('pagine_autore', 'Pagine autore chiuse', '?author=1 e /author/nome/ portano alla home per chi non è loggato.');
            $casella('editor_file', 'Editor di file del pannello disattivato', 'Nessuno può modificare il codice di temi e plugin dal pannello.');
            $casella('xmlrpc', 'XML-RPC disattivato');
            $casella('versione_wp', 'Versione di WordPress nascosta');
            ?>

            <h2>3. Eccezioni Security Optimizer</h2>
            <?php
            $casella('eccezioni_security', 'Eccezioni al blocco delle cartelle di Security Optimizer', 'Lascia raggiungibili i file che alcuni plugin chiamano direttamente (es. trp-ajax.php di TranslatePress).');
            echo '<p class="description" style="margin-left:24px">' . esc_html(T2ga_Sic_Eccezioni_Security::stato()) . '</p>';
            ?>

            <?php submit_button('Salva'); ?>
        </form>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="t2ga_sic_prova">
            <?php wp_nonce_field('t2ga_sic_prova'); ?>
            <?php submit_button('Invia un\'email di prova', 'secondary', 'submit', false); ?>
        </form>

        <h2 style="margin-top:32px">Registro eventi</h2>
        <?php
        $registro = get_option(T2GA_SIC_REGISTRO, array());
        if (!$registro) {
            echo '<p>Nessun evento registrato.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th style="width:150px">Quando</th><th style="width:170px">Tipo</th><th>Evento</th></tr></thead><tbody>';
            foreach ($registro as $evento) {
                printf(
                    '<tr><td>%s</td><td><code>%s</code></td><td><strong>%s</strong><br><span style="white-space:pre-line">%s</span></td></tr>',
                    esc_html($evento['quando']),
                    esc_html($evento['tipo']),
                    esc_html($evento['oggetto']),
                    esc_html($evento['testo'])
                );
            }
            echo '</tbody></table>';
        }
        ?>
    </div>
    <?php
}
