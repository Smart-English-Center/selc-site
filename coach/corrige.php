<?php
// Corrigé d'un test de fin de niveau pour le coach : mêmes questions, options dans le même ordre que sur le téléphone de l'étudiant.
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
$c = (string)($_GET['c'] ?? '');
$inv = null;
if (preg_match('/^[a-f0-9]{32}$/', $c)) { $q = db()->prepare('SELECT * FROM test_invites WHERE coach_token=?'); $q->execute([$c]); $inv = $q->fetch(); }
$def = $inv ? test_def($inv['level']) : null;
page_head('Corrigé du test');
if (!$inv || !$def) { echo '<div class="card"><h2>Lien non valable</h2><p>Demande le bon lien à Coach Olivier.</p></div>'; page_foot(); exit; }
$t = $inv['token'];
$etat = ['envoyé' => 'pas encore commencé', 'commencé' => 'en cours', 'rendu' => 'envoyé', 'corrigé' => 'envoyé', 'publié' => 'envoyé et corrigé'][$inv['status']] ?? $inv['status'];
?>
<style>
.cq{padding:10px 0;border-bottom:1px solid #E1E6F5}.cq:last-child{border-bottom:0}
.cq b.n{color:var(--rouge,#C8102E);margin-right:6px}
.cq ol{margin:6px 0 0;padding-left:22px}.cq li{margin:2px 0}
.cq li.bon{color:#0A7A3D;font-weight:700}.cq li.bon::after{content:"  ✅ bonne réponse"}
.sommaire a{margin-right:10px}
@media print{.noprint{display:none}}
</style>
<div class="card">
  <h2 style="margin-top:0">Corrigé · <?= h($def['title']) ?></h2>
  <p style="margin:0">Étudiant : <b><?= h($inv['name']) ?></b> · <?= h($def['subtitle']) ?> · Test <?= h($etat) ?></p>
  <p class="muted">Les options de chaque question sont dans <b>le même ordre que sur le téléphone de l'étudiant</b>. Réservé au coach : ne partage pas ce lien avec l'étudiant.</p>
  <p class="sommaire noprint"><a href="#g">Grammar</a><a href="#v">Vocabulary</a><a href="#w">Writing</a><a href="#s">Speaking</a><button class="btn petit clair" onclick="window.print()">🖨️ Imprimer / PDF</button></p>
</div>
<?php
foreach (['grammar' => ['g', 'Part 1 · Grammar'], 'vocabulary' => ['v', 'Part 2 · Vocabulary']] as $part => [$anc, $lab]) {
  echo '<div class="card" id="' . $anc . '"><h2>' . $lab . ' (' . count($def[$part]) . ' questions)</h2>';
  foreach ($def[$part] as $i => $qq) {
    echo '<div class="cq"><b class="n">' . ($i + 1) . '.</b>' . h($qq[0]) . '<ol type="a">';
    foreach (seeded_shuffle($qq[1], $t . $part . $i) as $o) echo '<li' . ($o === $qq[1][0] ? ' class="bon"' : '') . '>' . h($o) . '</li>';
    echo '</ol></div>';
  }
  echo '</div>';
}
$W = $def['writing'];
echo '<div class="card" id="w"><h2>Part 3 · Writing /25</h2><p><b>' . h($W['title']) . '</b></p><p>' . nl2br(h($W['intro'])) . '</p><ul>';
foreach ($W['points'] as $pt) echo '<li>' . h($pt) . '</li>';
echo '</ul><p>' . nl2br(h($W['outro'])) . '</p><p class="muted">Longueur demandée : ' . (int)$W['words'][0] . ' à ' . (int)$W['words'][1] . ' mots.</p><p><b>Grille</b></p><ul>';
foreach ($W['criteria'] as $cr) echo '<li>' . h($cr[0]) . ' : /' . (int)$cr[1] . '</li>';
echo '</ul></div>';
$S = $def['speaking'];
echo '<div class="card" id="s"><h2>Part 4 · Speaking /25</h2><p>' . nl2br(h($S['intro'])) . '</p><ol>';
foreach ($S['questions'] as $qq) echo '<li><b>' . h($qq[0]) . '</b><br><span class="muted">' . h($qq[1]) . '</span></li>';
echo '</ol><p><b>Grille</b></p><ul>';
foreach ($S['criteria'] as $cr) echo '<li>' . h($cr[0]) . ' : /' . (int)$cr[1] . '</li>';
echo '</ul><p class="muted">Chaque réponse s\'enregistre sur la page (10 secondes à 2 minutes). Réussite du test : ' . (int)$def['pass'] . '/100.</p></div>';
page_foot();
