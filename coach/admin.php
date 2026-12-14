<?php
// Page d'administration de Coach Olivier (lien privé ?t=...).
require __DIR__ . '/lib.php';
$t = require_admin();
$pdo = db();
if (isset($_GET['audio'])) {
  $q = $pdo->prepare('SELECT audio_file FROM inscriptions WHERE id=?'); $q->execute([(int)$_GET['audio']]);
  $file = $q->fetchColumn(); $path = $file ? data_dir() . '/enregistrements/' . basename($file) : '';
  if (!$path || !is_file($path)) { http_response_code(404); exit; }
  $types = ['m4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'webm' => 'audio/webm'];
  $size = filesize($path); $start = 0; $end = $size - 1;
  header('Content-Type: ' . ($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
  header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=3600'); header('X-Robots-Tag: noindex');
  if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'] ?? '', $m)) {
    if ($m[1] !== '') { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); } elseif ($m[2] !== '') { $start = max(0, $size - (int)$m[2]); }
    if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206); header("Content-Range: bytes $start-$end/$size");
  }
  header('Content-Length: ' . ($end - $start + 1));
  $fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
  while ($left > 0 && !feof($fh)) { $chunk = fread($fh, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
  exit;
}
$tab = (string)($_GET['tab'] ?? 'bord');
$msg = '';
$u = fn(array $q = []) => '?' . http_build_query(array_merge(['t' => $t], $q));

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $a = (string)($_POST['a'] ?? '');
  $s = fn($k, $n = 120) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n);
  if ($a === 'coach_add' && $s('name') !== '') {
    $pdo->prepare('INSERT INTO coaches(name,email,token) VALUES(?,?,?)')->execute([$s('name'), $s('email'), new_token()]);
    $msg = 'Coach ajouté.'; $tab = 'coachs';
  } elseif ($a === 'coach_token') {
    $pdo->prepare('UPDATE coaches SET token=? WHERE id=?')->execute([new_token(), (int)$_POST['id']]);
    $msg = 'Nouveau lien créé : l\'ancien ne marche plus.'; $tab = 'coachs';
  } elseif ($a === 'coach_toggle') {
    $pdo->prepare('UPDATE coaches SET active=1-active WHERE id=?')->execute([(int)$_POST['id']]); $tab = 'coachs';
  } elseif ($a === 'group_save' && $s('name') !== '') {
    $days = implode(',', array_filter(array_map('intval', (array)($_POST['days'] ?? [])), fn($x) => $x >= 1 && $x <= 7));
    $vals = [$s('name'), (int)$_POST['coach_id'] ?: null, $days, $s('start_time', 5) ?: '20:30', $s('end_time', 5) ?: '22:00', $s('starts_on', 10) ?: null, empty($_POST['active']) ? 0 : 1];
    if ((int)($_POST['id'] ?? 0)) { $vals[] = (int)$_POST['id']; $pdo->prepare('UPDATE groups SET name=?,coach_id=?,days=?,start_time=?,end_time=?,starts_on=?,active=? WHERE id=?')->execute($vals); }
    else $pdo->prepare('INSERT INTO groups(name,coach_id,days,start_time,end_time,starts_on,active) VALUES(?,?,?,?,?,?,?)')->execute($vals);
    $msg = 'Groupe enregistré.'; $tab = 'groupes';
  } elseif ($a === 'insc_valider') {
    $ins = $pdo->prepare('SELECT * FROM inscriptions WHERE id=?'); $ins->execute([(int)$_POST['id']]); $ins = $ins->fetch();
    $lvl = in_array($_POST['final_level'] ?? '', ['A0', 'A1', 'A2', 'B1', 'B2', 'C1'], true) ? $_POST['final_level'] : '';
    if ($ins && $lvl) {
      $gid = (int)($_POST['group_id'] ?? 0) ?: null;
      if ($ins['student_id']) {
        $pdo->prepare('UPDATE students SET name=?, whatsapp=?, email=?, level=?, group_id=?, active=1 WHERE id=?')->execute([$ins['name'], '+' . $ins['whatsapp'], $ins['email'], $lvl, $gid, $ins['student_id']]);
        $sid = (int)$ins['student_id'];
      } else {
        $pdo->prepare('INSERT INTO students(name, whatsapp, email, level, group_id, inscription_id) VALUES(?,?,?,?,?,?)')->execute([$ins['name'], '+' . $ins['whatsapp'], $ins['email'], $lvl, $gid, $ins['id']]);
        $sid = (int)$pdo->lastInsertId();
      }
      $pdo->prepare("UPDATE inscriptions SET status='validé', final_level=?, student_id=?, note=?, updated_at=? WHERE id=?")->execute([$lvl, $sid, $s('note', 500), date('c'), $ins['id']]);
      $msg = $ins['name'] . ' validé(e) en ' . $lvl . ($gid ? ' et placé(e) dans ' . ($pdo->query('SELECT name FROM groups WHERE id=' . $gid)->fetchColumn() ?: 'le groupe') : ' (sans groupe pour l\'instant)') . '.';
    } else $msg = 'Choisis le niveau final.';
    $tab = 'inscriptions';
  } elseif ($a === 'devoirs_secret' && preg_match('/^[a-f0-9]{48}$/', (string)($_POST['secret'] ?? ''))) {
    set_setting('devoirs_secret', (string)$_POST['secret']); $msg = 'Clé de liaison des devoirs enregistrée.'; $tab = 'inscriptions';
  } elseif ($a === 'insc_devoirs') {
    $ins = $pdo->prepare('SELECT * FROM inscriptions WHERE id=?'); $ins->execute([(int)$_POST['id']]); $ins = $ins->fetch();
    $start = (string)($_POST['start'] ?? '');
    if ($ins && $ins['final_level'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) && $ins['email']) {
      $lvl = $ins['final_level'] === 'A0' ? 'A1' : $ins['final_level'];
      $r = devoirs_call(['a' => 'enroll', 'name' => $ins['name'], 'email' => $ins['email'], 'whatsapp' => $ins['whatsapp'], 'country' => $ins['country'], 'level' => $lvl, 'start' => $start]);
      if (!empty($r['ok'])) { $pdo->prepare('UPDATE inscriptions SET devoirs_token=?, devoirs_start=?, devoirs_error=NULL, updated_at=? WHERE id=?')->execute([$r['token'], $start, date('c'), $ins['id']]); $msg = $ins['name'] . ' est inscrit(e) aux devoirs WhatsApp (' . $lvl . ', début le ' . date('d/m/Y', strtotime($start)) . ').'; }
      else { $pdo->prepare('UPDATE inscriptions SET devoirs_error=? WHERE id=?')->execute([mb_substr((string)($r['err'] ?? 'erreur'), 0, 300), $ins['id']]); $msg = 'Inscription aux devoirs impossible : ' . ($r['err'] ?? 'erreur'); }
    } else $msg = 'Valide d\'abord le niveau final, puis choisis la date de début (il faut aussi un e-mail).';
    $tab = 'inscriptions';
  } elseif ($a === 'insc_archiver') {
    $pdo->prepare("UPDATE inscriptions SET status=CASE status WHEN 'archivé' THEN 'nouveau' ELSE 'archivé' END, updated_at=? WHERE id=?")->execute([date('c'), (int)$_POST['id']]);
    $tab = 'inscriptions';
  } elseif ($a === 'student_add' && $s('name') !== '') {
    $pdo->prepare('INSERT INTO students(name,whatsapp,group_id) VALUES(?,?,?)')->execute([$s('name'), $s('whatsapp', 30), (int)$_POST['group_id'] ?: null]);
    $msg = 'Étudiant ajouté.'; $tab = 'etudiants';
  } elseif ($a === 'student_save') {
    $pdo->prepare('UPDATE students SET name=?,whatsapp=?,group_id=?,active=? WHERE id=?')->execute([$s('name'), $s('whatsapp', 30), (int)$_POST['group_id'] ?: null, empty($_POST['active']) ? 0 : 1, (int)$_POST['id']]);
    $msg = 'Étudiant mis à jour.'; $tab = 'etudiants';
  }
}

