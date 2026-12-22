<?php
/**
 * @license Libre - Copyright (c) 2025 Auteur Original
 * Libre d'utilisation, modification et distribution sous conditions:
 * 1. Garder cette notice et la liste des contributeurs
 * 2. Partager toute modification
 * 3. Citer les contributeurs
 * 
 * Contributeurs:
 * - Auteur Original
 * - Laurent Petroff - Les Archers de Perols - (modif: 2026-12-22)
 * 
 * Dernière modification: 2026-12-22 par Laurent Petroff
 * Aide à l’attribution de la catégorie appropriée aux para-archers
 *
 */

require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Various.inc.php');
CheckTourSession(true);
checkFullACL(AclParticipants, 'pEntries', AclReadWrite);
require_once('Common/Fun_FormatText.inc.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Participants/lib.php');   // saveField() : même traitement que l'écran Participants
require_once(__DIR__ . '/lib.php');

$TourId = intval($_SESSION['TourId']);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['ParaFFTAToken'])) $_SESSION['ParaFFTAToken'] = bin2hex(random_bytes(16));
$messages = [];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['ParaFFTAToken'], $_POST['token'] ?? '')) {
            throw new RuntimeException('Session expirée (ou fichier trop volumineux), rechargez la page.');
        }
        if (isset($_POST['charger'])) {
            if (!empty($_FILES['pdf']['tmp_name']) && is_uploaded_file($_FILES['pdf']['tmp_name'])) {
                $source = $_FILES['pdf']['name'];
                $contenu = file_get_contents($_FILES['pdf']['tmp_name']);
            } else {
                $url = ffta_trouver_pdf();
                $_SESSION['ParaFFTALien'] = $url;
                $source = rawurldecode(basename($url));
                $contenu = ffta_http($url);
            }
            if (!str_starts_with($contenu, '%PDF')) throw new RuntimeException('Le fichier reçu n\'est pas un PDF.');
            $_SESSION['ParaFFTA'] = ['version' => FFTA_VERSION, 'source' => $source, 'liste' => ffta_lire_pdf($contenu)];
        }
        if (isset($_POST['appliquer'])) {
            if (IsBlocked(BIT_BLOCK_PARTICIPANT)) throw new RuntimeException('Les participants sont verrouillés.');
            $n = 0;
            foreach (($_POST['sel'] ?? []) as $EnId) {
                $EnId = intval($EnId);
                $div = (string)($_POST['div'][$EnId] ?? '');
                $q = safe_r_sql("select EnCode, EnIocCode, EnName, EnFirstName from Entries
                    where EnId=$EnId and EnTournament=$TourId");
                if (!($e = safe_fetch($q))) continue;
                $qui = "$e->EnFirstName $e->EnName";
                $d = safe_r_sql("select DivId from Divisions where DivTournament=$TourId and DivId=" . StrSafe_DB($div));
                if (!safe_num_rows($d)) continue;
                $double = safe_r_sql("select EnId from Entries where EnTournament=$TourId and EnId!=$EnId
                    and EnCode=" . StrSafe_DB($e->EnCode) . " and EnIocCode=" . StrSafe_DB($e->EnIocCode) . "
                    and EnDivision=" . StrSafe_DB($div));
                if (safe_num_rows($double)) {
                    $messages[] = "$qui : déjà inscrit en $div, non modifié.";
                    continue;
                }
                $JSON = [];
                saveField('division', $div, $EnId, $TourId);
                $n++;
                $c = safe_fetch(safe_r_sql("select EnClass from Entries where EnId=$EnId"));
                if (!$c->EnClass) $messages[] = "$qui : la classe est à ressaisir (incompatible avec $div).";
            }
            $messages[] = "$n division(s) mise(s) à jour.";

            $n = 0;
            foreach (($_POST['wc'] ?? []) as $EnId) {
                $EnId = intval($EnId);
                if (!safe_fetch(safe_r_sql("select EnId from Entries where EnId=$EnId and EnTournament=$TourId"))) continue;
                $JSON = [];
                saveField('wc', 1, $EnId, $TourId);
                $n++;
            }
            $messages[] = "$n fauteuil(s) roulant(s) coché(s).";
        }
    }
} catch (Throwable $e) {
    $messages[] = 'Erreur : ' . $e->getMessage();
}

$PAGE_TITLE = 'Para FFTA';
include('Common/Templates/head.php');

$token = $h($_SESSION['ParaFFTAToken']);
echo '<form method="post" enctype="multipart/form-data"><input type="hidden" name="token" value="' . $token . '">
<table class="Tabella"><tr><th class="Title">Liste des classifications nationales FFTA</th></tr>
<tr><td class="Center">Fichier à trouver sur <a href="https://www.ffta.fr/para#documents" target="_blank" rel="noopener">ffta.fr/para, rubrique Documents</a> : « Liste des classifications nationales »
' . (empty($_SESSION['ParaFFTALien']) ? '' : ' (<a href="' . $h($_SESSION['ParaFFTALien']) . '" target="_blank" rel="noopener">lien direct vers le PDF</a>)') . '</td></tr>
<tr><td class="Center">PDF local (laisser vide pour télécharger depuis ffta.fr) :
<input type="file" name="pdf" accept=".pdf"> <input type="submit" name="charger" value="Charger la liste"></td></tr></table></form>';

foreach ($messages as $m) echo '<p><b>' . $h($m) . '</b></p>';

