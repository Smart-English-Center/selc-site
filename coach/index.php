<?php
// Page coach : rapport de séance (lien personnel privé ?t=...).
require __DIR__ . '/lib.php';

$t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$coach = coach_by_token($t);
if (!$coach) { http_response_code(403); page_head('Accès'); echo '<div class="card"><h1>Lien invalide</h1><p>Utilise le lien personnel envoyé par Coach Olivier.</p></div>'; page_foot(); exit; }

$pdo = db();
$gs = $pdo->prepare('SELECT * FROM groups WHERE coach_id=? AND active=1 ORDER BY name'); $gs->execute([$coach['id']]);
$groups = []; foreach ($gs->fetchAll() as $g) $groups[$g['id']] = $g;
$today = date('Y-m-d'); $from = date('Y-m-d', strtotime('-7 days'));
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $gid = (int)($_POST['g'] ?? 0); $date = (string)($_POST['d'] ?? '');
  if (!isset($groups[$gid]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $today || $date < $from) {
    $err = 'Groupe ou date non valable (seulement les 7 derniers jours).';
  } else {
    $cancel = !empty($_POST['cancelled']) ? 1 : 0;
    $st = substr((string)($_POST['start'] ?? ''), 0, 5); $en = substr((string)($_POST['end'] ?? ''), 0, 5);
    if (!$cancel && (minutes($st) === null || minutes($en) === null)) { $err = 'Indique l\'heure de début et de fin.'; }
    else {
      $pdo->beginTransaction();
      $pdo->prepare('INSERT INTO sessions(group_id,coach_id,date,start_time,end_time,lesson,comment,cancelled,created_at) VALUES(?,?,?,?,?,?,?,?,?)
        ON CONFLICT(group_id,date) DO UPDATE SET coach_id=excluded.coach_id,start_time=excluded.start_time,end_time=excluded.end_time,lesson=excluded.lesson,comment=excluded.comment,cancelled=excluded.cancelled')
        ->execute([$gid, $coach['id'], $date, $cancel ? null : $st, $cancel ? null : $en, mb_substr(trim((string)($_POST['lesson'] ?? '')), 0, 200), mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 1000), $cancel, date('c')]);
      $q = $pdo->prepare('SELECT id FROM sessions WHERE group_id=? AND date=?'); $q->execute([$gid, $date]); $sid = (int)$q->fetchColumn();
      $pdo->prepare('DELETE FROM attendance WHERE session_id=?')->execute([$sid]);
      if (!$cancel) {
        $present = array_map('intval', (array)($_POST['p'] ?? []));
        $ss = $pdo->prepare('SELECT id FROM students WHERE group_id=? AND active=1 AND suspended=0'); $ss->execute([$gid]);
        $ins = $pdo->prepare('INSERT INTO attendance(session_id,student_id,present) VALUES(?,?,?)');
        foreach ($ss->fetchAll(PDO::FETCH_COLUMN) as $stid) $ins->execute([$sid, $stid, in_array((int)$stid, $present, true) ? 1 : 0]);
      }
      $pdo->commit();
      // Alerte : étudiant absent 2 séances de suite (ou plus).
      if (!$cancel) {
        $ss = $pdo->prepare('SELECT s.id, s.name FROM attendance a JOIN students s ON s.id=a.student_id WHERE a.session_id=? AND a.present=0'); $ss->execute([$sid]);
        foreach ($ss->fetchAll() as $abs) {
          $stt = student_stats((int)$abs['id']);
          if ($stt['absent_streak'] >= 2) send_alert('absence:' . $abs['id'] . ':' . $date, 'Absences : ' . $abs['name'] . ' (' . $stt['absent_streak'] . ' séances de suite)',
            "L'étudiant " . $abs['name'] . ' (' . $groups[$gid]['name'] . ") est absent depuis " . $stt['absent_streak'] . " séances de suite.\nDernière séance : " . fr_date($date) . "\nCoach : " . $coach['name'] . "\nTaux de présence : " . $stt['rate'] . " %\n");
        }
      }
      $msg = 'Rapport enregistré pour ' . $groups[$gid]['name'] . ' · ' . fr_date($date) . '. Merci !';
    }
  }
}

$view = ($_GET['v'] ?? '') === 'devoirs' ? 'devoirs' : 'rapports';
page_head($view === 'devoirs' ? 'Devoirs de mes groupes' : 'Rapport de séance');
echo '<h1>Bonjour ' . h($coach['name']) . '</h1>';
echo '<p class="tabs"><a class="' . ($view === 'rapports' ? 'on' : '') . '" href="?t=' . h($t) . '">📝 Rapports de séance</a> <a class="' . ($view === 'devoirs' ? 'on' : '') . '" href="?t=' . h($t) . '&amp;v=devoirs">📚 Devoirs de mes groupes</a></p>';
if ($view === 'devoirs') {
  @set_time_limit(60);
  $dd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['d'] ?? '')) ? $_GET['d'] : '';
  echo staff_devoirs($pdo, $groups, $dd, fn($p) => '?t=' . $t . '&v=devoirs&d=' . ($p['d'] ?? ''));
  page_foot(); exit;
}
if ($msg) echo '<div class="flash">' . h($msg) . '</div>';
if ($err) echo '<div class="err">' . h($err) . '</div>';