$coaches = $pdo->query('SELECT * FROM coaches ORDER BY active DESC, name')->fetchAll();
$coachName = []; foreach ($coaches as $c) $coachName[$c['id']] = $c['name'];
$groups = $pdo->query('SELECT * FROM groups ORDER BY active DESC, name')->fetchAll();
$groupName = []; foreach ($groups as $g) $groupName[$g['id']] = $g['name'];

page_head('Administration');
echo '<h1>Tableau de bord des cours</h1>';
echo '<nav class="tabs">';
$nNew = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE status='nouveau'")->fetchColumn();
foreach (['bord' => 'Tableau de bord', 'inscriptions' => 'Inscriptions' . ($nNew ? " ($nNew)" : ''), 'rapports' => 'Rapports', 'groupes' => 'Groupes', 'etudiants' => 'Étudiants', 'coachs' => 'Coachs'] as $k => $l)
  echo '<a class="' . ($tab === $k ? 'on' : '') . '" href="' . h($u(['tab' => $k])) . '">' . $l . '</a>';
echo '</nav>';
if ($msg) echo '<div class="flash">' . h($msg) . '</div>';

$pill = function (?int $rate): string {
  if ($rate === null) return '<span class="pill g">—</span>';
  $c = $rate >= 80 ? 'v' : ($rate >= 50 ? 'o' : 'r');
  return '<span class="pill ' . $c . '">' . $rate . ' %</span>';
};

