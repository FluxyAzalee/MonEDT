<?php
require __DIR__ . '/config.php';

// déjà connecté -> direct sur l'emploi du temps
if (isset($_SESSION['id'])) {
    header('Location: edt.php');
    exit;
}

$erreur = '';
if (isset($_GET['expire'])) {
    $erreur = "Tu as été déconnecté après 15 jours d'inactivité.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $identifiant = trim($_POST['identifiant'] ?? '');
    $mdp = $_POST['mot_de_passe'] ?? '';

    if ($action === 'connexion') {
        $req = $bdd->prepare('SELECT * FROM utilisateurs WHERE identifiant = ?');
        $req->execute([$identifiant]);
        $utilisateur = $req->fetch(PDO::FETCH_ASSOC);

        if ($utilisateur && $utilisateur['bloque_jusqua'] > time()) {
            // compte bloqué : on ne teste même pas le mot de passe
            $minutes = ceil(($utilisateur['bloque_jusqua'] - time()) / 60);
            $erreur = "Trop d'essais. Réessaie dans $minutes min.";

        } elseif ($utilisateur && password_verify($mdp, $utilisateur['mot_de_passe'])) {
            $req = $bdd->prepare('UPDATE utilisateurs SET echecs = 0, bloque_jusqua = 0, derniere_activite = ? WHERE id = ?');
            $req->execute([time(), $utilisateur['id']]);
            session_regenerate_id(true);
            $_SESSION['id'] = $utilisateur['id'];
            header('Location: edt.php');
            exit;

        } else {
            $erreur = 'Identifiant ou mot de passe incorrect.';

            if ($utilisateur) {
                $echecs = $utilisateur['echecs'] + 1;

                if ($suppressionApresEssais > 0 && $echecs >= $suppressionApresEssais) {
                    supprimerCompte($bdd, $utilisateur['id']);
                    $erreur = "Trop d'essais : le compte a été supprimé.";
                } else {
                    // 3 essais -> 1 min, 5 essais -> 10 min, 8 essais -> 15 min
                    $attente = 0;
                    if ($echecs == 3) $attente = 60;
                    if ($echecs == 5) $attente = 10 * 60;
                    if ($echecs == 8) $attente = 15 * 60;

                    $req = $bdd->prepare('UPDATE utilisateurs SET echecs = ?, bloque_jusqua = ? WHERE id = ?');
                    $req->execute([$echecs, $attente ? time() + $attente : 0, $utilisateur['id']]);

                    if ($attente) {
                        $erreur = "Trop d'essais. Réessaie dans " . ($attente / 60) . " min.";
                    }
                }
            }
        }

    } elseif ($action === 'inscription') {
        $groupe = $_POST['groupe'] ?? '';

        if (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $identifiant)) {
            $erreur = 'Identifiant : 3 à 30 caractères (lettres, chiffres, _ . -).';
        } elseif (strlen($mdp) < 8) {
            $erreur = 'Le mot de passe doit faire au moins 8 caractères.';
        } elseif ($mdp !== ($_POST['confirmation'] ?? '')) {
            $erreur = 'Les deux mots de passe sont différents.';
        } elseif (!groupeValide($groupe, $groupes)) {
            $erreur = 'Groupe invalide.';
        } else {
            try {
                $req = $bdd->prepare('INSERT INTO utilisateurs (identifiant, mot_de_passe, groupe, derniere_activite) VALUES (?, ?, ?, ?)');
                $req->execute([$identifiant, password_hash($mdp, PASSWORD_DEFAULT), $groupe, time()]);
                session_regenerate_id(true);
                $_SESSION['id'] = $bdd->lastInsertId();
                header('Location: edt.php');
                exit;
            } catch (PDOException $e) {
                $erreur = 'Cet identifiant est déjà pris.';
            }
        }
    }
}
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

<h1 class="titre"><img src="favicon.ico" alt="" width="44" height="44">mon_edt</h1>

<?php if ($erreur): ?>
  <div class="erreur"><?= htmlspecialchars($erreur) ?></div>
<?php endif; ?>

<div class="carte">
  <form method="post">
    <input type="hidden" name="action" value="connexion">
    <input type="text" name="identifiant" placeholder="identifiant" autocomplete="username" required>
    <input type="password" name="mot_de_passe" placeholder="mot de passe" autocomplete="current-password" required>
    <button type="submit">se connecter</button>
  </form>
</div>

<details <?= ($_POST['action'] ?? '') === 'inscription' ? 'open' : '' ?>>
  <summary>+ créer un compte</summary>
  <form method="post">
    <input type="hidden" name="action" value="inscription">
    <input type="text" name="identifiant" placeholder="choisis un identifiant" maxlength="30" autocomplete="username" required>
    <input type="password" name="mot_de_passe" placeholder="mot de passe (8 caractères min.)" autocomplete="new-password" required>
    <input type="password" name="confirmation" placeholder="confirme le mot de passe" autocomplete="new-password" required>
    <?php choixGroupe($groupes, $_POST['groupe'] ?? ''); ?>
    <button type="submit">créer mon compte</button>
  </form>
</details>

</body>
</html>
