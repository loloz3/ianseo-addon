<?php
const FFTA_PAGE = 'https://www.ffta.fr/para';
const FFTA_VERSION = '1.3';   // à augmenter si les données lues changent

spl_autoload_register(function ($class) {
    if (str_starts_with($class, 'Smalot\\PdfParser\\')) {
        require __DIR__ . '/pdfparser/src/' . str_replace('\\', '/', $class) . '.php';
    }
});

function ffta_http($url)
{
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';
    $entetes = ['Accept: text/html,application/xhtml+xml,application/pdf,*/*;q=0.8', 'Accept-Language: fr-FR,fr;q=0.9'];
    $erreurs = [];

    // 1. Extension cURL de PHP
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => $entetes, CURLOPT_ENCODING => '']);
        // Sous Windows : utiliser les certificats du système (la vérification SSL reste active)
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($c, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $data = curl_exec($c);
        $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
        if ($data !== false && $code == 200) return $data;
        $erreurs[] = 'cURL PHP : ' . (curl_error($c) ?: "réponse HTTP $code");
    } else {
        $erreurs[] = 'cURL PHP : extension absente';
    }

    // 2. Flux PHP
    $contexte = stream_context_create(['http' => ['timeout' => 30,
        'header' => implode("\r\n", array_merge($entetes, ["User-Agent: $ua"]))]]);
    error_clear_last();
    $data = @file_get_contents($url, false, $contexte);
    if ($data !== false) return $data;
    $erreurs[] = 'flux PHP : ' . (error_get_last()['message'] ?? 'échec');

    // 3. Programme curl du système (présent dans Windows 10/11, macOS et la plupart des Linux)
    if (function_exists('proc_open')) {
        $sortie = tmpfile();
        $log = tmpfile();
        $p = @proc_open(['curl', '-sSL', '--fail', '--compressed', '--max-time', '30', '-A', $ua,
            '-H', $entetes[0], '-H', $entetes[1], $url], [1 => $sortie, 2 => $log], $tubes);
        if (is_resource($p)) {
            $retour = proc_close($p);
            rewind($sortie);
            rewind($log);
            if ($retour === 0) return stream_get_contents($sortie);
            $erreurs[] = 'curl système : ' . trim(stream_get_contents($log));
        } else {
            $erreurs[] = 'curl système : introuvable';
        }
    }

    throw new RuntimeException("Téléchargement impossible ($url). " . implode(' | ', $erreurs));
}

/** Trouve dans la page le PDF dont le nom commence (après la date) par « liste classifs nats licences ». */
function ffta_extraire_lien($html)
{
    preg_match_all('/href\s*=\s*["\']([^"\']+\.pdf)["\']/i', $html, $m);
    $trouves = [];
    foreach ($m[1] as $href) {
        $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
        $nom = basename(rawurldecode($href));
        if (!preg_match('/liste[ _-]+classifs[ _-]+nats[ _-]+licences/i', $nom)) continue;
        if (!str_starts_with($href, 'http')) $href = 'https://www.ffta.fr/' . ltrim($href, '/');
        $trouves[$nom] = str_replace(' ', '%20', $href);
    }
    if (!$trouves) return null;
    krsort($trouves);   // les noms commencent par AA-MM-JJ : le plus récent en premier
    return reset($trouves);
}

function ffta_trouver_pdf()
{
    $url = ffta_extraire_lien(ffta_http(FFTA_PAGE));
    if (!$url) throw new RuntimeException('Page FFTA lue, mais aucun PDF « liste classifs nats licences » trouvé.');
    return $url;
}

/** Clé de comparaison d'une licence : majuscules, sans zéros de tête. */
function ffta_cle($licence)
{
    return ltrim(strtoupper(trim((string)$licence)), '0');
}