// Une liste gardée en mémoire par une ancienne version est incomplète : on l'oublie
if (!empty($_SESSION['ParaFFTA']) && ($_SESSION['ParaFFTA']['version'] ?? '') !== FFTA_VERSION) {
    unset($_SESSION['ParaFFTA']);
    echo '<p><b>Le module a été mis à jour : cliquez sur « Charger la liste ».</b></p>';
}

if (!empty($_SESSION['ParaFFTA'])) {
    $liste = $_SESSION['ParaFFTA']['liste'];
    $existantes = [];
    $q = safe_r_sql("select DivId from Divisions where DivTournament=$TourId");
    while ($r = safe_fetch($q)) $existantes[] = $r->DivId;
    $debut = safe_fetch(safe_r_sql("select ToWhenFrom from Tournament where ToId=$TourId"))->ToWhenFrom;

    $inscrits = $nb = [];
    $q = safe_r_sql("select EnId, EnCode, EnName, EnFirstName, EnDivision, EnClass, EnWChair from Entries
        where EnTournament=$TourId order by EnFirstName, EnName");
    while ($r = safe_fetch($q)) {
        // IANSEO : EnFirstName = nom de famille, EnName = prénom
        $trouve = ffta_chercher($liste, $r->EnCode, $r->EnFirstName, $r->EnName);
        if (!$trouve) continue;
        [$r->fiche, $r->alerte] = $trouve;
        $inscrits[] = $r;
        $k = $r->fiche['licence'];
        $nb[$k] = ($nb[$k] ?? 0) + 1;
    }

    echo '<form method="post"><input type="hidden" name="token" value="' . $token . '">
<table class="Tabella"><tr><th class="Title" colspan="11">' . count($inscrits) . ' inscrit(s) trouvé(s) dans '
        . $h($_SESSION['ParaFFTA']['source']) . ' (' . count($liste) . ' licences)</th></tr>
<tr><th>Appliquer division</th><th>Licence</th><th>Archer</th><th>Classe para</th><th>Cat. Tir</th><th>Arme</th><th>Aides</th><th>Fauteuil roulant</th>
<th>Division actuelle</th><th>Division proposée</th><th>Remarque</th></tr>';

    foreach ($inscrits as $r) {
        $f = $r->fiche;
        $possibles = ffta_divisions($f['cat'], $f['arme'], $r->EnDivision);
        $choix = array_values(array_intersect($possibles, $existantes));
        $notes = $r->alerte ? [$r->alerte] : [];
        $cocher = !$r->alerte && count($choix) === 1 && $choix[0] !== $r->EnDivision;

        if (!$possibles) $notes[] = 'Pas de catégorie de tir dans la liste';
        elseif (!$choix) $notes[] = implode('/', $possibles) . ' absente de cette compétition';
        elseif (count($choix) > 1) { $notes[] = 'Choisir CL ou CO'; }
        elseif ($choix[0] === $r->EnDivision) $notes[] = 'Déjà correct';

        $revue = DateTime::createFromFormat('!d/m/y', $f['revue']);
        if ($revue && $revue->format('Y-m-d') < $debut) {
            $notes[] = 'Revue dépassée (' . $f['revue'] . ')';
            $cocher = false;
        }
        if ($nb[$f['licence']] > 1) {
            $notes[] = 'Inscrit plusieurs fois';
            $cocher = false;
        }

        // Case distincte de la division ; non pré-cochée si l'identité ou la revue est à vérifier
        $fauteuil = 'Non';
        if ($r->EnWChair) {
            $fauteuil = 'Oui';
        } elseif (ffta_fauteuil($f['cat'], $f['aides'] ?? '')) {
            $sur = !$r->alerte && !($revue && $revue->format('Y-m-d') < $debut);
            $fauteuil = '<label><input type="checkbox" name="wc[]" value="' . intval($r->EnId) . '"'
                . ($sur ? ' checked' : '') . '> Mettre Oui</label>';
        }

        $case = $liste_div = '';
        if ($choix && !(count($choix) === 1 && $choix[0] === $r->EnDivision)) {
            $case = '<input type="checkbox" name="sel[]" value="' . intval($r->EnId) . '"' . ($cocher ? ' checked' : '') . '>';
            $liste_div = '<select name="div[' . intval($r->EnId) . ']">';
            foreach ($choix as $c) $liste_div .= '<option>' . $h($c) . '</option>';
            $liste_div .= '</select>';
        }
        echo '<tr><td class="Center">' . $case . '</td><td>' . $h($r->EnCode) . '</td><td>' . $h("$r->EnFirstName $r->EnName")
            . '</td><td class="Center">' . $h($f['classe']) . '</td><td class="Center">' . $h($f['cat'])
            . '</td><td class="Center">' . $h($f['arme']) . '</td><td>' . $h($f['aides'] ?? '') . '</td><td class="Center">' . $fauteuil . '</td><td class="Center">' . $h($r->EnDivision)
            . '</td><td class="Center">' . $liste_div . '</td><td>' . $h(implode(' ; ', $notes)) . '</td></tr>';
    }
    echo '<tr><td class="Center" colspan="11"><input type="submit" name="appliquer" value="Appliquer la sélection"></td></tr></table></form>';

    if (!$inscrits) {
        echo '<p><b>Aucun inscrit de la compétition ouverte ne figure dans la liste.</b></p>';
    }
}

include('Common/Templates/tail.php');
