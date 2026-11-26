<?php
date_default_timezone_set('Europe/Paris');

$unJour = 24 * 3600;

// nombre d'essai avant suppression
$suppressionApresEssais = 10;

// ---------- dossiers de données (hors du dossier public) ----------
$dossierData = dirname(__DIR__, 2) . '/edt-data';
foreach ([$dossierData, $dossierData . '/sessions', $dossierData . '/cache'] as $dossier) {
    if (!is_dir($dossier)) mkdir($dossier, 0700, true);
}

// ---------- session ----------
// les sessions sont rangées dans notre dossier pour qu'elles ne soient pas
// effacées par les autres sites du serveur
session_save_path($dossierData . '/sessions');
ini_set('session.gc_maxlifetime', 30 * $unJour);
session_set_cookie_params([
    'lifetime' => 15 * $unJour,
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']),
]);
session_start();

// ---------- base de données ----------
$bdd = new PDO('sqlite:' . $dossierData . '/edt.sqlite');
$bdd->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$bdd->exec("CREATE TABLE IF NOT EXISTS utilisateurs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    identifiant TEXT UNIQUE NOT NULL COLLATE NOCASE,
    mot_de_passe TEXT NOT NULL,
    groupe TEXT NOT NULL,
    echecs INTEGER NOT NULL DEFAULT 0,
    bloque_jusqua INTEGER NOT NULL DEFAULT 0,
    derniere_activite INTEGER NOT NULL DEFAULT 0
)");
$bdd->exec("CREATE TABLE IF NOT EXISTS devoirs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    utilisateur_id INTEGER NOT NULL,
    matiere TEXT,
    description TEXT NOT NULL,
    pour TEXT NOT NULL
)");

// base créée avec l'ancienne version : on ajoute les colonnes qui manquent
$colonnes = $bdd->query('PRAGMA table_info(utilisateurs)')->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('echecs', $colonnes)) {
    $bdd->exec('ALTER TABLE utilisateurs ADD COLUMN echecs INTEGER NOT NULL DEFAULT 0');
    $bdd->exec('ALTER TABLE utilisateurs ADD COLUMN bloque_jusqua INTEGER NOT NULL DEFAULT 0');
    $bdd->exec('ALTER TABLE utilisateurs ADD COLUMN derniere_activite INTEGER NOT NULL DEFAULT 0');
    $bdd->exec('UPDATE utilisateurs SET derniere_activite = ' . time());
}

// ---------- fonctions communes ----------

function supprimerCompte($bdd, $id) {
    $req = $bdd->prepare('DELETE FROM devoirs WHERE utilisateur_id = ?');
    $req->execute([$id]);
    $req = $bdd->prepare('DELETE FROM utilisateurs WHERE id = ?');
    $req->execute([$id]);
}

// temps avant suppressions puis suppression 
$limite = time() - 30 * $unJour;
$bdd->exec("DELETE FROM devoirs WHERE utilisateur_id IN (SELECT id FROM utilisateurs WHERE derniere_activite < $limite)");
$bdd->exec("DELETE FROM utilisateurs WHERE derniere_activite < $limite");

// ---------- les groupes : année => TD => TP ----------
$groupes = [
    'BUT1' => [
        'BUT1-TD1' => ['TPA', 'TPB'],
        'BUT1-TD2' => ['TPC', 'TPD'],
        'BUT1-TD3' => ['TPE'],
    ],
    'BUT2' => [
        'BUT2-TD1'     => ['TPA', 'TPB'],
        'BUT2-TD2'     => ['TPC', 'TPD'],
        'BUT2-TD3-APP' => ['TPA', 'TPB'],
    ],
    'BUT3' => [
        'BUT3-TD1'     => ['TPA', 'TPB'],
        'BUT3-TD2-APP' => ['TPA'],
        'BUT3-TD3-APP' => ['TPB'],
    ],
];

// lien iCal de l'ADE pour chaque groupe
// Les adresses ICS sont configurees dans le dossier prive des donnees.
$fichierUrlsIcs = $dossierData . '/calendriers.local.php';
$urlsIcs = is_file($fichierUrlsIcs) ? require $fichierUrlsIcs : [];


$couleurs = ['#a97ef2', '#f28fb4', '#5aa9f0', '#f0a35e', '#4fc79a', '#e0b93f', '#d27cf0', '#4cc3d9', '#ea6f68', '#9bb85f'];

function groupeValide($cle, $groupes) {
    foreach ($groupes as $annee => $tds) {
        foreach ($tds as $td => $tps) {
            foreach ($tps as $tp) {
                if ($td . '-' . $tp == $cle) return true;
            }
        }
    }
    return false;
}

// affiche les 3 listes année / TD / TP + le champ caché "groupe"
function choixGroupe($groupes, $choisi = '') {
    $anneeChoisie = '';
    $tdChoisi = '';
    $tpChoisi = '';
    foreach ($groupes as $annee => $tds) {
        foreach ($tds as $td => $tps) {
            foreach ($tps as $tp) {
                if ($td . '-' . $tp == $choisi) {
                    $anneeChoisie = $annee;
                    $tdChoisi = $td;
                    $tpChoisi = $tp;
                }
            }
        }
    }
    ?>
    <div class="choix-groupe">
      <select id="annee"></select>
      <select id="td"></select>
      <select id="tp"></select>
    </div>
    <input type="hidden" name="groupe" id="groupe">
    <script>
      var groupes = <?= json_encode($groupes) ?>;
      var choisi = {
        annee: <?= json_encode($anneeChoisie) ?>,
        td: <?= json_encode($tdChoisi) ?>,
        tp: <?= json_encode($tpChoisi) ?>
      };
      var listeAnnee = document.getElementById('annee');
      var listeTd = document.getElementById('td');
      var listeTp = document.getElementById('tp');
      var champGroupe = document.getElementById('groupe');

      function remplir(liste, valeurs, valeurChoisie) {
        liste.innerHTML = '';
        for (var i = 0; i < valeurs.length; i++) {
          var option = document.createElement('option');
          option.value = valeurs[i];
          option.textContent = valeurs[i].replace(/^BUT\d-/, ''); // "BUT2-TD1" -> "TD1"
          if (valeurs[i] == valeurChoisie) option.selected = true;
          liste.appendChild(option);
        }
      }
      function majTd() {
        remplir(listeTd, Object.keys(groupes[listeAnnee.value]), choisi.td);
        choisi.td = '';
        majTp();
      }
      function majTp() {
        remplir(listeTp, groupes[listeAnnee.value][listeTd.value], choisi.tp);
        choisi.tp = '';
        majGroupe();
      }
      function majGroupe() {
        champGroupe.value = listeTd.value + '-' + listeTp.value;
      }

      listeAnnee.onchange = majTd;
      listeTd.onchange = majTp;
      listeTp.onchange = majGroupe;
      remplir(listeAnnee, Object.keys(groupes), choisi.annee);
      majTd();
    </script>
    <?php
}