// ---------- Tableau de bord ----------
if ($tab === 'bord') {
  [$mon, $sun] = week_bounds($_GET['w'] ?? null);
  $today = date('Y-m-d'); $upTo = min($sun, $today);
  $prev = date('Y-m-d', strtotime($mon . ' -7 days')); $next = date('Y-m-d', strtotime($mon . ' +7 days'));
  echo '<p><a class="btn petit clair" href="' . h($u(['w' => $prev])) . '">← Semaine précédente</a> <b>Semaine du ' . h(date('d/m', strtotime($mon))) . ' au ' . h(date('d/m/Y', strtotime($sun))) . '</b> <a class="btn petit clair" href="' . h($u(['w' => $next])) . '">Semaine suivante →</a></p>';

  $sess = $pdo->prepare('SELECT * FROM sessions WHERE group_id=? AND date BETWEEN ? AND ?');
  $rowsHtml = ''; $tPlanned = 0; $tDone = 0; $tMissing = 0; $missingList = [];
  foreach ($groups as $g) {
    if (!$g['active']) continue;
    $planned = $upTo >= $mon ? planned_dates($g, $mon, $upTo) : [];
    $sess->execute([$g['id'], $mon, $sun]); $done = []; foreach ($sess->fetchAll() as $s) $done[$s['date']] = $s;
    $late = 0; $short = 0; $ok = 0; $cancel = 0;
    foreach ($done as $s) {
      if ($s['cancelled']) { $cancel++; continue; }
      $ok++;
      if (minutes($s['start_time']) > minutes($g['start_time']) + SELC_LATE_MIN) $late++;
      if (minutes($s['end_time']) - minutes($s['start_time']) < SELC_SHORT_MIN) $short++;
    }
    $miss = 0;
    foreach ($planned as $pd) {
      if (isset($done[$pd])) continue;
      $due = strtotime($pd . ' ' . $g['end_time']) + SELC_REPORT_DELAY_H * 3600;
      if (time() > $due) { $miss++; $missingList[] = [$pd, $g]; }
    }
    $tPlanned += count($planned); $tDone += $ok; $tMissing += $miss;
    $rowsHtml .= '<tr><td>' . h($g['name']) . '</td><td>' . h($coachName[$g['coach_id']] ?? '—') . '</td><td>' . count($planned) . '</td><td class="ok">' . $ok . '</td><td>' . ($cancel ?: '') . '</td><td class="' . ($miss ? 'ko' : '') . '">' . $miss . '</td><td class="' . ($late ? 'warn' : '') . '">' . $late . '</td><td class="' . ($short ? 'warn' : '') . '">' . $short . '</td></tr>';
  }
  // Étudiants
  $students = $pdo->query('SELECT s.*, g.starts_on FROM students s LEFT JOIN groups g ON g.id=s.group_id WHERE s.active=1 ORDER BY s.name')->fetchAll();
  $stHtml = ''; $risk = 0; $rates = [];
  foreach ($students as $st) {
    $x = student_stats((int)$st['id']);
    if ($x['rate'] !== null) $rates[] = $x['rate'];
    $atRisk = $x['absent_streak'] >= 2 || ($x['rate'] !== null && $x['rate'] < 50);
    if ($atRisk) $risk++;
    $stHtml .= '<tr><td>' . h($st['name']) . ($atRisk ? ' <span class="pill r">À risque</span>' : '') . '</td><td>' . h($groupName[$st['group_id']] ?? '—') . '</td><td>' . $x['present'] . ' / ' . $x['sessions'] . '</td><td>' . $pill($x['rate']) . '</td><td class="' . ($x['absent_streak'] >= 2 ? 'ko' : '') . '">' . $x['absent_streak'] . '</td></tr>';
  }
  $avg = $rates ? (int)round(array_sum($rates) / count($rates)) : null;
  echo '<div class="kpis"><div class="kpi"><b>' . $tDone . ' / ' . $tPlanned . '</b><span>Séances faites / prévues (semaine)</span></div>';
  echo '<div class="kpi" style="border-color:' . ($tMissing ? 'var(--rouge)' : 'var(--vert)') . '"><b>' . $tMissing . '</b><span>Rapports manquants</span></div>';
  echo '<div class="kpi"><b>' . ($avg === null ? '—' : $avg . ' %') . '</b><span>Présence moyenne</span></div>';
  echo '<div class="kpi" style="border-color:' . ($risk ? 'var(--rouge)' : 'var(--vert)') . '"><b>' . $risk . '</b><span>Étudiants à risque</span></div></div>';

  echo '<div class="card"><h2>Coachs et groupes · cette semaine</h2><div class="scroll"><table><tr><th>Groupe</th><th>Coach</th><th>Prévues</th><th>Faites</th><th>Annulées</th><th>Rapports manquants</th><th>Débuts en retard</th><th>Séances courtes</th></tr>' . ($rowsHtml ?: '<tr><td colspan="8" class="muted">Aucun groupe actif.</td></tr>') . '</table></div>';
  echo '<p class="muted">Retard : début plus de ' . SELC_LATE_MIN . ' min après l\'heure prévue. Courte : moins de ' . SELC_SHORT_MIN . ' min. Un rapport est « manquant » ' . SELC_REPORT_DELAY_H . ' h après la fin prévue.</p>';
  if ($missingList) { echo '<p><b>Rapports manquants :</b> '; echo implode(' · ', array_map(fn($m) => h($m[1]['name'] . ' (' . fr_date($m[0]) . ')'), $missingList)); echo '</p>'; }
  echo '</div>';
  echo '<div class="card"><h2>Présence des étudiants · depuis le début</h2><div class="scroll"><table><tr><th>Étudiant</th><th>Groupe</th><th>Présent</th><th>Taux</th><th>Absences de suite</th></tr>' . ($stHtml ?: '<tr><td colspan="6" class="muted">Aucun étudiant.</td></tr>') . '</table></div>';
  echo '<p class="muted">Vert : 80 % et plus · Orange : 50 à 79 % · Rouge : moins de 50 %. À risque : 2 absences de suite ou moins de 50 %.</p></div>';
}

