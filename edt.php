<?php
require __DIR__ . '/config.php';

// pas connecté -> retour à l'accueil
if (!isset($_SESSION['id'])) {
    header('Location: index.php');
    exit;
}

$req = $bdd->prepare('SELECT * FROM utilisateurs WHERE id = ?');
$req->execute([$_SESSION['id']]);
$utilisateur = $req->fetch(PDO::FETCH_ASSOC);
if (!$utilisateur) {
    session_destroy();
    header('Location: index.php');
    exit;
}
$idUtilisateur = $utilisateur['id'];

// déconnexion automatique après 15 jours sans venir
if (time() - $utilisateur['derniere_activite'] > 15 * $unJour) {
    session_destroy();
    header('Location: index.php?expire=1');
    exit;
}

// on note la visite, et on prolonge le cookie de session de 15 jours
$req = $bdd->prepare('UPDATE utilisateurs SET derniere_activite = ? WHERE id = ?');
$req->execute([time(), $idUtilisateur]);
$p = session_get_cookie_params();
setcookie(session_name(), session_id(), [
    'expires'  => time() + 15 * $unJour,
    'path'     => $p['path'],
    'domain'   => $p['domain'],
    'secure'   => $p['secure'],
    'httponly' => true,
    'samesite' => 'Lax',
]);

// ---------- fonctions ----------

// "R3.01 - Dev Web" -> ['R3-01', 'Dev Web'] ; sans code -> ['', texte complet]
function lireMatiere($texte) {
    if (!preg_match('/\b(R|SAE|S)(\d+)[-.](\d+)\b/i', $texte, $m)) {
        return ['', trim($texte)];
    }
    $code = strtoupper($m[1] . $m[2] . '-' . $m[3]);

    $nom = str_replace($m[0], '', $texte);
    $nom = preg_replace('/\bBUT\d\S*/', '', $nom);          // enlève les noms de groupe
    $nom = preg_replace('/\s+/', ' ', $nom);
    $nom = preg_replace('/^[\s\-–:\/,.]+|[\s\-–:\/,.]+$/u', '', $nom);
    return [$code, $nom];
}

// la couleur dépend du code, donc c'est toujours la même pour une matière
function couleurMatiere($code, $couleurs) {
    if ($code == '' || $code == 'Autre') return '#8a809c';
    return $couleurs[abs(crc32($code)) % count($couleurs)];
}

function recupererIcs($url, $dossierCache, $dureeCache) {
    $fichier = $dossierCache . '/' . md5($url) . '.ics';
    $fichierEchec = $fichier . '.echec';
    $existe = file_exists($fichier);

    // le cache est encore frais
    if ($existe && time() - filemtime($fichier) < $dureeCache) {
        return [file_get_contents($fichier), filemtime($fichier), true];
    }

    // si l'ADE a raté il y a moins d'une minute, on ne réessaie pas (sinon la page est lente)
    $dernierEchec = file_exists($fichierEchec) ? filemtime($fichierEchec) : 0;
    if (time() - $dernierEchec >= 60) {
        $contexte = stream_context_create(['http' => ['timeout' => 5]]);
        $contenu = @file_get_contents($url, false, $contexte);
        if ($contenu !== false && strpos($contenu, 'BEGIN:VCALENDAR') !== false) {
            file_put_contents($fichier, $contenu);
            @unlink($fichierEchec);
            return [$contenu, time(), true];
        }
        touch($fichierEchec);
    }

    // l'ADE ne répond pas : on garde les dernières données si on en a
    if ($existe) return [file_get_contents($fichier), filemtime($fichier), false];
    return [false, 0, false];
}

function lireDate($valeur) {
    $fuseau = substr($valeur, -1) === 'Z' ? 'UTC' : 'Europe/Paris';
    $date = new DateTime($valeur, new DateTimeZone($fuseau));
    $date->setTimezone(new DateTimeZone('Europe/Paris'));
    return $date;
}