/** PDF (contenu binaire) -> [clé licence => fiche]. */
function ffta_lire_pdf($contenu)
{
    // Bord gauche de chaque colonne, en points PDF. À ajuster si la mise en page change.
    $colonnes = ['nom' => 0, 'prenom' => 119, 'licence' => 193, 'nat' => 267, 'sexe' => 292, 'classe' => 318,
        'cat' => 353, 'date' => 392, 'statut' => 461, 'revue' => 498, 'aides' => 551, 'perm' => 754,
        'dg' => 789, 'arme' => 813];
    $liste = [];
    $doc = (new Smalot\PdfParser\Parser())->parseContent($contenu);
    foreach ($doc->getPages() as $page) {
        $lignes = [];
        foreach ($page->getDataTm() as [$tm, $texte]) {
            if (trim($texte) === '') continue;
            $y = (float)$tm[5];
            $cle = null;
            foreach ($lignes as $k => $l) {
                if (abs($l['y'] - $y) < 5) { $cle = $k; break; }
            }
            if ($cle === null) {
                $cle = count($lignes);
                $lignes[$cle] = ['y' => $y];
            }
            foreach ($colonnes as $nom => $x) {
                if ($tm[4] >= $x) $col = $nom;
            }
            $lignes[$cle][$col] = trim(($lignes[$cle][$col] ?? '') . ' ' . trim($texte));
        }
        foreach ($lignes as $l) {
            if (!preg_match('/^\d{6,7}[A-Za-z]$/', $l['licence'] ?? '')) continue;
            $liste[ffta_cle($l['licence'])] = $l + array_fill_keys(array_keys($colonnes), '');
        }
    }
    if (count($liste) < 50) {
        throw new RuntimeException('Seulement ' . count($liste) . ' licences lues : le format du PDF a probablement changé.');
    }
    return $liste;
}

/** Cat. Tir + Arme -> divisions IANSEO possibles (la division actuelle départage CL et CO). */
function ffta_divisions($cat, $arme, $actuelle)
{
    $cat = str_replace([' ', 'é', 'É', '.'], ['', 'E', 'E', ''], strtoupper($cat));
    $fixes = ['HV1' => 'HV1', 'HV2-3' => 'HV2', 'HV2/3' => 'HV2', 'W1' => 'W1', 'SUP1' => 'SU1', 'SUP2' => 'SU2'];
    if (isset($fixes[$cat])) return [$fixes[$cat]];

    // HL = « HV Libre » (HVL dans la liste)
    $prefixes = ['FED' => 'FE', 'OPEN' => 'OP', 'CRIT' => 'CR', 'CHAL' => 'CH', 'HVL' => 'HL', 'HVLIB' => 'HL'];
    if (!isset($prefixes[$cat])) return [];

    $armes = array_values(array_intersect(explode('/', strtoupper($arme)), ['CL', 'CO']));
    $courante = preg_match('/(CL|CO)$/', $actuelle, $m) ? $m[1] : '';
    if ($courante && (!$armes || in_array($courante, $armes))) $armes = [$courante];
    if (!$armes) $armes = ['CL', 'CO'];
    return array_map(fn($a) => $prefixes[$cat] . $a, $armes);
}

/** « Lê-Anne  DUPONT » -> « leannedupont » : comparaison sans accents, espaces ni tirets. */
function ffta_nom($texte)
{
    $t = mb_strtolower((string)$texte, 'UTF-8');
    $t = strtr($t, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ÿ' => 'y']);
    return preg_replace('/[^a-z]/', '', $t);
}

/** Cherche un inscrit : licence exacte, puis numéro sans la lettre, puis nom + prénom. */
function ffta_chercher($liste, $code, $nom, $prenom)
{
    $k = ffta_cle($code);
    if (isset($liste[$k])) return [$liste[$k], ''];

    $chiffres = fn($c) => ltrim(preg_replace('/\D/', '', (string)$c), '0');
    if ($chiffres($code) !== '') {
        foreach ($liste as $f) {
            if ($chiffres($f['licence']) === $chiffres($code)) {
                return [$f, "Licence différente : {$f['licence']} dans la liste, à vérifier"];
            }
        }
    }
    $cible = ffta_nom($nom) . '|' . ffta_nom($prenom);
    $trouves = array_values(array_filter($liste, fn($f) => ffta_nom($f['nom']) . '|' . ffta_nom($f['prenom']) === $cible));
    if ($cible !== '|' && count($trouves) === 1) {
        return [$trouves[0], "Trouvé par le nom seul (licence {$trouves[0]['licence']}), à vérifier"];
    }
    return null;
}

/** Cocher « Fauteuil roulant » ? Tous les para hors FED ; en FED (ou sans catégorie) seulement si fauteuil/tabouret. */
function ffta_fauteuil($cat, $aides)
{
    if (preg_match('/fauteuil|tabouret/i', $aides)) return true;
    $cat = mb_strtoupper(trim($cat), 'UTF-8');
    return $cat !== '' && !str_starts_with($cat, 'F');   // FED / Féd.
}