// ---------- Inscriptions ----------
if ($tab === 'inscriptions') {
  $show = ($_GET['voir'] ?? '') === 'tout';
  $rows = $pdo->query("SELECT * FROM inscriptions " . ($show ? '' : "WHERE status='nouveau' ") . "ORDER BY CASE status WHEN 'nouveau' THEN 0 WHEN 'validé' THEN 1 ELSE 2 END, created_at DESC LIMIT 200")->fetchAll();
  echo '<p>' . ($show ? '<a class="btn petit clair" href="' . h($u(['tab' => 'inscriptions'])) . '">Voir seulement les nouvelles</a>' : '<a class="btn petit clair" href="' . h($u(['tab' => 'inscriptions', 'voir' => 'tout'])) . '">Voir aussi les validées et archivées</a>') . '</p>';
  if (!setting('devoirs_secret')) echo '<div class="card"><form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="devoirs_secret"><label>Clé de liaison des devoirs (installation)</label><input type="text" name="secret" autocomplete="off"><p><button class="btn petit" type="submit">Enregistrer</button></p></form></div>';
  if (!$rows) echo '<div class="card"><p class="muted">Aucune nouvelle inscription. Le lien à partager : <code>https://smartenglishlearningcenter.com/test-de-niveau/</code></p></div>';
  foreach ($rows as $r) {
    $pillc = $r['status'] === 'nouveau' ? 'r' : ($r['status'] === 'validé' ? 'v' : 'g');
    echo '<div class="card"><h2 style="margin-top:0">' . h($r['name']) . ' <span class="pill ' . $pillc . '">' . h(ucfirst($r['status'])) . '</span></h2>';
    echo '<p style="margin:0 0 8px">📱 <a href="https://wa.me/' . h($r['whatsapp']) . '" target="_blank" rel="noopener">+' . h($r['whatsapp']) . '</a> · ✉️ ' . h($r['email']) . ' · 📍 ' . h($r['city'] . ', ' . $r['country']) . '<br>Formule : <b>' . h($r['offer']) . '</b> · Inscrit le ' . h(date('d/m/Y H:i', strtotime($r['created_at']))) . '</p>';
    echo '<p style="margin:0 0 8px">Questionnaire : <b>' . ($r['score'] === null ? 'non fait' : (int)$r['score'] . ' / 30') . '</b> · Niveau suggéré : <b>' . h($r['suggested_level']) . '</b>' . ($r['final_level'] ? ' · Niveau final : <b class="ok">' . h($r['final_level']) . '</b>' : '') . '</p>';
    if ($r['audio_file']) echo '<p style="margin:0 0 8px">🎙️ Enregistrement oral' . ($r['audio_seconds'] ? ' (' . floor($r['audio_seconds'] / 60) . ' min ' . ($r['audio_seconds'] % 60) . ' s)' : '') . ' :</p><audio controls preload="none" style="width:100%" src="' . h($u(['audio' => $r['id']])) . '"></audio>';
    else echo '<p class="muted">Pas d\'enregistrement oral.</p>';
    echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_valider"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><div class="row">';
    echo '<div><label>Niveau final *</label><select name="final_level" required><option value="">—</option>';
    foreach (['A0', 'A1', 'A2', 'B1', 'B2', 'C1'] as $l) echo '<option' . ($r['final_level'] === $l ? ' selected' : '') . '>' . $l . '</option>';
    echo '</select></div><div><label>Groupe</label><select name="group_id"><option value="">— plus tard —</option>';
    $cur = $r['student_id'] ? (int)$pdo->query('SELECT group_id FROM students WHERE id=' . (int)$r['student_id'])->fetchColumn() : 0;
    foreach ($groups as $g) if ($g['active']) echo '<option value="' . (int)$g['id'] . '"' . ($cur === (int)$g['id'] ? ' selected' : '') . '>' . h($g['name']) . '</option>';
    echo '</select></div></div><label>Note (privée)</label><input type="text" name="note" maxlength="500" value="' . h($r['note']) . '" placeholder="Ex. bonne aisance, grammaire fragile">';
    echo '<p><button class="btn rouge" type="submit">' . ($r['status'] === 'validé' ? 'Mettre à jour' : 'Valider') . '</button></p></form>';
    if ($r['status'] === 'validé') {
      echo '<div style="background:var(--gris);padding:12px;margin:8px 0"><b>📲 Devoirs par WhatsApp</b>';
      if ($r['devoirs_token']) {
        $ex = 'https://smartenglishlearningcenter.com/exercices/?t=' . $r['devoirs_token'];
        $wa = 'https://wa.me/' . $r['whatsapp'] . '?text=' . rawurlencode('Bonjour ' . explode(' ', trim($r['name']))[0] . ' ! Bienvenue chez SELC 🎉 Voici ton lien personnel pour tes exercices (garde-le, ne le partage pas) : ' . $ex . ' — Smart English Learning Center · by Coach Olivier');
        echo '<p style="margin:6px 0" class="ok">✅ Inscrit(e) — début le ' . h(date('d/m/Y', strtotime($r['devoirs_start']))) . '. Les messages partiront automatiquement lun · mer · ven à 6h30.</p><p style="margin:6px 0">Lien exercices : <code>' . h($ex) . '</code><br><a href="' . h($wa) . '" target="_blank" rel="noopener">Envoyer le lien sur WhatsApp</a></p>';
      }
      if ($r['devoirs_error']) echo '<p class="ko" style="margin:6px 0">' . h($r['devoirs_error']) . '</p>';
      $def = $r['devoirs_start'] ?: date('Y-m-d', strtotime('next monday'));
      echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_devoirs"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><div class="row"><div><label>Premier jour de devoirs</label><input type="date" name="start" value="' . h($def) . '"></div></div><p><button class="btn" type="submit">' . ($r['devoirs_token'] ? 'Mettre à jour les devoirs' : 'Inscrire aux devoirs WhatsApp') . '</button></p></form></div>';
    }
    echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_archiver"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn petit clair" type="submit">' . ($r['status'] === 'archivé' ? 'Remettre en nouveau' : 'Archiver (doublon, pas sérieux…)') . '</button></form></div>';
  }
}

