# Tortuga Sicurezza

Plugin di sicurezza standard di [Tortuga](https://www.tortugaweb.it) per tutti i siti WordPress che gestiamo.
Chiude i buchi più usati per pubblicare spam con un account rubato e avvisa subito se succede qualcosa di sospetto.

Impostazioni: **Impostazioni → Tortuga Sicurezza**. Tutto è acceso di default.

## 1. Sentinella
Email a `assistenza@tortugaweb.it` (modificabile) quando:
- un utente non fidato crea più di **3** contenuti in un giorno (anche programmati o bozze), ne pubblica più di 3 o ne ha più di 3 programmati in coda;
- un contenuto pubblicato o programmato contiene **parole sospette** (casino, bet, slot, crypto…) o più di **2 link esterni**;
- un utente non fidato modifica la **home** o un'altra **pagina**;
- viene creato un **utente**, cambiato un **ruolo**, creata una **password applicazione**;
- il plugin viene **disattivato**.

Al massimo un'email all'ora per tipo di evento; il resto arriva in un riepilogo e resta nel registro (ultimi 100 eventi).
**Utenti fidati**: email su un dominio fidato (`tortugaweb.it`) o nell'elenco. Il ruolo non conta.

## 2. Blindatura
Ogni voce ha il suo interruttore. Amministratori e utenti fidati non hanno le limitazioni dei punti 1 e 2
(così continuano a funzionare i collegamenti automatici di Tortuga, anche con ruolo Editore).

1. Password applicazione solo per amministratori e utenti fidati.
2. Niente HTML grezzo (`unfiltered_html`) per gli altri. ⚠️ Un iframe (mappa, video) salvato da un Editore può sparire: su quei siti spegnere la voce.
3. Elenco utenti dell'API (`/wp-json/wp/v2/users`) nascosto a chi non è loggato.
4. Autore tolto dai dati oEmbed.
5. Pagine autore (`?author=`, `/author/…`) reindirizzate alla home.
6. Editor di file del pannello disattivato.
7. XML-RPC disattivato.
8. Versione di WordPress nascosta.

## 3. Eccezioni Security Optimizer
Era il plugin "Tortuga Eccezioni Security Optimizer". Con "Blocca e proteggi le cartelle di sistema" attivo,
lascia raggiungibili i file che alcuni plugin chiamano direttamente (oggi: `trp-ajax.php` di TranslatePress).
Per aggiungere un caso: una riga in `ECCEZIONI` (`inc/eccezioni-security.php`).

**Passaggio dal vecchio plugin**: prima attivare Tortuga Sicurezza, poi disattivare ed eliminare
"Tortuga Eccezioni Security Optimizer" (altrimenti per un momento tornano le regole di blocco).

## Pubblicare una nuova versione
1. Modifica i file e porta il numero di versione sia in `Version:` sia in `T2GA_SIC_VERSIONE` (`tortuga-sicurezza.php`).
2. Commit e push su `main`.
3. Crea la release con tag `v1.x.y` **come pre-release** e provala sul sito di staging
   (in `wp-config.php` dello staging: `define('T2GA_AGGIORNAMENTI_PRERELEASE', true);`).
4. Se va tutto bene, togli la spunta "pre-release": arriva a tutti i siti (entro 6 ore).

Fonte: NAS `Web/Plugins/tortuga-sicurezza/`. GitHub è solo il canale di pubblicazione.