function lireCours($contenu) {
    $contenu = preg_replace("/\r?\n[ \t]/", '', $contenu);
    $listeCours = [];
    foreach (explode('BEGIN:VEVENT', $contenu) as $i => $bloc) {
        if ($i == 0) continue;
        $champs = [];
        foreach (preg_split("/\r?\n/", $bloc) as $ligne) {
            if (strpos($ligne, ':') === false) continue;
            [$cle, $valeur] = explode(':', $ligne, 2);
            $cle = explode(';', $cle)[0];
            $champs[$cle] = str_replace(['\\n', '\\,', '\\;'], [' - ', ',', ';'], $valeur);
        }
        if (!isset($champs['DTSTART'], $champs['DTEND'])) continue;

        $resume = $champs['SUMMARY'] ?? 'Cours';
        [$code, $nom] = lireMatiere($resume);
        $listeCours[] = [
            'debut'  => lireDate(trim($champs['DTSTART'])),
            'fin'    => lireDate(trim($champs['DTEND'])),
            'resume' => $resume,
            'code'   => $code,
            'nom'    => $nom,
            'salle'  => trim($champs['LOCATION'] ?? '?'),
        ];
    }
    usort($listeCours, fn($a, $b) => $a['debut'] <=> $b['debut']);
    return $listeCours;
}

function nomJour($jour, $aujourdhui, $demain) {
    if ($jour == $aujourdhui) return "aujourd'hui";
    if ($jour == $demain) return 'demain';
    $noms = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $date = new DateTime($jour);
    return $noms[$date->format('w')] . ' ' . $date->format('d/m');
}

// liste déroulante des matières (celles trouvées dans l'emploi du temps)
function selectMatiere($matieres, $choisie = '') {
    // matière d'un ancien devoir qui n'est plus dans l'emploi du temps : on la garde
    if ($choisie != '' && $choisie != 'Autre' && !isset($matieres[$choisie])) {
        $matieres[$choisie] = '';
    }
    echo '<select name="matiere">';
    foreach ($matieres as $code => $nom) {
        $texte = $code . ($nom ? ' – ' . $nom : '');
        echo '<option value="' . htmlspecialchars($code) . '"' . ($code == $choisie ? ' selected' : '') . '>'
           . htmlspecialchars($texte) . '</option>';
    }
    echo '<option value="Autre"' . ($choisie == 'Autre' ? ' selected' : '') . '>Autre</option>';
    echo '</select>';
}

// lit le formulaire d'un devoir (ajout ou modification), null si invalide
function lireFormulaireDevoir() {
    preg_match('/^.{0,200}/su', trim($_POST['description'] ?? ''), $morceau);
    $description = $morceau[0] ?? '';
    $pour = $_POST['pour'] ?? '';
    $matiere = $_POST['matiere'] ?? '';
    if (!preg_match('/^(Autre|[A-Z]+\d+-\d+)$/', $matiere)) $matiere = 'Autre';

    if ($description === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $pour)) return null;
    return [$matiere, $description, $pour];
}

