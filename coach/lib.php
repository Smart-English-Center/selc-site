<?php
// Suivi des cours SELC — bibliothèque commune (base SQLite hors du dossier public).
declare(strict_types=1);
date_default_timezone_set('Africa/Abidjan');

const SELC_ALERT_TO = 'academy@smartenglishlearningcenter.com';
const SELC_LATE_MIN = 5;      // retard toléré au démarrage (minutes)
const SELC_SHORT_MIN = 60;    // une séance de moins de 60 min est « courte »
const SELC_REPORT_DELAY_H = 2; // rapport attendu au plus tard 2 h après la fin prévue
const JOURS = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

function data_dir(): string {
  $d = dirname(__DIR__, 2) . '/selc-data';
  if (!is_dir($d)) @mkdir($d, 0750, true);
  return $d;
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO('sqlite:' . data_dir() . '/suivi-cours.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS coaches (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT, token TEXT NOT NULL UNIQUE, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS groups (id INTEGER PRIMARY KEY, name TEXT NOT NULL, coach_id INTEGER REFERENCES coaches(id), days TEXT NOT NULL DEFAULT '', start_time TEXT NOT NULL DEFAULT '20:30', end_time TEXT NOT NULL DEFAULT '22:00', starts_on TEXT, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, whatsapp TEXT, group_id INTEGER REFERENCES groups(id), active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS sessions (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL REFERENCES groups(id), coach_id INTEGER REFERENCES coaches(id), date TEXT NOT NULL, start_time TEXT, end_time TEXT, lesson TEXT, comment TEXT, cancelled INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, UNIQUE(group_id, date));
CREATE TABLE IF NOT EXISTS attendance (session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE, student_id INTEGER NOT NULL REFERENCES students(id), present INTEGER NOT NULL, PRIMARY KEY(session_id, student_id));
CREATE TABLE IF NOT EXISTS alerts_sent (k TEXT PRIMARY KEY, at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS test_invites (id INTEGER PRIMARY KEY, token TEXT NOT NULL UNIQUE, level TEXT NOT NULL, name TEXT NOT NULL, whatsapp TEXT, email TEXT, status TEXT NOT NULL DEFAULT 'envoyé', created_at TEXT NOT NULL, started_at TEXT, submitted_at TEXT, answers TEXT, writing TEXT, audio TEXT, grammar_score INTEGER, vocab_score INTEGER, ai_json TEXT, writing_scores TEXT, speaking_scores TEXT, comment TEXT, total INTEGER, verdict TEXT, published_at TEXT, sent_email INTEGER, sent_wa TEXT);
CREATE TABLE IF NOT EXISTS prospects (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, name TEXT NOT NULL, whatsapp TEXT NOT NULL UNIQUE, offer TEXT, motivation TEXT, status TEXT NOT NULL DEFAULT 'à contacter', note TEXT, contacted_at TEXT, test_sent_at TEXT);
CREATE TABLE IF NOT EXISTS inscriptions (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, name TEXT NOT NULL, whatsapp TEXT NOT NULL UNIQUE, email TEXT, country TEXT, city TEXT, offer TEXT, consent_wa INTEGER NOT NULL DEFAULT 0, score INTEGER, suggested_level TEXT, audio_file TEXT, audio_seconds INTEGER, status TEXT NOT NULL DEFAULT 'nouveau', final_level TEXT, student_id INTEGER, note TEXT);
SQL);
  $cols = array_column($pdo->query('PRAGMA table_info(students)')->fetchAll(), 'name');
  foreach (['email' => 'TEXT', 'level' => 'TEXT', 'inscription_id' => 'INTEGER'] as $c => $t)
    if (!in_array($c, $cols, true)) try { $pdo->exec("ALTER TABLE students ADD COLUMN $c $t"); } catch (Throwable $e) {}
  $icols = array_column($pdo->query('PRAGMA table_info(inscriptions)')->fetchAll(), 'name');
  foreach (['devoirs_token' => 'TEXT', 'devoirs_start' => 'TEXT', 'devoirs_error' => 'TEXT'] as $c => $t)
    if (!in_array($c, $icols, true)) try { $pdo->exec("ALTER TABLE inscriptions ADD COLUMN $c $t"); } catch (Throwable $e) {}
  $gcols = array_column($pdo->query('PRAGMA table_info(groups)')->fetchAll(), 'name');
  if (!in_array('individual', $gcols, true)) try { $pdo->exec('ALTER TABLE groups ADD COLUMN individual INTEGER NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
  $ccols = array_column($pdo->query('PRAGMA table_info(coaches)')->fetchAll(), 'name');
  foreach (['whatsapp' => 'TEXT', 'rate' => 'INTEGER', 'contract_start' => 'TEXT', 'contract_months' => 'INTEGER', 'birth_date' => 'TEXT', 'address' => 'TEXT', 'id_file' => 'TEXT', 'signed_name' => 'TEXT', 'signed_at' => 'TEXT', 'signed_ip' => 'TEXT'] as $c => $t)
    if (!in_array($c, $ccols, true)) try { $pdo->exec("ALTER TABLE coaches ADD COLUMN $c $t"); } catch (Throwable $e) {}
  $tcols = array_column($pdo->query('PRAGMA table_info(test_invites)')->fetchAll(), 'name');
  foreach (['coach_token' => 'TEXT', 'speaking_comment' => 'TEXT'] as $c => $t)
    if (!in_array($c, $tcols, true)) try { $pdo->exec("ALTER TABLE test_invites ADD COLUMN $c $t"); } catch (Throwable $e) {}
  $scols = array_column($pdo->query('PRAGMA table_info(students)')->fetchAll(), 'name');
  foreach (['fee_total' => 'INTEGER', 'fee_note' => 'TEXT', 'suspended' => 'INTEGER NOT NULL DEFAULT 0', 'suspended_at' => 'TEXT', 'fee_monthly' => 'INTEGER', 'fee_insc' => 'INTEGER', 'fee_months' => 'INTEGER', 'fee_start' => 'TEXT'] as $c => $t)
    if (!in_array($c, $scols, true)) try { $pdo->exec("ALTER TABLE students ADD COLUMN $c $t"); } catch (Throwable $e) {}
  $pdo->exec("CREATE TABLE IF NOT EXISTS payments (id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL REFERENCES students(id), paid_on TEXT NOT NULL, amount INTEGER NOT NULL, note TEXT, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS coach_payments (id INTEGER PRIMARY KEY, coach_id INTEGER NOT NULL REFERENCES coaches(id), paid_on TEXT NOT NULL, month TEXT NOT NULL, amount INTEGER NOT NULL, label TEXT, created_at TEXT NOT NULL);");
  return $pdo;
}

function setting(string $k): ?string {
  $s = db()->prepare('SELECT v FROM settings WHERE k=?'); $s->execute([$k]);
  $v = $s->fetchColumn(); return $v === false ? null : $v;
}
function set_setting(string $k, string $v): void {
  db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}
function new_token(): string { return bin2hex(random_bytes(16)); }
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function base_url(): string {
  $host = $_SERVER['HTTP_HOST'] ?? 'smartenglishlearningcenter.com';
  return 'https://' . $host . '/coach/';
}

function require_admin(): string {
  $t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
  $admin = setting('admin_token');
  if (!$admin || !hash_equals($admin, $t)) { http_response_code(403); exit('Accès refusé.'); }
  return $t;
}
function coach_by_token(string $t): ?array {
  if (!preg_match('/^[a-f0-9]{32}$/', $t)) return null;
  $s = db()->prepare('SELECT * FROM coaches WHERE token=? AND active=1'); $s->execute([$t]);
  return $s->fetch() ?: null;
}

/** Séances prévues d'un groupe entre deux dates (incluses), selon ses jours. */
function planned_dates(array $g, string $from, string $to): array {
  $days = array_filter(array_map('intval', explode(',', $g['days'])));
  if (!$days) return [];
  $out = []; $d = new DateTime(max($from, $g['starts_on'] ?: $from)); $end = new DateTime($to);
  while ($d <= $end) { if (in_array((int)$d->format('N'), $days, true)) $out[] = $d->format('Y-m-d'); $d->modify('+1 day'); }
  return $out;
}
function minutes(?string $hm): ?int {
  if (!$hm || !preg_match('/^(\d{1,2}):(\d{2})$/', $hm, $m)) return null;
  return (int)$m[1] * 60 + (int)$m[2];
}
function week_bounds(?string $any = null): array {
  $d = new DateTime($any ?: 'today');
  $mon = (clone $d)->modify('monday this week'); $sun = (clone $mon)->modify('+6 days');
  return [$mon->format('Y-m-d'), $sun->format('Y-m-d')];
}
function fr_date(string $ymd): string {
  $d = new DateTime($ymd);
  return JOURS[(int)$d->format('N')] . ' ' . $d->format('d/m');
}

/** Présence d'un étudiant sur les séances rapportées depuis une date. */
function student_stats(int $sid, string $from = '2000-01-01'): array {
  $s = db()->prepare('SELECT a.present, s.date FROM attendance a JOIN sessions s ON s.id=a.session_id WHERE a.student_id=? AND s.cancelled=0 AND s.date>=? ORDER BY s.date DESC');
  $s->execute([$sid, $from]);
  $rows = $s->fetchAll(); $n = count($rows); $p = 0; $streak = 0; $counting = true;
  foreach ($rows as $r) { if ($r['present']) { $p++; $counting = false; } elseif ($counting) { $streak++; } }
  return ['sessions' => $n, 'present' => $p, 'rate' => $n ? round(100 * $p / $n) : null, 'absent_streak' => $streak];
}

function send_alert(string $key, string $subject, string $body): bool {
  $s = db()->prepare('SELECT 1 FROM alerts_sent WHERE k=?'); $s->execute([$key]);
  if ($s->fetchColumn()) return false;
  $headers = "From: Suivi des cours SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
  $ok = @mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
  db()->prepare('INSERT OR IGNORE INTO alerts_sent(k,at) VALUES(?,?)')->execute([$key, date('c')]);
  return $ok;
}

/** Inscrit l'étudiant dans le système de devoirs (Supabase, fonction « devoirs »). */
const DEVOIRS_API = 'https://fiwliekmvdaszdqoczyj.supabase.co/functions/v1/devoirs';
function devoirs_call(array $body): array {
  $secret = setting('devoirs_secret');
  if (!$secret) return ['ok' => false, 'err' => 'Clé de liaison des devoirs non configurée.'];
  $ch = curl_init(DEVOIRS_API);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['secret' => $secret] + $body)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  $r = json_decode((string)$raw, true);
  if (!is_array($r)) return ['ok' => false, 'err' => 'Pas de réponse du système de devoirs (' . ($cerr ?: $code) . ').'];
  return $r;
}

// ---------- Tests de fin de niveau ----------
function test_levels(): array {
  $out = [];
  foreach (glob(__DIR__ . '/tests/*.php') as $f) { $d = require $f; $out[basename($f, '.php')] = $d; }
  ksort($out); return $out;
}
function test_def(string $level): ?array {
  $f = __DIR__ . '/tests/' . preg_replace('/[^a-z0-9-]/', '', strtolower($level)) . '.php';
  return is_file($f) ? require $f : null;
}
/** Mélange stable (même ordre à chaque rechargement pour un même lien). */
function seeded_shuffle(array $a, string $seed): array {
  usort($a, fn($x, $y) => strcmp(md5($seed . $x), md5($seed . $y)));
  return $a;
}
function test_scores(array $def, array $answers): array {
  $g = 0; $v = 0; $det = ['grammar' => [], 'vocabulary' => []];
  foreach (['grammar', 'vocabulary'] as $part) foreach ($def[$part] as $i => $q) {
    $given = (string)($answers[$part][$i] ?? ''); $ok = $given === $q[1][0];
    if ($ok) { if ($part === 'grammar') $g++; else $v++; }
    $det[$part][] = ['q' => $q[0], 'given' => $given, 'right' => $q[1][0], 'ok' => $ok];
  }
  return [$g, $v, $det];
}
function wa_call(array $body): array {
  $secret = setting('wa_secret');
  if (!$secret) return ['ok' => false, 'err' => 'non configuré'];
  $ch = curl_init('https://nragylizsaywvnlvzogy.supabase.co/functions/v1/' . ($body['_fn'] ?? 'wa'));
  unset($body['_fn']);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 110,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['secret' => $secret] + $body)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $r = json_decode((string)$raw, true);
  return is_array($r) ? $r + ['_http' => $code] : ['ok' => false, 'err' => 'HTTP ' . $code];
}

function page_head(string $title): void {
  header('X-Robots-Tag: noindex, nofollow');
  header('Referrer-Policy: no-referrer');
  echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">';
  echo '<title>' . h($title) . ' | SELC</title><link rel="icon" href="../assets/logo.jpg">';
  echo '<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800&family=Inter:wght@400;600;700&display=swap" rel="stylesheet"><link rel="stylesheet" href="suivi.css"></head><body>';
  echo '<header class="top"><img src="../assets/logo.jpg" alt=""><div><b>Suivi des cours</b><span>Smart English Learning Center · by Coach Olivier</span></div></header><main>';
}
function page_foot(): void { echo '</main></body></html>'; }

// ---------- Suivi des devoirs (page coach + admin) ----------
/** Texte d'une liste de segments [{text,type}] de la correction. */
function seg_text($segs): string { $o = ''; foreach ((array)$segs as $x) $o .= is_array($x) ? (string)($x['text'] ?? '') : (string)$x; return $o; }

/** Bloc HTML « Devoirs du jour » pour une liste de groupes. $url(array $params) construit le lien de la page. */
function staff_devoirs(PDO $pdo, array $groups, string $date, callable $url): string {
  if (!$groups) return '<div class="card"><p>Aucun groupe.</p></div>';
  $ids = implode(',', array_map('intval', array_keys($groups)));
  $rows = $pdo->query("SELECT s.id, s.name, s.group_id, s.suspended, i.devoirs_token FROM students s LEFT JOIN inscriptions i ON i.id=s.inscription_id WHERE s.active=1 AND s.group_id IN ($ids) ORDER BY s.name")->fetchAll();
  $tokens = array_values(array_filter(array_column($rows, 'devoirs_token')));
  $r = devoirs_call(['a' => 'staff_day', 'tokens' => $tokens, 'date' => $date ?: date('Y-m-d')]);
  if (empty($r['ok'])) return '<div class="err">Le suivi des devoirs ne répond pas pour le moment (' . h($r['err'] ?? 'erreur') . '). Réessaie dans un instant.</div>';
  $hasEx = fn($r) => (bool)array_filter($r['students'] ?? [], fn($s) => !empty($s['exercise']));
  if (!$date && !$hasEx($r) && !empty($r['dates'][0]) && $r['dates'][0] !== $r['date']) $r = devoirs_call(['a' => 'staff_day', 'tokens' => $tokens, 'date' => $r['dates'][0]]);
  $date = (string)($r['date'] ?? $date);
  $by = []; foreach ($r['students'] ?? [] as $s) $by[$s['token']] = $s;

  $out = '<div class="card"><h2 style="margin-bottom:6px">📚 Devoirs du ' . h(fr_date($date)) . '</h2><p class="muted" style="margin:0 0 8px">Les mêmes exercices que tes étudiants, qui a rendu, et leur correction dès qu\'elle est prête.</p><p style="display:flex;flex-wrap:wrap;gap:6px">';
  foreach ($r['dates'] ?? [] as $d) $out .= '<a class="btn petit' . ($d === $date ? '' : ' clair') . '" href="' . h($url(['d' => $d])) . '">' . h(fr_date($d)) . '</a>';
  $out .= '</p></div>';

  foreach ($groups as $gid => $g) {
    $mine = array_filter($rows, fn($x) => (int)$x['group_id'] === (int)$gid);
    $ex = null; foreach ($mine as $x) if ($x['devoirs_token'] && !empty($by[$x['devoirs_token']]['exercise'])) { $ex = $by[$x['devoirs_token']]['exercise']; break; }
    $out .= '<div class="card"><h2>' . h(group_label($g)) . '</h2>';
    if (!$mine) { $out .= '<p class="muted">Aucun étudiant dans ce groupe.</p></div>'; continue; }
    if ($ex) {
      $c = $ex['content'] ?? []; $w = $c['writing'][0] ?? null; $sp = $c['speaking'][0] ?? null;
      $out .= '<details open><summary><b>Les exercices du jour</b> · niveau ' . h($ex['level'] ?? '') . ($ex['lesson'] ? ' · ' . h($ex['lesson']) : '') . '</summary><div class="exo">';
      if (!empty($ex['is_wednesday']) && !empty($ex['listening'])) {
        $L = $ex['listening'];
        $out .= '<p><b>🎧 Listening : ' . h($L['title']) . '</b>' . ($L['drive_id'] ? ' · <a target="_blank" rel="noopener" href="https://drive.google.com/file/d/' . h($L['drive_id']) . '/view">écouter l\'audio</a>' : '') . '</p><ol>';
        foreach ($L['questions'] ?? [] as $q) $out .= '<li>' . h($q['q']) . ' <span class="ok">→ ' . h((string)($q['a'] ?? '')) . '</span></li>';
        $out .= '</ol><p class="muted">+ un résumé de 3 à 4 phrases de l\'audio.</p>';
      } elseif ($w) $out .= '<p><b>✍️ Writing : ' . h($w['title'] ?? '') . '</b><br>' . nl2br(h(trim(($w['description'] ?? '') . "\n" . ($w['instructions'] ?? '')))) . '</p>';
      if ($sp) { $out .= '<p><b>🎙️ Speaking : ' . h($sp['title'] ?? '') . '</b><br>' . nl2br(h(trim(($sp['description'] ?? '') . "\n" . ($sp['instructions'] ?? '')))) . '</p>'; if (!empty($sp['questions'])) { $out .= '<ul>'; foreach ($sp['questions'] as $q) $out .= '<li>' . h($q) . '</li>'; $out .= '</ul>'; } }
      $out .= '</div></details>';
    } else $out .= '<p class="muted">Pas d\'exercice ce jour-là pour ce groupe.</p>';

    $done = 0; $tot = 0; $list = '';
    foreach ($mine as $x) {
      $s = $x['devoirs_token'] ? ($by[$x['devoirs_token']] ?? null) : null;
      if (!$x['devoirs_token']) { $list .= '<div class="et"><b>' . h($x['name']) . '</b> <span class="pill g">Pas de devoirs en ligne</span></div>'; continue; }
      if ($x['suspended']) { $list .= '<div class="et"><b>' . h($x['name']) . '</b> <span class="pill r">⏸️ Suspendu</span></div>'; continue; }
      if (empty($s['exercise'])) { $list .= '<div class="et"><b>' . h($x['name']) . '</b> <span class="pill g">Pas d\'exercice ce jour</span></div>'; continue; }
      $tot++; $sub = $s['submission'] ?? null;
      if (!$sub) { $list .= '<div class="et"><b>' . h($x['name']) . '</b> <span class="pill r">❌ Pas rendu</span></div>'; continue; }
      $done++; $fb = $sub['feedback'] ?? null;
      $hr = date('d/m à H:i', strtotime($sub['submitted_at']) + 0);
      $list .= '<details class="et"><summary><b>' . h($x['name']) . '</b> <span class="pill v">✅ Rendu le ' . h($hr) . '</span> ' . ($fb ? '<span class="pill v">Correction prête</span>' : '<span class="pill o">Correction en cours</span>') . (!empty($sub['listening']) ? ' <span class="pill g">🎧 ' . (int)$sub['listening']['score'] . '/' . (int)$sub['listening']['total'] . '</span>' : '') . '</summary><div class="exo">';
      $list .= '<p><b>Son texte</b></p><p class="texte">' . nl2br(h((string)$sub['writing_answer'])) . '</p>';
      if (!empty($sub['audio']) && str_starts_with((string)$sub['audio'], 'https://')) $list .= '<p><b>Son enregistrement</b></p><audio controls preload="none" src="' . h($sub['audio']) . '"></audio>';
      if ($fb) {
        $W = $fb['writing'] ?? []; $S = $fb['speaking'] ?? [];
        $list .= '<p><b>✍️ Correction du writing</b>' . (!empty($W['focus']) ? ' · <span class="muted">Points : ' . h(implode(', ', (array)$W['focus'])) . '</span>' : '') . '</p>';
        if (($W['status'] ?? '') !== 'assessed') $list .= '<p class="muted">' . h((string)($W['reason'] ?? 'Non évalué.')) . '</p>';
        foreach ($W['corrections'] ?? [] as $k) $list .= '<div class="corr"><span class="barre">' . h((string)($k['original'] ?? '')) . '</span> → <b class="ok">' . h(seg_text($k['corrected_segments'] ?? [])) . '</b><br><small>' . h(seg_text($k['rule_segments'] ?? [])) . '</small></div>';
        if (($W['status'] ?? '') === 'assessed' && empty($W['corrections'])) $list .= '<p class="ok">Aucune erreur relevée.</p>';
        if (!empty($W['final_comment'])) $list .= '<p><i>' . h($W['final_comment']) . '</i></p>';
        $list .= '<p><b>🎙️ Speaking</b></p>';
        if (($S['status'] ?? '') !== 'assessed') $list .= '<p class="muted">' . h((string)($S['reason'] ?? 'Non évalué.')) . '</p>';
        foreach ($S['pronunciation_corrections'] ?? [] as $k) if (is_array($k)) $list .= '<div class="corr"><b>' . h((string)($k['word_or_expression'] ?? '')) . '</b>' . (!empty($k['target_ipa']) ? ' <span class="muted">/' . h(trim((string)$k['target_ipa'], '/')) . '/</span>' : '') . (!empty($k['observed_difficulty']) ? '<br><small>' . h((string)$k['observed_difficulty']) . '</small>' : '') . '</div>';
        if (!empty($S['final_comment'])) $list .= '<p><i>' . h($S['final_comment']) . '</i></p>';
      } else $list .= '<p class="muted">La correction automatique arrive en général en quelques minutes à quelques heures.</p>';
      $list .= '</div></details>';
    }
    $out .= '<p style="margin:12px 0 6px"><b>Rendus : ' . $done . ' / ' . $tot . '</b></p>' . $list . '</div>';
  }
  return $out . '<style>.exo{padding:8px 4px 4px}.exo ol,.exo ul{margin:4px 0 8px;padding-left:22px}.ok{color:var(--vert,#0A7A3D);font-weight:600}.barre{text-decoration:line-through;color:#B3261E}.et{border-top:1px solid #E1E6F5;padding:8px 0}.et summary{cursor:pointer}.corr{background:#F6F8FE;border-left:4px solid var(--bleu,#1E3A8A);padding:6px 10px;margin:6px 0;border-radius:4px}.texte{background:#FAFAFA;padding:8px 10px;border-radius:6px}audio{width:100%}</style>';
}

// ---------- Paiements : mensualités ----------
/** Mensualité par défaut selon la formule choisie sur le site (tarifs affichés). */
function offer_monthly(?string $offer): ?int {
  $o = mb_strtolower((string)$offer);
  if (str_contains($o, 'réinscription') || str_contains($o, 'ancien')) return null;
  if (str_contains($o, 'coaching')) return 60000;
  if (str_contains($o, 'week')) return 20000;
  if (str_contains($o, 'semaine a') || str_contains($o, 'semaine b')) return 30000;
  return null;
}
/** Calcul : total de la formule, dû à ce jour (inscription + mois commencés), payé, retard. */
function fee_info(array $st): array {
  $paid = (int)($st['paid'] ?? 0);
  if ($st['fee_monthly'] !== null && $st['fee_monthly'] !== '') {
    $m = (int)$st['fee_monthly']; $ins = (int)($st['fee_insc'] ?? 0); $n = max(1, (int)($st['fee_months'] ?: 6));
    $started = 1;
    if (!empty($st['fee_start'])) { $a = new DateTime(substr($st['fee_start'], 0, 10)); $b = new DateTime(date('Y-m-d'));
      if ($b >= $a) { $d = $a->diff($b); $started = $d->y * 12 + $d->m + 1; } }
    $total = $ins + $m * $n; $due = $ins + $m * min($n, max(1, $started));
    return ['set' => true, 'monthly' => $m, 'insc' => $ins, 'months' => $n, 'total' => $total, 'due' => $due, 'paid' => $paid, 'late' => max(0, $due - $paid), 'rest' => max(0, $total - $paid)];
  }
  if ($st['fee_total'] !== null && $st['fee_total'] !== '') { $t = (int)$st['fee_total']; return ['set' => true, 'monthly' => null, 'insc' => 0, 'months' => null, 'total' => $t, 'due' => $t, 'paid' => $paid, 'late' => max(0, $t - $paid), 'rest' => max(0, $t - $paid)]; }
  return ['set' => false, 'monthly' => null, 'insc' => 0, 'months' => null, 'total' => 0, 'due' => 0, 'paid' => $paid, 'late' => 0, 'rest' => 0];
}
/** Champs du formulaire « tarif » (validation d'inscription, ajout d'un ancien). */
function fee_fields(?int $monthly, ?int $insc): string {
  return '<div><label>Mensualité (F CFA / mois)</label><input type="text" inputmode="numeric" name="fee_monthly" list="mensualites" value="' . ($monthly ? (int)$monthly : '') . '" placeholder="ex. 25000"><datalist id="mensualites"><option value="20000"><option value="25000"><option value="30000"><option value="40000"><option value="50000"><option value="60000"></datalist></div>'
    . '<div><label>Frais d\'inscription (F CFA)</label><input type="text" inputmode="numeric" name="fee_insc" value="' . ($insc !== null ? (int)$insc : '') . '" placeholder="0"></div>'
    . '<div><label>Durée (mois)</label><input type="number" name="fee_months" value="6" min="1" max="24" style="width:90px"></div>';
}
/** Enregistre le tarif d'un étudiant à partir d'un formulaire. */
function fee_save_from_post(PDO $pdo, int $sid, ?string $start): void {
  $num = fn($k) => ($v = preg_replace('/\D/', '', (string)($_POST[$k] ?? ''))) === '' ? null : (int)$v;
  $m = $num('fee_monthly'); if ($m === null) return;
  $pdo->prepare('UPDATE students SET fee_monthly=?, fee_insc=?, fee_months=?, fee_start=COALESCE(?, fee_start) WHERE id=?')
    ->execute([$m, $num('fee_insc') ?? 0, max(1, min(24, $num('fee_months') ?? 6)), $start ?: null, $sid]);
}

/** Numéro WhatsApp nettoyé (indicatif + numéro, sans +). */
function wa_num(?string $raw, string $ind = '225'): string {
  $n = preg_replace('/\D/', '', (string)$raw);
  if ($n === '') return '';
  if (strlen($n) <= 10 && !preg_match('/^(225|221|223|226|224)/', $n)) $n = $ind . $n;
  return $n;
}

/** Lien WhatsApp « Charte de l'apprenant + Kit d'accueil » pour un apprenant. */
function welcome_wa(string $name, ?string $whatsapp, ?string $exLink = null): string {
  $pr = explode(' ', trim($name))[0];
  $txt = "Bonjour $pr ! Bienvenue chez Smart English Learning Center 🎉\n\nVoici tes 2 documents à lire avant ton premier cours :\n📄 La Charte de l'apprenant : https://smartenglishlearningcenter.com/documents/charte-de-l-apprenant-selc.pdf\n📘 Ton Kit d'accueil : https://smartenglishlearningcenter.com/documents/kit-d-accueil-apprenant-selc.pdf\n"
    . ($exLink ? "\n📲 Tes exercices (lundi, mercredi et vendredi) : $exLink\n" : '')
    . "\nRéponds « Lu et approuvé » à ce message pour confirmer. À très vite !\nCoach Olivier";
  return 'https://wa.me/' . wa_num($whatsapp) . '?text=' . rawurlencode($txt);
}

/** Nom du groupe, avec le badge « 👤 Privé » pour un suivi individuel. */
function group_label(array $g): string { return ($g['individual'] ?? 0) ? '👤 ' . $g['name'] . ' (suivi individuel)' : $g['name']; }
