<?php
// Alertes automatiques : à lancer toutes les 30 minutes par une tâche planifiée (ligne de commande uniquement).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
$pdo = db();
if (!setting('admin_token')) exit;
$today = date('Y-m-d'); $from = date('Y-m-d', strtotime('-2 days'));
$groups = $pdo->query('SELECT g.*, c.name AS coach FROM groups g LEFT JOIN coaches c ON c.id=g.coach_id WHERE g.active=1')->fetchAll();
$chk = $pdo->prepare('SELECT 1 FROM sessions WHERE group_id=? AND date=?');

// 1. Rapports manquants (2 h après la fin prévue).
foreach ($groups as $g) foreach (planned_dates($g, $from, $today) as $d) {
  $due = strtotime($d . ' ' . $g['end_time']) + SELC_REPORT_DELAY_H * 3600;
  if (time() < $due) continue;
  $chk->execute([$g['id'], $d]); if ($chk->fetchColumn()) continue;
  send_alert('missing:' . $g['id'] . ':' . $d, 'Rapport manquant : ' . $g['name'] . ' (' . fr_date($d) . ')',
    "Le rapport du cours " . $g['name'] . " du " . fr_date($d) . " (" . $g['start_time'] . '–' . $g['end_time'] . ") n'a pas été rempli.\nCoach : " . ($g['coach'] ?: '—') . "\n");
}

// 2. Bilan du lundi matin (semaine précédente), envoyé une fois après 7h.
if (date('N') === '1' && (int)date('G') >= 7) {
  [$mon, $sun] = week_bounds(date('Y-m-d', strtotime('-7 days')));
  $lines = []; $sess = $pdo->prepare('SELECT * FROM sessions WHERE group_id=? AND date BETWEEN ? AND ?');
  foreach ($groups as $g) {
    $planned = planned_dates($g, $mon, $sun); $sess->execute([$g['id'], $mon, $sun]);
    $done = 0; $cancel = 0; $late = 0; $reported = [];
    foreach ($sess->fetchAll() as $s) { $reported[$s['date']] = 1; if ($s['cancelled']) { $cancel++; continue; } $done++; if (minutes($s['start_time']) > minutes($g['start_time']) + SELC_LATE_MIN) $late++; }
    $missing = count(array_filter($planned, fn($d) => !isset($reported[$d])));
    $lines[] = '- ' . $g['name'] . ' (' . ($g['coach'] ?: '—') . ") : $done/" . count($planned) . ' séances faites, ' . $cancel . ' annulée(s), ' . $missing . ' rapport(s) manquant(s), ' . $late . ' début(s) en retard';
  }
  $risk = [];
  foreach ($pdo->query('SELECT s.id, s.name, g.name AS grp FROM students s LEFT JOIN groups g ON g.id=s.group_id WHERE s.active=1 AND s.suspended=0')->fetchAll() as $st) {
    $x = student_stats((int)$st['id']);
    if ($x['absent_streak'] >= 2 || ($x['rate'] !== null && $x['rate'] < 50)) $risk[] = '- ' . $st['name'] . ' (' . ($st['grp'] ?: '—') . ') : présence ' . $x['rate'] . ' %, ' . $x['absent_streak'] . ' absence(s) de suite';
  }
  $body = "Bilan de la semaine du " . date('d/m', strtotime($mon)) . " au " . date('d/m/Y', strtotime($sun)) . "\n\nCOACHS ET GROUPES\n" . (implode("\n", $lines) ?: '- Aucun groupe actif')
    . "\n\nÉTUDIANTS À RISQUE\n" . (implode("\n", $risk) ?: '- Aucun') . "\n";
  send_alert('weekly:' . $mon, 'Bilan de la semaine — Suivi des cours SELC', $body);
}