// ---------- formulaires ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'ajouter') {
        $devoir = lireFormulaireDevoir();
        if ($devoir) {
            $req = $bdd->prepare('INSERT INTO devoirs (utilisateur_id, matiere, description, pour) VALUES (?, ?, ?, ?)');
            $req->execute([$idUtilisateur, $devoir[0], $devoir[1], $devoir[2]]);
        }
    } elseif ($action === 'modifier') {
        $devoir = lireFormulaireDevoir();
        if ($devoir) {
            // le "AND utilisateur_id" empêche de modifier les devoirs des autres
            $req = $bdd->prepare('UPDATE devoirs SET matiere = ?, description = ?, pour = ? WHERE id = ? AND utilisateur_id = ?');
            $req->execute([$devoir[0], $devoir[1], $devoir[2], (int)($_POST['id'] ?? 0), $idUtilisateur]);
        }
    } elseif ($action === 'fait') {
        $req = $bdd->prepare('DELETE FROM devoirs WHERE id = ? AND utilisateur_id = ?');
        $req->execute([(int)($_POST['id'] ?? 0), $idUtilisateur]);
    } elseif ($action === 'changer_groupe') {
        $groupe = $_POST['groupe'] ?? '';
        if (groupeValide($groupe, $groupes)) {
            $req = $bdd->prepare('UPDATE utilisateurs SET groupe = ? WHERE id = ?');
            $req->execute([$groupe, $idUtilisateur]);
        }
    } elseif ($action === 'deconnexion') {
        session_destroy();
        header('Location: index.php');
        exit;
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// ---------- emploi du temps ----------
$aujourdhui = date('Y-m-d');
$demain = date('Y-m-d', strtotime('+1 day'));
$dimancheCetteSemaine = date('Y-m-d', strtotime('sunday this week'));
$dimancheSuivant = date('Y-m-d', strtotime('sunday next week'));

$urlIcs = $urlsIcs[$utilisateur['groupe']] ?? '';
$contenu = false;
$adeOk = true;
$dateDonnees = 0;
if ($urlIcs) {
    [$contenu, $dateDonnees, $adeOk] = recupererIcs($urlIcs, $dossierData . '/cache', 600);
}
$listeCours = $contenu ? lireCours($contenu) : [];

// les matières sont trouvées toutes seules dans l'emploi du temps : code => nom
$matieres = [];
foreach ($listeCours as $c) {
    if ($c['code'] == '') continue;
    $code = $c['code'];
    if (!isset($matieres[$code])) {
        $matieres[$code] = $c['nom'];
    } elseif ($c['nom'] != '' && ($matieres[$code] == '' || strlen($c['nom']) < strlen($matieres[$code]))) {
        $matieres[$code] = $c['nom']; // on garde le nom le plus court (sans "TD", "CM"...)
    }
}
ksort($matieres);

$joursAffiches = [];
foreach ($listeCours as $c) {
    $jour = $c['debut']->format('Y-m-d');
    if ($jour < $aujourdhui || $jour > $dimancheSuivant) continue;
    $joursAffiches[$jour][] = $c;
}
$maintenant = new DateTime();

// ---------- devoirs de l'utilisateur ----------
$req = $bdd->prepare('SELECT * FROM devoirs WHERE utilisateur_id = ? ORDER BY pour');
$req->execute([$idUtilisateur]);
$devoirs = $req->fetchAll(PDO::FETCH_ASSOC);
$idModif = (int)($_GET['modifier'] ?? 0);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Mon EDT</title>
<link rel="icon" href="favicon.ico">
<link rel="stylesheet" href="style.css">
</head>
<body>

<div class="entete">
  <div>
    <img src="favicon.ico" alt="" width="28" height="28">
    <?= htmlspecialchars($utilisateur['identifiant']) ?><span class="groupe">@<?= htmlspecialchars($utilisateur['groupe']) ?></span>
  </div>
  <form method="post">
    <input type="hidden" name="action" value="deconnexion">
    <button type="submit" class="gris">exit</button>
  </form>
</div>

<?php if ($urlIcs && !$adeOk): ?>
  <div class="alerte">
    <?php if ($contenu): ?>
      L'ADE ne répond pas. Voici l'emploi du temps enregistré le
      <?= date('d/m', $dateDonnees) ?> à <?= date('H:i', $dateDonnees) ?>, il peut ne pas être à jour.
    <?php else: ?>
      L'ADE ne répond pas et aucun emploi du temps n'est enregistré pour ton groupe. Réessaie plus tard.
    <?php endif; ?>
  </div>
<?php endif; ?>

<details>
  <summary>changer de groupe</summary>
  <form method="post">
    <input type="hidden" name="action" value="changer_groupe">
    <?php choixGroupe($groupes, $utilisateur['groupe']); ?>
    <button type="submit">enregistrer</button>
  </form>
</details>

<h1>devoirs</h1>
<?php if (!$devoirs): ?>
  <p>Aucun devoir 🎉</p>
<?php endif; ?>
<?php foreach ($devoirs as $d): ?>
  <?php $couleur = couleurMatiere($d['matiere'], $couleurs); ?>
  <?php if ($d['id'] == $idModif): ?>

    <div class="carte" style="--couleur: <?= htmlspecialchars($couleur) ?>">
      <form method="post">
        <input type="hidden" name="action" value="modifier">
        <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
        <?php selectMatiere($matieres, $d['matiere']); ?>
        <input type="text" name="description" value="<?= htmlspecialchars($d['description']) ?>" maxlength="200" required>
        <input type="date" name="pour" value="<?= htmlspecialchars($d['pour']) ?>" required>
        <div class="boutons">
          <button type="submit">enregistrer</button>
          <a class="bouton gris" href="edt.php">annuler</a>
        </div>
      </form>
    </div>

  <?php else: ?>

    <div class="devoir" style="--couleur: <?= htmlspecialchars($couleur) ?>">
      <div>
        <strong><?= htmlspecialchars($d['matiere']) ?></strong> <?= htmlspecialchars($matieres[$d['matiere']] ?? '') ?><br>
        <?= htmlspecialchars($d['description']) ?><br>
        <small class="<?= $d['pour'] < $aujourdhui ? 'retard' : '' ?>">pour <?= nomJour($d['pour'], $aujourdhui, $demain) ?></small>
      </div>
      <div class="actions">
        <a class="bouton gris" href="?modifier=<?= (int)$d['id'] ?>" title="modifier">✎</a>
        <form method="post">
          <input type="hidden" name="action" value="fait">
          <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <button type="submit" title="fait">✓</button>
        </form>
      </div>
    </div>

  <?php endif; ?>
<?php endforeach; ?>

<details>
  <summary>+ ajouter un devoir</summary>
  <form method="post">
    <input type="hidden" name="action" value="ajouter">
    <?php selectMatiere($matieres); ?>
    <input type="text" name="description" placeholder="Quoi faire ?" maxlength="200" required>
    <input type="date" name="pour" value="<?= $demain ?>" required>
    <button type="submit">ajouter</button>
  </form>
</details>

<?php if (!$urlIcs): ?>
  <h1>emploi du temps</h1>
  <p>L'emploi du temps de ton groupe n'est pas encore configuré.</p>
<?php elseif (!$joursAffiches && ($adeOk || $contenu)): ?>
  <h1>emploi du temps</h1>
  <p>Aucun cours trouvé pour les 2 prochaines semaines.</p>
<?php endif; ?>
<?php $semaineAffichee = ''; ?>
<?php foreach ($joursAffiches as $jour => $cours): ?>
  <?php $semaine = $jour <= $dimancheCetteSemaine ? 'cette semaine' : 'semaine prochaine'; ?>
  <?php if ($semaine != $semaineAffichee): $semaineAffichee = $semaine; ?>
    <h1><?= $semaine ?></h1>
  <?php endif; ?>
  <h2><?= nomJour($jour, $aujourdhui, $demain) ?></h2>
  <?php foreach ($cours as $c):
    $classe = '';
    if ($c['fin'] < $maintenant) $classe = 'fini';
    elseif ($c['debut'] <= $maintenant) $classe = 'en-cours';
  ?>
    <div class="cours <?= $classe ?>" style="--couleur: <?= htmlspecialchars(couleurMatiere($c['code'], $couleurs)) ?>">
      <div class="heure"><?= $c['debut']->format('H:i') ?> – <?= $c['fin']->format('H:i') ?></div>
      <div class="salle"><?= htmlspecialchars($c['salle']) ?></div>
      <div class="nom">
        <?php if ($c['code'] != ''): ?>
          <strong><?= htmlspecialchars($c['code']) ?></strong> <?= htmlspecialchars($c['nom']) ?>
        <?php else: ?>
          <?= htmlspecialchars($c['resume']) ?>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
<?php endforeach; ?>
</body>
</html>
