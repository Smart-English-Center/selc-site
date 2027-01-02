<?php
// Contrat de prestation du coach SELC, prérempli avec la fiche du coach, signé en ligne (avec la Charte du coach en annexe 1).
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
$pdo = db();
$t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$c = coach_by_token($t);
if (!$c) { page_head('Contrat'); echo '<div class="card"><h2>Lien non valable</h2><p>Demande ton lien à Coach Olivier.</p></div>'; page_foot(); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$c['signed_at']) {
  $f = fn($k, $n = 150) => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? ''))), 0, $n);
  $birth = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['birth'] ?? '')) ? $_POST['birth'] : '';
  $addr = $f('address'); $phone = $f('phone', 30); $email = strtolower($f('email', 120)); $sname = $f('signed_name', 120);
  if (!$birth || mb_strlen($addr) < 3 || mb_strlen($sname) < 3 || empty($_POST['ok_charte']) || empty($_POST['ok_contrat'])) $err = 'Remplis ta date de naissance, ton adresse, ton nom complet, et coche les deux cases « Lu et approuvé ».';
  elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Vérifie ton e-mail.';
  else {
    $idFile = $c['id_file'];
    if (!empty($_FILES['id_doc']['tmp_name']) && is_uploaded_file($_FILES['id_doc']['tmp_name'])) {
      $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['id_doc']['tmp_name']);
      $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime] ?? '';
      if (!$ext || $_FILES['id_doc']['size'] > 8 * 1024 * 1024) $err = 'La pièce d\'identité doit être une photo (JPG, PNG) ou un PDF de moins de 8 Mo.';
      else { $dir = data_dir() . '/coachs'; if (!is_dir($dir)) mkdir($dir, 0700, true);
        $idFile = 'piece-' . (int)$c['id'] . '-' . bin2hex(random_bytes(4)) . '.' . $ext; move_uploaded_file($_FILES['id_doc']['tmp_name'], $dir . '/' . $idFile); }
    }
    if (!$err) {
      $pdo->prepare('UPDATE coaches SET birth_date=?, address=?, whatsapp=COALESCE(?, whatsapp), email=COALESCE(NULLIF(?,\'\'), email), id_file=?, signed_name=?, signed_at=?, signed_ip=? WHERE id=?')
        ->execute([$birth, $addr, wa_num($phone) ?: null, $email, $idFile, $sname, date('c'), $_SERVER['REMOTE_ADDR'] ?? '', $c['id']]);
      $admin = setting('admin_token');
      $hdr = "From: Site SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
      @mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Contrat signé : ' . $c['name']) . '?=', "Le coach {$c['name']} a signé son contrat de prestation et la Charte du coach en ligne (« Lu et approuvé » : $sname).\n\nVoir le contrat : " . base_url() . "contrat.php?t=$t\n" . ($admin ? "Onglet Coachs : https://smartenglishlearningcenter.com/coach/admin.php?t=$admin&tab=coachs\n" : '') . ($idFile ? "Pièce d'identité jointe.\n" : "Pas de pièce d'identité jointe.\n"), $hdr);
      header('Location: contrat.php?t=' . urlencode($t) . '&ok=1'); exit;
    }
  }
}
$c = coach_by_token($t);
$rate = (int)($c['rate'] ?: 75000);
$start = $c['contract_start'] ?: '2027-01-15';
$rccm = setting('rccm') ?: '[__]';
$gs = $pdo->prepare('SELECT * FROM groups WHERE coach_id=? AND active=1 ORDER BY name'); $gs->execute([$c['id']]); $gs = $gs->fetchAll();
$d = fn($x) => $x ? date('d / m / Y', strtotime($x)) : '____ / ____ / ________';
$b = fn($x, $w = '______________________') => $x !== null && $x !== '' ? '<b>' . h($x) . '</b>' : $w;
$jours = ['1' => 'lundi', '2' => 'mardi', '3' => 'mercredi', '4' => 'jeudi', '5' => 'vendredi', '6' => 'samedi', '7' => 'dimanche'];
page_head('Contrat de prestation');
?>
<style>
.contrat{background:#fff;padding:28px 26px;border-radius:8px;line-height:1.55;font-size:15.5px}
.contrat h1{font-family:'Barlow Condensed',sans-serif;font-size:30px;color:var(--bleu,#1E3A8A);margin:0}
.contrat h2{font-size:18px;color:var(--bleu,#1E3A8A);margin:22px 0 6px}
.contrat table{border-collapse:collapse;width:100%;margin:8px 0}.contrat td,.contrat th{border:1px solid #CBD3EA;padding:6px 8px;text-align:left;font-size:14.5px}
.contrat .sig{border:2px solid #0A7A3D;border-radius:8px;padding:10px 12px;background:#F2FBF5}
.signer{background:#FFF4E5;border-left:5px solid #E08A00;border-radius:8px;padding:16px}
.signer label{display:block;font-weight:600;margin-top:10px}.signer input[type=text],.signer input[type=date],.signer input[type=email],.signer input[type=tel]{width:100%;max-width:420px}
.signer .ck{display:flex;gap:8px;align-items:flex-start;font-weight:500}.signer .ck input{width:auto;margin-top:4px}
@media print{header.site,.pied,.noprint{display:none!important}body{background:#fff}.contrat{padding:0}}
</style>
<?php if (isset($_GET['ok'])) echo '<div class="ok noprint">✅ Merci ' . h(explode(' ', $c['name'])[0]) . ' ! Ton contrat et la Charte du coach sont signés. Coach Olivier a reçu une copie. Télécharge ton exemplaire ci-dessous.</div>'; ?>
<?php if ($err) echo '<div class="err noprint">' . h($err) . '</div>'; ?>
<p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn petit clair" href="../documents/charte-du-coach-selc.pdf" target="_blank" rel="noopener">📄 Lire la Charte du coach (PDF)</a><?php if ($c['signed_at']) echo '<button class="btn petit" onclick="window.print()">⬇️ Télécharger mon contrat signé (PDF)</button>'; ?></p>

<div class="contrat">
<h1>Contrat de prestation du coach SELC</h1>
<p style="margin:2px 0 0">Smart English Learning Center · by Coach Olivier</p>

<h2>Entre les soussignés</h2>
<p><b>Smart English Learning Center (SELC)</b>, entreprise immatriculée au RCCM sous le n° <?= h($rccm) ?>, dont le siège est à Abidjan, Côte d’Ivoire, représentée par <b>Coach Olivier TEHUA</b>, ci-après « SELC »,</p>
<p>et</p>
<p><b>M. / Mme</b> <?= $b($c['name'], '______________________________') ?>, né(e) le <?= $c['birth_date'] ? '<b>' . $d($c['birth_date']) . '</b>' : '____ / ____ / ________' ?>, demeurant à <?= $b($c['address']) ?>, joignable au <?= $b($c['whatsapp'] ? '+' . $c['whatsapp'] : '') ?> et à l’adresse e-mail <?= $b($c['email']) ?>, ci-après « le Coach ».</p>
<p>Il est convenu ce qui suit.</p>

<h2>Article 1 — Objet</h2>
<p>SELC confie au Coach l’animation de cours d’anglais en ligne pour ses apprenants. Le Coach accepte cette mission dans les conditions du présent contrat.</p>

<h2>Article 2 — Nature de la relation</h2>
<p>Le Coach intervient comme prestataire indépendant. Ce contrat n’est pas un contrat de travail.</p>
<ul><li>Le Coach organise librement son travail, dans le respect des horaires des groupes qui lui sont confiés.</li><li>Il reste seul responsable de ses obligations fiscales et sociales.</li><li>Il fournit son propre matériel : ordinateur ou téléphone, connexion internet, micro.</li></ul>

<h2>Article 3 — Durée</h2>
<p>Le contrat prend effet le <b><?= $d($start) ?></b> pour une durée de <?= (int)($c['contract_months'] ?: 6) ?> mois, soit la durée d’une vague SELC.</p>
<ul><li>Il peut être renouvelé pour une nouvelle vague, par écrit, avec l’accord des deux parties.</li><li>Le premier mois vaut période d’essai. Pendant ce mois, chaque partie peut y mettre fin par écrit, sans préavis.</li></ul>

<h2>Article 4 — Missions du Coach</h2>
<p>Le Coach anime les groupes et les formations individuelles que SELC lui confie.</p>
<ul><li>Un groupe compte 4 à 10 apprenants et suit 3 séances par semaine sur Google Meet.</li><li>Le Coach suit le programme et les supports SELC du niveau concerné.</li><li>Il remplit un rapport dans l’outil de suivi SELC après chaque séance.</li><li>Il suit la présence et les devoirs de ses apprenants.</li><li>Il respecte la <b>Charte du coach SELC</b>, annexée au présent contrat. Elle en fait partie intégrante.</li></ul>
<p>La liste des groupes confiés, avec leurs horaires, figure en annexe et peut évoluer d’une vague à l’autre.</p>

<h2>Article 5 — Rémunération</h2>
<p>Le Coach est payé chaque mois, par groupe et par formation individuelle, selon le nombre d’apprenants actifs.</p>
<p><b>Tarifs mensuels</b></p>
<ul><li><b>Coach ayant exercé chez SELC avant 2027</b> : 75 000 FCFA par groupe et par mois.</li><li><b>Coach recruté à partir de 2027</b> : 60 000 FCFA par groupe et par mois.</li><li><b>Formation individuelle</b> : 40 000 FCFA par apprenant et par mois.</li></ul>
<p>Le tarif qui s’applique au Coach est indiqué en annexe.</p>
<p><b>Apprenants actifs</b></p>
<p>Un apprenant actif est inscrit et à jour de son paiement du mois. Le nombre d’apprenants actifs de chaque groupe est compté le 1er de chaque mois. Il fixe la rémunération du groupe pour tout le mois.</p>
<table><tr><th>Apprenants actifs dans le groupe</th><th>Part du tarif</th><th>Coach ancien</th><th>Coach recruté en 2027</th></tr>
<tr><td>4 à 10</td><td>100 %</td><td>75 000 FCFA</td><td>60 000 FCFA</td></tr>
<tr><td>3</td><td>50 %</td><td>37 500 FCFA</td><td>30 000 FCFA</td></tr>
<tr><td>Moins de 3</td><td>Groupe fermé</td><td>—</td><td>—</td></tr></table>
<p><b>Groupe fermé ou regroupé</b></p>
<ul><li>Un groupe de moins de 3 apprenants actifs est fermé. SELC place ses apprenants dans un autre groupe du même niveau, à un horaire compatible.</li><li>SELC peut aussi regrouper deux groupes du même niveau pour former un groupe complet.</li><li>Le Coach qui perd un groupe est prioritaire pour le prochain groupe ouvert.</li><li>SELC prévient le Coach par écrit au moins 7 jours avant d’appliquer un palier, une fermeture ou un regroupement.</li><li>Un groupe qui revient à 4 apprenants actifs ou plus repasse à 100 % le mois suivant.</li></ul>
<p><b>Paiement</b></p>
<p>La rémunération d’un mois est versée le 10 du mois suivant, par Mobile Money ou tout autre moyen convenu entre les parties. Elle est calculée à partir des rapports de séance enregistrés dans l’outil de suivi SELC.</p>

<h2>Article 6 — Séances non assurées et pénalités</h2>
<p>Toute séance sautée est obligatoirement rattrapée.</p>
<ul><li>Le Coach prévient SELC au moins 48 heures avant une absence prévue. En cas d’urgence, il prévient dès que possible, et toujours avant l’heure du cours.</li><li>SELC fixe la date du rattrapage ou organise un remplacement.</li><li>Si une séance a sauté à cause d’un empêchement du Coach et qu’elle n’est pas rattrapée, une pénalité de <b>5 000 FCFA par séance</b> est déduite de sa rémunération du mois.</li><li>Des absences ou des retards répétés sont traités selon l’article 9 de la Charte du coach.</li></ul>

<h2>Article 7 — Confidentialité, supports et non-sollicitation</h2>
<p>Le Coach protège les apprenants, les supports et la clientèle de SELC, pendant le contrat et après.</p>
<ul><li><b>Confidentialité</b> : les données des apprenants (numéros, notes, audios, devoirs) restent confidentielles. Le Coach les utilise seulement pour ses cours SELC.</li><li><b>Supports</b> : les supports, programmes, tests et outils SELC restent la propriété de SELC. Le Coach ne les copie pas, ne les diffuse pas et ne les utilise pas en dehors de SELC.</li><li><b>Non-sollicitation</b> : pendant le contrat et 12 mois après sa fin, le Coach ne propose pas de cours à un apprenant SELC en dehors de SELC, directement ou par une autre personne.</li></ul>
<p>Un manquement à cet article est une faute grave au sens de l’article 8.</p>

<h2>Article 8 — Résiliation</h2>
<p>Chaque partie peut mettre fin au contrat par écrit, avec un préavis de 30 jours.</p>
<ul><li>Pendant le préavis, le Coach continue d’assurer ses séances. SELC continue de le payer selon l’article 5.</li><li><b>Faute grave</b> : SELC peut mettre fin au contrat sans préavis. Par exemple : la fuite de données d’apprenants, un manque de respect envers un apprenant, le détournement d’apprenants SELC, ou des absences répétées sans prévenir.</li><li>Le non-respect répété de la Charte du coach, après l’avertissement écrit prévu par la Charte, permet aussi de mettre fin au contrat.</li><li>À la fin du contrat, SELC paie les séances assurées et non encore payées. Le Coach rend ses accès (lien de suivi, groupes WhatsApp, supports).</li></ul>

<h2>Article 9 — Litiges</h2>
<p>Le présent contrat est soumis au droit ivoirien.</p>
<p>En cas de désaccord, les parties cherchent d’abord une solution amiable, dans un délai de 15 jours. À défaut, le litige est porté devant les tribunaux compétents d’Abidjan.</p>

<h2>Annexes</h2>
<ul><li><b>Annexe 1</b> : Charte du coach SELC, signée par le Coach.</li><li><b>Annexe 2</b> : tarif applicable au Coach (ancien coach ou coach recruté en 2027), et liste des groupes confiés avec leurs horaires.</li></ul>

<h2>Signatures</h2>
<p>Fait à Abidjan, le <?= $c['signed_at'] ? '<b>' . $d($c['signed_at']) . '</b>' : '____ / ____ / ________' ?>, en deux exemplaires originaux, un pour chaque partie.</p>
<p>Le présent contrat peut être signé électroniquement ou par échange de copies signées et numérisées. Chaque exemplaire ainsi signé a la même valeur qu’un original. Le Coach joint une copie de sa pièce d’identité à l’exemplaire qu’il signe.</p>
<table><tr><th>Le Coach</th><th>Pour SELC</th></tr>
<tr><td>Nom et prénom : <?= $b($c['name'], '') ?></td><td>Coach Olivier TEHUA</td></tr>
<tr><td>Signature, précédée de « Lu et approuvé » :<?php if ($c['signed_at']) echo '<div class="sig">Lu et approuvé<br><b>' . h($c['signed_name']) . '</b><br><small>Signé électroniquement le ' . h(date('d/m/Y à H:i', strtotime($c['signed_at']))) . ' (GMT)</small></div>'; else echo '<br><br><br>'; ?></td><td>Signature et cachet :<br><br><br></td></tr></table>

<h2>Annexe 1 — Charte du coach SELC</h2>
<p>La Charte du coach SELC (9 articles) est jointe au présent contrat : <a class="noprint" href="../documents/charte-du-coach-selc.pdf" target="_blank" rel="noopener">lire la Charte</a><span> (smartenglishlearningcenter.com/documents/charte-du-coach-selc.pdf)</span>.</p>
<p>Je soussigné(e), <?= $b($c['name'], '______________________________') ?>, coach SELC, déclare avoir lu la présente charte. Je m’engage à la respecter pendant toute ma collaboration avec Smart English Learning Center.</p>
<p>Fait à <?= $c['signed_at'] ? '<b>' . h($c['address'] ?: 'Abidjan') . '</b>' : '______________________' ?>, le <?= $c['signed_at'] ? '<b>' . $d($c['signed_at']) . '</b>' : '____ / ____ / ________' ?><?= $c['signed_at'] ? ' — Lu et approuvé, <b>' . h($c['signed_name']) . '</b> (signature électronique)' : '' ?></p>

<h2>Annexe 2 — Tarif et groupes confiés</h2>
<p><b>Tarif applicable :</b> <?= $rate === 60000 ? 'Coach recruté à partir de 2027 — 60 000 FCFA par groupe et par mois' : 'Coach ayant exercé chez SELC avant 2027 — 75 000 FCFA par groupe et par mois' ?>. Formation individuelle : 40 000 FCFA par apprenant et par mois.</p>
<?php if ($gs) { echo '<table><tr><th>Groupe</th><th>Jours</th><th>Horaire</th><th>Début</th></tr>';
  foreach ($gs as $g) { $j = implode(' · ', array_map(fn($x) => $jours[trim($x)] ?? $x, array_filter(explode(',', (string)$g['days']))));
    echo '<tr><td>' . h($g['name']) . (!empty($g['individual']) ? ' — formation individuelle (40 000 FCFA / mois)' : '') . '</td><td>' . h($j) . '</td><td>' . h(trim((string)$g['start_time'] . ($g['end_time'] ? ' – ' . $g['end_time'] : ''))) . '</td><td>' . h($g['starts_on'] ? date('d/m/Y', strtotime($g['starts_on'])) : '') . '</td></tr>'; }
  echo '</table>'; } else echo '<p>Groupes confiés : communiqués par Coach Olivier avant le début de la vague.</p>'; ?>
</div>

<?php if (!$c['signed_at']) { ?>
<form class="signer noprint" method="post" enctype="multipart/form-data" style="margin-top:18px">
<input type="hidden" name="t" value="<?= h($t) ?>">
<h2 style="margin-top:0">✍️ Compléter et signer</h2>
<p class="muted">Vérifie tes informations, complète ce qui manque, puis signe. Tu pourras ensuite télécharger ton exemplaire en PDF.</p>
<label>Date de naissance *</label><input type="date" name="birth" value="<?= h((string)$c['birth_date']) ?>" required>
<label>Adresse (ville, quartier) *</label><input type="text" name="address" value="<?= h((string)$c['address']) ?>" placeholder="Ex. Abidjan, Cocody Angré" required>
<label>WhatsApp</label><input type="tel" name="phone" value="<?= h($c['whatsapp'] ? '+' . $c['whatsapp'] : '') ?>">
<label>E-mail</label><input type="email" name="email" value="<?= h((string)$c['email']) ?>">
<label>Copie de ta pièce d'identité (photo ou PDF)</label><input type="file" name="id_doc" accept="image/*,application/pdf">
<label class="ck"><input type="checkbox" name="ok_charte" value="1"> J'ai lu la <a href="../documents/charte-du-coach-selc.pdf" target="_blank" rel="noopener">Charte du coach SELC</a> et je m'engage à la respecter. Lu et approuvé.</label>
<label class="ck"><input type="checkbox" name="ok_contrat" value="1"> J'ai lu le contrat de prestation ci-dessus et je l'accepte. Lu et approuvé.</label>
<label>Ton nom complet (vaut signature) *</label><input type="text" name="signed_name" value="" placeholder="<?= h($c['name']) ?>" required>
<p style="margin-top:14px"><button class="btn rouge" type="submit">Je signe mon contrat</button></p>
</form>
<?php } ?>
<?php page_foot();