// ---------- Rapports ----------
if ($tab === 'rapports') {
  $rs = $pdo->query('SELECT s.*, (SELECT COUNT(*) FROM attendance a WHERE a.session_id=s.id AND a.present=1) p, (SELECT COUNT(*) FROM attendance a WHERE a.session_id=s.id) n FROM sessions s ORDER BY s.date DESC, s.id DESC LIMIT 80')->fetchAll();
  echo '<div class="card"><h2>Derniers rapports</h2><div class="scroll"><table><tr><th>Date</th><th>Groupe</th><th>Coach</th><th>Horaires</th><th>Présents</th><th>Leçon</th><th>Commentaire</th></tr>';
  if (!$rs) echo '<tr><td colspan="7" class="muted">Aucun rapport pour l\'instant.</td></tr>';
  foreach ($rs as $r) {
    $hor = $r['cancelled'] ? '<span class="pill g">Annulé</span>' : h($r['start_time'] . '–' . $r['end_time']);
    echo '<tr><td>' . h(fr_date($r['date'])) . '</td><td>' . h($groupName[$r['group_id']] ?? '?') . '</td><td>' . h($coachName[$r['coach_id']] ?? '—') . '</td><td>' . $hor . '</td><td>' . ($r['cancelled'] ? '' : (int)$r['p'] . ' / ' . (int)$r['n']) . '</td><td>' . h($r['lesson']) . '</td><td>' . nl2br(h($r['comment'])) . '</td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Groupes ----------
if ($tab === 'groupes') {
  $edit = null; if (isset($_GET['id'])) foreach ($groups as $g) if ((int)$g['id'] === (int)$_GET['id']) $edit = $g;
  $e = $edit ?: ['id' => 0, 'name' => '', 'coach_id' => null, 'days' => '', 'start_time' => '20:30', 'end_time' => '22:00', 'starts_on' => '', 'active' => 1];
  $days = array_map('intval', explode(',', (string)$e['days']));
  echo '<div class="card"><h2>' . ($edit ? 'Modifier le groupe' : 'Nouveau groupe') . '</h2><form method="post" action="' . h($u(['tab' => 'groupes'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="group_save"><input type="hidden" name="id" value="' . (int)$e['id'] . '">';
  echo '<div class="row"><div><label for="gn">Nom</label><input type="text" id="gn" name="name" required value="' . h($e['name']) . '" placeholder="Ex. Groupe Semaine A · A1"></div><div><label for="gc">Coach</label><select id="gc" name="coach_id"><option value="">—</option>';
  foreach ($coaches as $c) echo '<option value="' . (int)$c['id'] . '"' . ((int)$e['coach_id'] === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
  echo '</select></div></div><label>Jours de cours</label><div class="days">';
  foreach (JOURS as $n => $l) echo '<label><input type="checkbox" name="days[]" value="' . $n . '"' . (in_array($n, $days, true) ? ' checked' : '') . '> ' . $l . '</label>';
  echo '</div><div class="row"><div><label for="gs">Début</label><input type="time" id="gs" name="start_time" value="' . h($e['start_time']) . '"></div><div><label for="ge">Fin</label><input type="time" id="ge" name="end_time" value="' . h($e['end_time']) . '"></div><div><label for="go">Premier cours le</label><input type="date" id="go" name="starts_on" value="' . h($e['starts_on']) . '"></div></div>';
  echo '<label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" name="active" value="1"' . ($e['active'] ? ' checked' : '') . '> Groupe actif</label><p><button class="btn" type="submit">Enregistrer</button>' . ($edit ? ' <a class="btn clair" href="' . h($u(['tab' => 'groupes'])) . '">Annuler</a>' : '') . '</p></form></div>';
  echo '<div class="card"><h2>Groupes</h2><div class="scroll"><table><tr><th>Nom</th><th>Coach</th><th>Jours</th><th>Horaires</th><th>Début</th><th>Étudiants</th><th></th></tr>';
  $cnt = $pdo->prepare('SELECT COUNT(*) FROM students WHERE group_id=? AND active=1');
  foreach ($groups as $g) {
    $cnt->execute([$g['id']]);
    $dl = implode(' · ', array_map(fn($n) => JOURS[(int)$n] ?? '', array_filter(explode(',', $g['days']))));
    echo '<tr><td>' . h($g['name']) . ($g['active'] ? '' : ' <span class="pill g">Inactif</span>') . '</td><td>' . h($coachName[$g['coach_id']] ?? '—') . '</td><td>' . h($dl) . '</td><td>' . h($g['start_time'] . '–' . $g['end_time']) . '</td><td>' . h($g['starts_on'] ? date('d/m/Y', strtotime($g['starts_on'])) : '') . '</td><td>' . (int)$cnt->fetchColumn() . '</td><td><a class="btn petit clair" href="' . h($u(['tab' => 'groupes', 'id' => $g['id']])) . '">Modifier</a></td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Étudiants ----------
if ($tab === 'etudiants') {
  $opts = function ($sel) use ($groups) { $o = '<option value="">—</option>'; foreach ($groups as $g) $o .= '<option value="' . (int)$g['id'] . '"' . ((int)$sel === (int)$g['id'] ? ' selected' : '') . '>' . h($g['name']) . '</option>'; return $o; };
  echo '<div class="card"><h2>Ajouter un étudiant</h2><form method="post" action="' . h($u(['tab' => 'etudiants'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="student_add"><div class="row"><div><label for="sn">Nom complet</label><input type="text" id="sn" name="name" required></div><div><label for="sw">WhatsApp</label><input type="text" id="sw" name="whatsapp" placeholder="+225…"></div><div><label for="sg">Groupe</label><select id="sg" name="group_id">' . $opts(null) . '</select></div></div><p><button class="btn" type="submit">Ajouter</button></p></form></div>';
  $sts = $pdo->query('SELECT * FROM students ORDER BY active DESC, name')->fetchAll();
  echo '<div class="card"><h2>Étudiants</h2><div class="scroll"><table><tr><th>Nom</th><th>WhatsApp</th><th>Niveau</th><th>Groupe</th><th>Actif</th><th></th></tr>';
  if (!$sts) echo '<tr><td colspan="6" class="muted">Aucun étudiant.</td></tr>';
  foreach ($sts as $st) {
    $f = 'f' . (int)$st['id'];
    echo '<tr><td><input form="' . $f . '" type="text" name="name" value="' . h($st['name']) . '"></td><td><input form="' . $f . '" type="text" name="whatsapp" value="' . h($st['whatsapp']) . '"></td><td>' . h($st['level'] ?? '') . '</td><td><select form="' . $f . '" name="group_id">' . $opts($st['group_id']) . '</select></td><td><input form="' . $f . '" type="checkbox" name="active" value="1"' . ($st['active'] ? ' checked' : '') . ' aria-label="Actif"></td><td><form id="' . $f . '" method="post" action="' . h($u(['tab' => 'etudiants'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="student_save"><input type="hidden" name="id" value="' . (int)$st['id'] . '"><button class="btn petit" type="submit">Enregistrer</button></form></td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Coachs ----------
if ($tab === 'coachs') {
  echo '<div class="card"><h2>Ajouter un coach</h2><form method="post" action="' . h($u(['tab' => 'coachs'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="coach_add"><div class="row"><div><label for="cn">Nom</label><input type="text" id="cn" name="name" required></div><div><label for="ce">E-mail</label><input type="email" id="ce" name="email"></div></div><p><button class="btn" type="submit">Ajouter</button></p></form></div>';
  echo '<div class="card"><h2>Coachs et liens personnels</h2><p class="muted">Envoie à chaque coach SON lien. Ne le partage pas : quiconque a le lien peut remplir des rapports à son nom.</p><div class="scroll"><table><tr><th>Coach</th><th>E-mail</th><th>Lien personnel</th><th></th></tr>';
  foreach ($coaches as $c) {
    $link = base_url() . '?t=' . $c['token'];
    $wa = 'https://wa.me/?text=' . rawurlencode('Bonjour ' . $c['name'] . ', voici ton lien personnel pour remplir le rapport après chaque cours SELC : ' . $link);
    echo '<tr><td>' . h($c['name']) . ($c['active'] ? '' : ' <span class="pill g">Inactif</span>') . '</td><td>' . h($c['email']) . '</td><td><code>' . h($link) . '</code><br><a href="' . h($wa) . '" target="_blank" rel="noopener">Envoyer sur WhatsApp</a></td><td>';
    foreach (['coach_token' => 'Nouveau lien', 'coach_toggle' => $c['active'] ? 'Désactiver' : 'Réactiver'] as $act => $lab)
      echo '<form method="post" action="' . h($u(['tab' => 'coachs'])) . '" style="margin:2px 0"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="' . $act . '"><input type="hidden" name="id" value="' . (int)$c['id'] . '"><button class="btn petit clair" type="submit">' . $lab . '</button></form>';
    echo '</td></tr>';
  }
  if (!$coaches) echo '<tr><td colspan="4" class="muted">Aucun coach.</td></tr>';
  echo '</table></div></div>';
}
page_foot();