$g = (int)($_GET['g'] ?? 0); $d = (string)($_GET['d'] ?? '');
if ($g && isset($groups[$g]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= $today && $d >= $from && $_SERVER['REQUEST_METHOD'] !== 'POST') {
  $grp = $groups[$g];
  $s = $pdo->prepare('SELECT * FROM sessions WHERE group_id=? AND date=?'); $s->execute([$g, $d]); $sess = $s->fetch() ?: null;
  $pres = [];
  if ($sess) { $a = $pdo->prepare('SELECT student_id, present FROM attendance WHERE session_id=?'); $a->execute([$sess['id']]); foreach ($a->fetchAll() as $r) $pres[$r['student_id']] = (int)$r['present']; }
  $ss = $pdo->prepare('SELECT * FROM students WHERE group_id=? AND active=1 AND suspended=0 ORDER BY name'); $ss->execute([$g]); $students = $ss->fetchAll();
  echo '<div class="card"><h2>' . h(group_label($grp)) . ' · ' . h(fr_date($d)) . '</h2><form method="post">';
  echo '<input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="g" value="' . $g . '"><input type="hidden" name="d" value="' . h($d) . '">';
  echo '<div class="row"><div><label for="start">Début réel</label><input type="time" id="start" name="start" value="' . h($sess['start_time'] ?? $grp['start_time']) . '"></div>';
  echo '<div><label for="end">Fin réelle</label><input type="time" id="end" name="end" value="' . h($sess['end_time'] ?? $grp['end_time']) . '"></div></div>';
  echo '<label>Présents <span class="muted">(décoche les absents)</span></label><div class="presents">';
  if (!$students) echo '<p class="muted">Aucun étudiant dans ce groupe.</p>';
  foreach ($students as $st) {
    $checked = $sess ? (($pres[$st['id']] ?? 0) ? ' checked' : '') : ' checked';
    echo '<label><input type="checkbox" name="p[]" value="' . (int)$st['id'] . '"' . $checked . '> ' . h($st['name']) . '</label>';
  }
  echo '</div><label for="lesson">Leçon / thème travaillé</label><input type="text" id="lesson" name="lesson" maxlength="200" value="' . h($sess['lesson'] ?? '') . '" placeholder="Ex. Leçon 5 · Present continuous">';
  echo '<label for="comment">Commentaire <span class="muted">(un étudiant en difficulté, un souci technique…)</span></label><textarea id="comment" name="comment" maxlength="1000">' . h($sess['comment'] ?? '') . '</textarea>';
  echo '<label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" name="cancelled" value="1"' . (!empty($sess['cancelled']) ? ' checked' : '') . '> Le cours n\'a pas eu lieu (annulé ou reporté)</label>';
  echo '<p><button class="btn rouge" type="submit">Enregistrer le rapport</button> <a class="btn clair" href="?t=' . h($t) . '">Retour</a></p></form></div>';
  page_foot(); exit;
}

// Liste des séances des 7 derniers jours
echo '<div class="card"><h2>Séances à rapporter</h2><p class="muted">Remplis le rapport juste après le cours, au plus tard 2 h après la fin.</p>';
$items = [];
foreach ($groups as $grp) foreach (planned_dates($grp, $from, $today) as $dt) $items[] = [$dt, $grp];
usort($items, fn($a, $b) => strcmp($b[0], $a[0]));
if (!$items) echo '<p class="muted">Aucune séance prévue ces 7 derniers jours.</p>';
else {
  echo '<div class="scroll"><table><tr><th>Date</th><th>Groupe</th><th>Statut</th><th></th></tr>';
  $chk = $pdo->prepare('SELECT cancelled FROM sessions WHERE group_id=? AND date=?');
  foreach ($items as [$dt, $grp]) {
    $chk->execute([$grp['id'], $dt]); $c = $chk->fetchColumn();
    $status = $c === false ? '<span class="pill r">À remplir</span>' : ($c ? '<span class="pill g">Annulé</span>' : '<span class="pill v">Rapporté</span>');
    if ($c === false && $dt === $today && minutes(date('H:i')) < minutes($grp['end_time'])) $status = '<span class="pill g">Aujourd\'hui</span>';
    echo '<tr><td>' . h(fr_date($dt)) . '</td><td>' . h(group_label($grp)) . ' <span class="muted">' . h($grp['start_time']) . '–' . h($grp['end_time']) . '</span></td><td>' . $status . '</td><td><a class="btn petit" href="?t=' . h($t) . '&g=' . (int)$grp['id'] . '&d=' . h($dt) . '">' . ($c === false ? 'Remplir' : 'Modifier') . '</a></td></tr>';
  }
  echo '</table></div>';
}
echo '</div>';

// Séance hors planning (rattrapage)
if ($groups) {
  echo '<div class="card"><h2>Séance hors planning</h2><p class="muted">Un cours de rattrapage ou déplacé ? Choisis le groupe et la date.</p><form method="get"><input type="hidden" name="t" value="' . h($t) . '"><div class="row"><div><label for="g">Groupe</label><select id="g" name="g">';
  foreach ($groups as $grp) echo '<option value="' . (int)$grp['id'] . '">' . h($grp['name']) . '</option>';
  echo '</select></div><div><label for="d">Date</label><input type="date" id="d" name="d" min="' . h($from) . '" max="' . h($today) . '" value="' . h($today) . '"></div></div><p><button class="btn" type="submit">Continuer</button></p></form></div>';
}
page_foot();
